<?php
/**
 * Verdant Siege — Live Lobby & In-Game Match Chat API
 * ─────────────────────────────────────────────────────────────
 * All endpoints require JWT auth (Authorization: Bearer <token>).
 *
 * Actions:
 *   GET  poll  → fetch messages with id > since_id for 'lobby' or 'match'
 *   POST send  → validate, rate-limit, and append a message/emote to 'lobby' or 'match'
 *                (match messages also wake Game.php's SSE tick file for instant delivery)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../utils/Database.php';
require_once __DIR__ . '/../service/AuthService.php';

const CACHE_ROOT       = __DIR__ . '/../cache/';
const CHAT_DIR         = CACHE_ROOT . 'chat/';
const GAME_CACHE_DIR   = CACHE_ROOT . 'game/';
const QUEUE_CACHE_DIR  = CACHE_ROOT . 'queue/';
const LOBBY_MAX_MSGS   = 60;
const MATCH_MAX_MSGS   = 50;
const LOBBY_MAX_LEN    = 140;
const MATCH_MAX_LEN    = 120;
const MIN_INTERVAL_MS  = 900;   // anti-spam: min 0.9s between messages per user

// ── HEADERS & CORS ──────────────────────────────────────────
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

foreach ([CACHE_ROOT, CHAT_DIR, GAME_CACHE_DIR] as $dir) {
    if (!is_dir($dir)) mkdir($dir, 0755, true);
}

$db          = Database::getInstance()->getConnection();
$authService = new AuthService($db);

$body   = jsonBody();
$player = authenticateChatUser($body, $authService, $db);
$action = $_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? 'poll';

try {
    match ($action) {
        'poll'  => actionPoll($player, $db),
        'send'  => actionSend($body, $player, $db),
        default => respond(400, ['error' => "Unknown action: {$action}"])
    };
} catch (Throwable $e) {
    respond(500, ['error' => 'Server error', 'detail' => $e->getMessage()]);
}


// ═══════════════════════════════════════════════════════════
// AUTH
// ═══════════════════════════════════════════════════════════

function authenticateChatUser(array $body, AuthService $auth, PDO $db): array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $token  = '';
    if (str_starts_with($header, 'Bearer ')) {
        $token = trim(substr($header, 7));
    }
    if ($token === '') {
        $token = (string)($body['token'] ?? $_GET['token'] ?? '');
    }
    if ($token === '') {
        respond(401, ['error' => 'Authentication required']);
    }

    try {
        $claims = $auth->verifyToken($token);
    } catch (Throwable $e) {
        respond(401, ['error' => 'Invalid or expired token']);
    }

    $uid  = (int)($claims['user_id'] ?? 0);
    $stmt = $db->prepare("
        SELECT id, username, display_name, elo_rating, is_active, is_banned
        FROM users WHERE id = ? LIMIT 1
    ");
    $stmt->execute([$uid]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$u || !(int)$u['is_active'] || (int)$u['is_banned']) {
        respond(403, ['error' => 'Account unavailable']);
    }

    return [
        'user_id'  => (int)$u['id'],
        'username' => (string)$u['username'],
        'elo'      => (int)$u['elo_rating'],
    ];
}


// ═══════════════════════════════════════════════════════════
// ACTIONS
// ═══════════════════════════════════════════════════════════

function actionPoll(array $player, PDO $db): void
{
    $channel = ($_GET['channel'] ?? 'lobby') === 'match' ? 'match' : 'lobby';
    $sinceId = max(0, (int)($_GET['since_id'] ?? 0));

    if ($channel === 'match') {
        $matchId = cleanId($_GET['match_id'] ?? '');
        if (!$matchId) respond(400, ['error' => 'Missing match_id']);
        $side = verifyMatchParticipant($matchId, $player['user_id'], $db);
        if (!$side) respond(403, ['error' => 'You are not a player in this match']);
        $file = matchChatFile($matchId);
    } else {
        $file = lobbyChatFile();
    }

    $store    = readChatStore($file);
    $all      = $store['messages'];
    $latestId = $store['last_id'];

    if ($sinceId > 0) {
        $messages = array_values(array_filter($all, fn($m) => (int)$m['id'] > $sinceId));
    } else {
        $messages = array_slice($all, -35);
    }

    respond(200, [
        'success'   => true,
        'channel'   => $channel,
        'latest_id' => $latestId,
        'messages'  => $messages,
    ]);
}


function actionSend(array $body, array $player, PDO $db): void
{
    $channel = ($body['channel'] ?? 'lobby') === 'match' ? 'match' : 'lobby';
    $kind    = ($body['kind'] ?? 'text') === 'emote' ? 'emote' : 'text';
    $rawText = trim((string)($body['text'] ?? ''));

    // Strip control characters and collapse excessive whitespace
    $cleanText = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $rawText) ?? '';
    $cleanText = trim(preg_replace('/\s+/u', ' ', $cleanText) ?? '');

    if ($cleanText === '') {
        respond(400, ['error' => 'Message cannot be empty']);
    }

    $maxLen = $channel === 'match' ? MATCH_MAX_LEN : LOBBY_MAX_LEN;
    if (mb_strlen($cleanText, 'UTF-8') > $maxLen) {
        $cleanText = mb_substr($cleanText, 0, $maxLen, 'UTF-8');
    }

    $matchId = '';
    $side    = null;
    if ($channel === 'match') {
        $matchId = cleanId($body['match_id'] ?? '');
        if (!$matchId) respond(400, ['error' => 'Missing match_id']);
        $side = verifyMatchParticipant($matchId, $player['user_id'], $db);
        if (!$side) respond(403, ['error' => 'You are not a player in this match']);
        $file   = matchChatFile($matchId);
        $maxCap = MATCH_MAX_MSGS;
    } else {
        $file   = lobbyChatFile();
        $maxCap = LOBBY_MAX_MSGS;
    }

    $createdMsg = null;
    $rateError  = false;
    $latestId   = 0;

    withFileLock($file, function () use (
        $file, $player, $channel, $kind, $cleanText, $side, $maxCap,
        &$createdMsg, &$rateError, &$latestId
    ) {
        $store = readChatStore($file);
        $nowMs = (int)round(microtime(true) * 1000);

        // Per-user rate limit check against the most recent message by this user
        for ($i = count($store['messages']) - 1; $i >= 0; $i--) {
            $prev = $store['messages'][$i];
            if ((int)$prev['user_id'] === $player['user_id']) {
                $prevMs = (int)($prev['ts_ms'] ?? ((int)$prev['created_at'] * 1000));
                if (($nowMs - $prevMs) < MIN_INTERVAL_MS) {
                    $rateError = true;
                }
                break;
            }
        }

        if ($rateError) return;

        $nextId = (int)$store['last_id'] + 1;
        $msg = [
            'id'         => $nextId,
            'user_id'    => $player['user_id'],
            'username'   => $player['username'],
            'elo'        => $player['elo'],
            'side'       => $side,
            'kind'       => $kind,
            'color'      => $side ? ($side === 'plants' ? 'green' : 'purple') : pickLobbyColor($player['user_id'], $player['elo']),
            'text'       => $cleanText,
            'created_at' => time(),
            'ts_ms'      => $nowMs,
        ];

        $store['last_id']    = $nextId;
        $store['messages'][] = $msg;
        if (count($store['messages']) > $maxCap) {
            $store['messages'] = array_slice($store['messages'], -$maxCap);
        }

        writeJson($file, $store);
        $createdMsg = $msg;
        $latestId   = $nextId;
    });

    if ($rateError) {
        respond(429, ['error' => 'Slow down a bit before sending another message! 🌱']);
    }

    // Wake Game.php SSE stream so both match tabs get the chat/emote immediately
    if ($channel === 'match' && $matchId !== '') {
        file_put_contents(GAME_CACHE_DIR . "tick_{$matchId}.txt", (string)microtime(true), LOCK_EX);
    }

    respond(201, [
        'success'   => true,
        'latest_id' => $latestId,
        'message'   => $createdMsg,
    ]);
}


// ═══════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════

function verifyMatchParticipant(string $matchId, int $userId, PDO $db): ?string
{
    $stmt = $db->prepare("SELECT plant_player_id, zombie_player_id FROM games WHERE match_uuid = ? LIMIT 1");
    $stmt->execute([$matchId]);
    $g = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($g) {
        if ((int)$g['plant_player_id']  === $userId) return 'plants';
        if ((int)$g['zombie_player_id'] === $userId) return 'zombies';
        return null;
    }

    $qFile = QUEUE_CACHE_DIR . "match_{$matchId}.json";
    if (!file_exists($qFile)) return null;
    $m = readJson($qFile);
    if (!is_array($m)) return null;
    if ((int)($m['plant_player']['user_id'] ?? 0)  === $userId) return 'plants';
    if ((int)($m['zombie_player']['user_id'] ?? 0) === $userId) return 'zombies';
    return null;
}

function pickLobbyColor(int $userId, int $elo): string
{
    if ($elo >= 1600) return 'yellow';
    $palette = ['green', 'purple', 'yellow', 'orange'];
    return $palette[$userId % count($palette)];
}

function lobbyChatFile(): string
{
    return CHAT_DIR . 'lobby.json';
}

function matchChatFile(string $matchId): string
{
    return CHAT_DIR . "match_{$matchId}.json";
}

function readChatStore(string $file): array
{
    $data = readJson($file);
    if (!is_array($data) || !isset($data['messages']) || !is_array($data['messages'])) {
        return ['last_id' => 0, 'messages' => []];
    }
    return [
        'last_id'  => (int)($data['last_id'] ?? 0),
        'messages' => array_values($data['messages']),
    ];
}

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

function respond(int $code, array $payload): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}
