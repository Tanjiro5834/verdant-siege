<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../utils/Database.php';
require_once __DIR__ . '/../service/AuthService.php';

const QUEUE_DIR       = __DIR__ . '/../cache/queue/';
const MATCH_TTL       = 300;
const QUEUE_TTL       = 120;
const ELO_WINDOW_BASE = 100;
const ELO_WINDOW_GROW = 50;
const ELO_WINDOW_MAX  = 400;
const POLL_TIMEOUT    = 25;
const POLL_INTERVAL   = 1;
const CONFIRM_TIMEOUT = 30;

// ── BOOTSTRAP ──────────────────────────────────────────────
header('Content-Type: application/json');
$origin = $_SERVER['HTTP_ORIGIN'] ?? 'http://localhost';
header("Access-Control-Allow-Origin: {$origin}");
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Cache-Control: no-store, no-cache');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if (!is_dir(QUEUE_DIR)) {
    mkdir(QUEUE_DIR, 0755, true);
}

$body   = jsonBody();
$action = $_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? '';

$db          = Database::getInstance()->getConnection();
$authService = new AuthService($db);

try {
    if ($action === 'queue_status') {
        actionQueueStatus();
    }

    $player = authenticatePlayer($body, $authService, $db);

    match ($action) {
        'join'        => actionJoin($body, $player),
        'leave'       => actionLeave($body, $player),
        'confirm'     => actionConfirm($body, $player),
        'decline'     => actionDecline($body, $player),
        'poll'        => actionPoll($player),
        'match_state' => actionMatchState($player),
        default       => respond(400, ['error' => "Unknown action: {$action}"])
    };
} catch (Throwable $e) {
    respond(500, ['error' => 'Server error', 'detail' => $e->getMessage()]);
}


// ═══════════════════════════════════════════════════════════
// AUTHENTICATION
// ═══════════════════════════════════════════════════════════

/**
 * Verifies the player's JWT and loads canonical username + ELO from DB
 * so client-supplied identity/ELO values cannot be spoofed.
 */
function authenticatePlayer(array $body, AuthService $auth, PDO $db): array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $token  = '';
    if (str_starts_with($header, 'Bearer ')) {
        $token = trim(substr($header, 7));
    }
    if ($token === '') {
        $token = (string)($body['auth_token'] ?? $_GET['auth_token'] ?? $body['token'] ?? $_GET['token'] ?? '');
    }
    if ($token === '') {
        respond(401, ['error' => 'Authentication required']);
    }

    try {
        $claims = $auth->verifyToken($token);
    } catch (Throwable $e) {
        respond(401, ['error' => 'Invalid or expired session']);
    }

    $userId = (int)($claims['user_id'] ?? 0);
    $stmt   = $db->prepare("
        SELECT id, username, elo_rating, is_active, is_banned
        FROM users
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || !(int)$row['is_active'] || (int)$row['is_banned']) {
        respond(403, ['error' => 'Account unavailable']);
    }

    return [
        'user_id'  => (int)$row['id'],
        'username' => (string)$row['username'],
        'elo'      => (int)$row['elo_rating'],
    ];
}


// ═══════════════════════════════════════════════════════════
// ACTIONS
// ═══════════════════════════════════════════════════════════

function actionJoin(array $body, array $player): void
{
    $userId   = $player['user_id'];
    $username = $player['username'];
    $elo      = $player['elo'];
    $mode     = in_array($body['mode'] ?? '', ['casual', 'ranked'], true) ? $body['mode'] : 'casual';

    // Expire any stale pending (unconfirmed) match for this user before re-queuing
    clearStalePendingMatches($userId);

    $queueFile = queueFile($mode);
    $queueSize = 0;

    withFileLock($queueFile, function () use ($queueFile, $userId, $username, $elo, $mode, &$queueSize) {
        $queue = purgeStale(readQueue($queueFile));
        $queue = array_values(array_filter($queue, fn($e) => (int)$e['user_id'] !== $userId));
        $queue[] = [
            'user_id'   => $userId,
            'username'  => $username,
            'elo'       => $elo,
            'mode'      => $mode,
            'joined_at' => time(),
        ];
        writeQueue($queueFile, $queue);
        $queueSize = count($queue);
    });

    respond(200, [
        'success'    => true,
        'mode'       => $mode,
        'queue_size' => $queueSize,
        'message'    => "Joined {$mode} queue",
    ]);
}


function actionLeave(array $body, array $player): void
{
    $userId    = $player['user_id'];
    $mode      = in_array($body['mode'] ?? '', ['casual', 'ranked'], true) ? $body['mode'] : 'casual';
    $queueFile = queueFile($mode);

    withFileLock($queueFile, function () use ($queueFile, $userId) {
        $queue = readQueue($queueFile);
        $queue = array_values(array_filter($queue, fn($e) => (int)$e['user_id'] !== $userId));
        writeQueue($queueFile, $queue);
    });

    respond(200, ['success' => true, 'message' => 'Left queue']);
}


function actionPoll(array $player): void
{
    $userId = $player['user_id'];
    $mode   = in_array($_GET['mode'] ?? '', ['casual', 'ranked'], true) ? $_GET['mode'] : 'casual';

    while (ob_get_level() > 0) @ob_end_clean();
    set_time_limit(POLL_TIMEOUT + 5);

    $started   = time();
    $queueFile = queueFile($mode);

    while (true) {
        if (connection_aborted()) exit();

        $elapsed     = time() - $started;
        $response    = null;
        $waitSeconds = 0;
        $eloWindow   = ELO_WINDOW_BASE;
        $queueCount  = 0;

        withFileLock($queueFile, function () use (
            $queueFile, $userId, $mode,
            &$response, &$waitSeconds, &$eloWindow, &$queueCount
        ) {
            // 1. Check if another polling worker already paired us into a match
            $existingMatch = findExistingMatch($userId, $mode);
            if ($existingMatch) {
                $side = (int)$existingMatch['plant_player']['user_id'] === $userId ? 'plants' : 'zombies';
                $response = [
                    'status'   => 'matched',
                    'match_id' => $existingMatch['match_id'],
                    'opponent' => $side === 'plants'
                        ? $existingMatch['zombie_player']
                        : $existingMatch['plant_player'],
                    'side'     => $side,
                    'mode'     => $mode,
                ];
                return;
            }

            $queue = purgeStale(readQueue($queueFile));
            writeQueue($queueFile, $queue);
            $queueCount = count($queue);

            $myEntry = findEntry($queue, $userId);
            if (!$myEntry) {
                $response = ['status' => 'cancelled'];
                return;
            }

            $waitSeconds = time() - (int)$myEntry['joined_at'];
            $eloWindow   = eloWindow($waitSeconds);
            $opponent    = findOpponent($queue, $myEntry, $eloWindow);

            if ($opponent) {
                $matchId = createMatch($myEntry, $opponent, $mode);
                $q = array_values(array_filter(
                    $queue,
                    fn($e) => (int)$e['user_id'] !== $userId && (int)$e['user_id'] !== (int)$opponent['user_id']
                ));
                writeQueue($queueFile, $q);

                $match = readMatch($matchId);
                $side  = (int)$match['plant_player']['user_id'] === $userId ? 'plants' : 'zombies';
                $response = [
                    'status'   => 'matched',
                    'match_id' => $matchId,
                    'opponent' => $side === 'plants' ? $match['zombie_player'] : $match['plant_player'],
                    'side'     => $side,
                    'mode'     => $mode,
                ];
            }
        });

        if ($response !== null) {
            respond(200, $response);
        }

        if ($elapsed >= POLL_TIMEOUT) {
            respond(200, [
                'status'       => 'waiting',
                'queue_size'   => $queueCount,
                'wait_seconds' => $waitSeconds,
                'elo_window'   => $eloWindow,
            ]);
        }

        sleep(POLL_INTERVAL);
    }
}


function actionQueueStatus(): void
{
    $casual = purgeStale(readQueue(queueFile('casual')));
    $ranked = purgeStale(readQueue(queueFile('ranked')));

    respond(200, [
        'casual_count'    => count($casual),
        'ranked_count'    => count($ranked),
        'casual_wait_est' => estimateWait(count($casual)),
        'ranked_wait_est' => estimateWait(count($ranked), true),
    ]);
}


function actionConfirm(array $body, array $player): void
{
    $matchId = cleanId($body['match_id'] ?? '');
    $userId  = $player['user_id'];

    if (!$matchId) {
        respond(400, ['error' => 'Missing match_id']);
    }

    $matchFile = matchFile($matchId);
    if (!file_exists($matchFile)) {
        respond(404, ['error' => 'Match not found or expired']);
    }

    $result = null;

    withFileLock($matchFile, function () use ($matchFile, $userId, &$result) {
        $match = readJson($matchFile);
        if (!is_array($match)) {
            $result = ['error' => 'Corrupt match state'];
            return;
        }

        if ($match['status'] === 'declined') {
            $result = ['status' => 'declined', 'match_id' => $match['match_id']];
            return;
        }

        if ($match['status'] === 'expired' || (time() - (int)$match['created_at'] > CONFIRM_TIMEOUT && $match['status'] === 'pending')) {
            $match['status'] = 'expired';
            writeJson($matchFile, $match);
            $result = ['status' => 'expired', 'match_id' => $match['match_id']];
            return;
        }

        $isPlant  = (int)$match['plant_player']['user_id']  === $userId;
        $isZombie = (int)$match['zombie_player']['user_id'] === $userId;

        if (!$isPlant && !$isZombie) {
            $result = ['error' => 'User not in this match'];
            return;
        }

        if ($isPlant)  $match['confirmed']['plants']  = true;
        if ($isZombie) $match['confirmed']['zombies'] = true;

        if ($match['confirmed']['plants'] && $match['confirmed']['zombies']) {
            $match['status']     = 'active';
            $match['started_at'] = time();
        }

        writeJson($matchFile, $match);
        $result = [
            'success'  => true,
            'status'   => $match['status'],
            'match_id' => $match['match_id'],
        ];
    });

    respond(isset($result['error']) ? 400 : 200, $result);
}


function actionDecline(array $body, array $player): void
{
    $matchId = cleanId($body['match_id'] ?? '');
    $userId  = $player['user_id'];

    if (!$matchId) {
        respond(400, ['error' => 'Missing match_id']);
    }

    $matchFile = matchFile($matchId);
    if (!file_exists($matchFile)) {
        respond(200, ['success' => true, 'status' => 'expired']);
    }

    $result = null;
    withFileLock($matchFile, function () use ($matchFile, $userId, &$result) {
        $match = readJson($matchFile);
        if (!is_array($match)) {
            $result = ['success' => true, 'status' => 'expired'];
            return;
        }

        $isPlant  = (int)$match['plant_player']['user_id']  === $userId;
        $isZombie = (int)$match['zombie_player']['user_id'] === $userId;
        if (!$isPlant && !$isZombie) {
            $result = ['error' => 'User not in this match'];
            return;
        }

        if ($match['status'] === 'pending') {
            $match['status']      = 'declined';
            $match['declined_by'] = $userId;
            $match['ended_at']    = time();
            writeJson($matchFile, $match);
        }

        $result = ['success' => true, 'status' => $match['status']];
    });

    respond(isset($result['error']) ? 403 : 200, $result);
}


function actionMatchState(array $player): void
{
    $matchId = cleanId($_GET['match_id'] ?? '');
    if (!$matchId) {
        respond(400, ['error' => 'Missing match_id']);
    }

    $matchFile = matchFile($matchId);
    if (!file_exists($matchFile)) {
        respond(404, ['error' => 'Match not found']);
    }

    $match = null;
    withFileLock($matchFile, function () use ($matchFile, &$match) {
        $m = readJson($matchFile);
        if (!is_array($m)) return;
        if ($m['status'] === 'pending' && time() - (int)$m['created_at'] > CONFIRM_TIMEOUT) {
            $m['status'] = 'expired';
            writeJson($matchFile, $m);
        }
        $match = $m;
    });

    if (!$match) {
        respond(404, ['error' => 'Match not found']);
    }

    $uid = $player['user_id'];
    if ((int)$match['plant_player']['user_id'] !== $uid && (int)$match['zombie_player']['user_id'] !== $uid) {
        respond(403, ['error' => 'Not your match']);
    }

    respond(200, ['success' => true, 'match' => $match]);
}


// ═══════════════════════════════════════════════════════════
// MATCHMAKING LOGIC
// ═══════════════════════════════════════════════════════════

function findOpponent(array $queue, array $seeker, int $eloWindow): ?array
{
    $isRanked   = ($seeker['mode'] === 'ranked');
    $candidates = array_filter(
        $queue,
        fn($e) => (int)$e['user_id'] !== (int)$seeker['user_id']
               && $e['mode'] === $seeker['mode']
               && (!$isRanked || abs((int)$e['elo'] - (int)$seeker['elo']) <= $eloWindow)
    );

    if (empty($candidates)) return null;

    if ($isRanked) {
        usort($candidates, fn($a, $b) =>
            abs((int)$a['elo'] - (int)$seeker['elo']) <=> abs((int)$b['elo'] - (int)$seeker['elo'])
        );
    } else {
        usort($candidates, fn($a, $b) => (int)$a['joined_at'] <=> (int)$b['joined_at']);
    }

    return array_values($candidates)[0];
}

function eloWindow(int $waitSeconds): int
{
    return min(ELO_WINDOW_MAX, ELO_WINDOW_BASE + (intdiv($waitSeconds, 30) * ELO_WINDOW_GROW));
}

function estimateWait(int $queueSize, bool $ranked = false): int
{
    if ($queueSize >= 2) return 10;
    if ($queueSize === 1) return $ranked ? 90 : 30;
    return $ranked ? 180 : 60;
}


// ═══════════════════════════════════════════════════════════
// MATCH RECORD HELPERS
// ═══════════════════════════════════════════════════════════

function createMatch(array $player1, array $player2, string $mode): string
{
    $matchId = generateUuid();

    if (random_int(0, 1) === 1) {
        [$player1, $player2] = [$player2, $player1];
    }

    $match = [
        'match_id'     => $matchId,
        'mode'         => $mode,
        'status'       => 'pending',
        'plant_player' => [
            'user_id'  => (int)$player1['user_id'],
            'username' => $player1['username'],
            'elo'      => (int)$player1['elo'],
        ],
        'zombie_player' => [
            'user_id'  => (int)$player2['user_id'],
            'username' => $player2['username'],
            'elo'      => (int)$player2['elo'],
        ],
        'confirmed'  => ['plants' => false, 'zombies' => false],
        'created_at' => time(),
        'started_at' => null,
        'ended_at'   => null,
        'winner'     => null,
    ];

    writeJson(matchFile($matchId), $match);
    return $matchId;
}

function findExistingMatch(int $userId, string $mode): ?array
{
    $now = time();
    foreach (glob(QUEUE_DIR . 'match_*.json') ?: [] as $file) {
        $match = readJson($file);
        if (!is_array($match)) continue;
        $status = $match['status'] ?? '';
        if (!in_array($status, ['pending', 'active'], true)) continue;
        if (($match['mode'] ?? '') !== $mode) continue;

        $age = $now - (int)($match['created_at'] ?? 0);
        if ($status === 'pending' && $age > CONFIRM_TIMEOUT) continue;
        if ($age > MATCH_TTL) continue;

        $isPlayer = (int)($match['plant_player']['user_id'] ?? 0) === $userId
                 || (int)($match['zombie_player']['user_id'] ?? 0) === $userId;
        if ($isPlayer) return $match;
    }
    return null;
}

function clearStalePendingMatches(int $userId): void
{
    $now = time();
    foreach (glob(QUEUE_DIR . 'match_*.json') ?: [] as $file) {
        $match = readJson($file);
        if (!is_array($match)) continue;
        if (($match['status'] ?? '') !== 'pending') continue;

        $isPlayer = (int)($match['plant_player']['user_id'] ?? 0) === $userId
                 || (int)($match['zombie_player']['user_id'] ?? 0) === $userId;
        if (!$isPlayer) continue;

        if ($now - (int)($match['created_at'] ?? 0) > CONFIRM_TIMEOUT) {
            withFileLock($file, function () use ($file) {
                $m = readJson($file);
                if (is_array($m) && ($m['status'] ?? '') === 'pending') {
                    $m['status'] = 'expired';
                    writeJson($file, $m);
                }
            });
        }
    }
}

function readMatch(string $matchId): ?array
{
    $file = matchFile($matchId);
    return file_exists($file) ? readJson($file) : null;
}


// ═══════════════════════════════════════════════════════════
// QUEUE FILE HELPERS
// ═══════════════════════════════════════════════════════════

function queueFile(string $mode): string    { return QUEUE_DIR . "{$mode}_queue.json"; }
function matchFile(string $matchId): string { return QUEUE_DIR . "match_{$matchId}.json"; }

function readQueue(string $file): array
{
    if (!file_exists($file)) return [];
    $data = readJson($file);
    return is_array($data) ? $data : [];
}

function writeQueue(string $file, array $data): void
{
    writeJson($file, array_values($data));
}

function purgeStale(array $queue): array
{
    $cutoff = time() - QUEUE_TTL;
    return array_values(array_filter($queue, fn($e) => (int)($e['joined_at'] ?? 0) >= $cutoff));
}

function findEntry(array $queue, int $userId): ?array
{
    foreach ($queue as $entry) {
        if ((int)$entry['user_id'] === $userId) return $entry;
    }
    return null;
}


// ═══════════════════════════════════════════════════════════
// LOCKING & JSON IO
// ═══════════════════════════════════════════════════════════

function withFileLock(string $targetFile, callable $callback): void
{
    $lockFile = $targetFile . '.lock';
    $fp = fopen($lockFile, 'c');
    if (!$fp) throw new RuntimeException("Cannot open lock file: {$lockFile}");
    flock($fp, LOCK_EX);
    try {
        $callback();
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function readJson(string $file): mixed
{
    if (!file_exists($file)) return null;
    $raw = file_get_contents($file);
    if ($raw === false || trim($raw) === '') return null;
    return json_decode($raw, true);
}

function writeJson(string $file, mixed $data): void
{
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}


// ═══════════════════════════════════════════════════════════
// UTILITIES
// ═══════════════════════════════════════════════════════════

function jsonBody(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) return $_POST;
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $_POST;
}

function cleanId(mixed $val): string
{
    return preg_replace('/[^a-fA-F0-9\-]/', '', (string)$val) ?? '';
}

function generateUuid(): string
{
    $data    = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function respond(int $code, array $payload): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}
