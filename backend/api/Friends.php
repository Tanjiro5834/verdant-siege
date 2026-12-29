<?php
/**
 * Verdant Siege — Friends & Direct 1v1 Challenge API
 * ─────────────────────────────────────────────────────────────
 * All endpoints require JWT auth (Authorization: Bearer <token>).
 *
 * Actions:
 *   GET  list               → heartbeat presence + friends + pending requests + active challenges
 *   GET  search             → search users by username/display_name with relationship status
 *   POST request            → send friend request (auto-accepts if mutual pending request exists)
 *   POST respond            → accept or decline an incoming friend request
 *   POST remove             → remove an existing friend or cancel an outgoing request
 *   POST challenge_send     → invite an online friend to a direct 1v1 match (mode + side choice)
 *   POST challenge_respond  → accept (spawns active PvP match) or decline an incoming challenge
 *   POST challenge_cancel   → cancel a pending outgoing challenge
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../utils/Database.php';
require_once __DIR__ . '/../service/AuthService.php';

const CACHE_ROOT      = __DIR__ . '/../cache/';
const QUEUE_DIR       = CACHE_ROOT . 'queue/';
const CHALLENGE_DIR   = CACHE_ROOT . 'challenges/';
const PRESENCE_FILE   = CACHE_ROOT . 'presence.json';
const ONLINE_TTL      = 30;    // seconds since last heartbeat to count as online
const CHALLENGE_TTL   = 25;    // seconds before an unanswered 1v1 challenge expires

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

foreach ([CACHE_ROOT, QUEUE_DIR, CHALLENGE_DIR] as $dir) {
    if (!is_dir($dir)) mkdir($dir, 0755, true);
}

$db          = Database::getInstance()->getConnection();
$authService = new AuthService($db);

$body   = jsonBody();
$player = authenticateUser($body, $authService, $db);
$action = $_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? 'list';

try {
    match ($action) {
        'list'              => actionList($player, $db),
        'search'            => actionSearch($player, $db),
        'request'           => actionRequest($body, $player, $db),
        'respond'           => actionRespond($body, $player, $db),
        'remove'            => actionRemove($body, $player, $db),
        'challenge_send'    => actionChallengeSend($body, $player, $db),
        'challenge_respond' => actionChallengeRespond($body, $player, $db),
        'challenge_cancel'  => actionChallengeCancel($body, $player),
        default             => respond(400, ['error' => "Unknown action: {$action}"])
    };
} catch (Throwable $e) {
    respond(500, ['error' => 'Server error', 'detail' => $e->getMessage()]);
}


// ═══════════════════════════════════════════════════════════
// AUTH
// ═══════════════════════════════════════════════════════════

function authenticateUser(array $body, AuthService $auth, PDO $db): array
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
        SELECT id, username, display_name, avatar_url, favorite_unit, elo_rating, is_active, is_banned
        FROM users WHERE id = ? LIMIT 1
    ");
    $stmt->execute([$uid]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$u || !(int)$u['is_active'] || (int)$u['is_banned']) {
        respond(403, ['error' => 'Account unavailable']);
    }

    return [
        'user_id'      => (int)$u['id'],
        'username'     => (string)$u['username'],
        'display_name' => (string)($u['display_name'] ?: $u['username']),
        'avatar_url'   => $u['avatar_url'],
        'elo'          => (int)$u['elo_rating'],
    ];
}


// ═══════════════════════════════════════════════════════════
// ACTIONS — FRIENDSHIPS & PRESENCE
// ═══════════════════════════════════════════════════════════

function actionList(array $player, PDO $db): void
{
    $myId     = $player['user_id'];
    $presence = touchPresence($myId);

    // 1. Accepted friends
    $stmt = $db->prepare("
        SELECT
            f.id AS friendship_id,
            u.id AS user_id,
            u.username,
            u.display_name,
            u.avatar_url,
            u.favorite_unit,
            u.elo_rating,
            u.last_login_at
        FROM friends f
        JOIN users u ON u.id = CASE WHEN f.requester_id = ? THEN f.addressee_id ELSE f.requester_id END
        WHERE (f.requester_id = ? OR f.addressee_id = ?)
          AND f.status = 'accepted'
          AND u.is_active = 1 AND u.is_banned = 0
        ORDER BY u.username ASC
    ");
    $stmt->execute([$myId, $myId, $myId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Check active games for all friend IDs in one query
    $friendIds   = array_map(fn($r) => (int)$r['user_id'], $rows);
    $activeGames = fetchActiveGamesMap($friendIds, $db);

    $now     = time();
    $friends = [];
    foreach ($rows as $r) {
        $fid      = (int)$r['user_id'];
        $lastSeen = isset($presence[(string)$fid]) ? (int)$presence[(string)$fid] : 0;

        if (isset($activeGames[$fid])) {
            $mode       = ucfirst($activeGames[$fid]);
            $status     = 'in-game';
            $statusText = "Playing {$mode}";
        } elseif ($lastSeen > 0 && ($now - $lastSeen) <= ONLINE_TTL) {
            $status     = 'online';
            $statusText = 'In Lobby';
        } else {
            $status     = 'offline';
            $refTs      = $lastSeen > 0 ? $lastSeen : ($r['last_login_at'] ? strtotime((string)$r['last_login_at']) : 0);
            $statusText = $refTs > 0 ? formatAgo($now - $refTs) : 'Offline';
        }

        $friends[] = [
            'friendship_id' => (int)$r['friendship_id'],
            'user_id'       => $fid,
            'username'      => $r['username'],
            'display_name'  => $r['display_name'] ?: $r['username'],
            'avatar_url'    => $r['avatar_url'],
            'avatar_emoji'  => unitEmoji($r['favorite_unit']),
            'elo_rating'    => (int)$r['elo_rating'],
            'status'        => $status,
            'status_text'   => $statusText,
        ];
    }

    // Sort: online first, then in-game, then offline
    $order = ['online' => 0, 'in-game' => 1, 'offline' => 2];
    usort($friends, fn($a, $b) => ($order[$a['status']] <=> $order[$b['status']]) ?: strcasecmp($a['username'], $b['username']));

    // 2. Incoming pending friend requests
    $inStmt = $db->prepare("
        SELECT f.id AS friendship_id, f.created_at,
               u.id AS user_id, u.username, u.display_name, u.avatar_url, u.favorite_unit, u.elo_rating
        FROM friends f
        JOIN users u ON u.id = f.requester_id
        WHERE f.addressee_id = ? AND f.status = 'pending'
          AND u.is_active = 1 AND u.is_banned = 0
        ORDER BY f.created_at DESC
    ");
    $inStmt->execute([$myId]);
    $incoming = array_map(fn($r) => [
        'friendship_id' => (int)$r['friendship_id'],
        'user_id'       => (int)$r['user_id'],
        'username'      => $r['username'],
        'display_name'  => $r['display_name'] ?: $r['username'],
        'avatar_url'    => $r['avatar_url'],
        'avatar_emoji'  => unitEmoji($r['favorite_unit']),
        'elo_rating'    => (int)$r['elo_rating'],
    ], $inStmt->fetchAll(PDO::FETCH_ASSOC));

    // 3. Outgoing pending friend requests
    $outStmt = $db->prepare("
        SELECT f.id AS friendship_id, f.created_at,
               u.id AS user_id, u.username, u.display_name, u.elo_rating
        FROM friends f
        JOIN users u ON u.id = f.addressee_id
        WHERE f.requester_id = ? AND f.status = 'pending'
        ORDER BY f.created_at DESC
    ");
    $outStmt->execute([$myId]);
    $outgoing = array_map(fn($r) => [
        'friendship_id' => (int)$r['friendship_id'],
        'user_id'       => (int)$r['user_id'],
        'username'      => $r['username'],
        'display_name'  => $r['display_name'] ?: $r['username'],
        'elo_rating'    => (int)$r['elo_rating'],
    ], $outStmt->fetchAll(PDO::FETCH_ASSOC));

    // 4. Active 1v1 challenges involving this player
    [$inChallenge, $outChallenge] = inspectChallengesForUser($myId);

    // Count total online users across presence map for lobby header counter
    $onlineTotal = 0;
    foreach ($presence as $ts) {
        if (($now - (int)$ts) <= ONLINE_TTL) $onlineTotal++;
    }

    respond(200, [
        'success'            => true,
        'friends'            => $friends,
        'incoming_requests'  => $incoming,
        'outgoing_requests'  => $outgoing,
        'incoming_challenge' => $inChallenge,
        'outgoing_challenge' => $outChallenge,
        'online_total'       => max(1, $onlineTotal),
    ]);
}


function actionSearch(array $player, PDO $db): void
{
    $myId = $player['user_id'];
    $q    = trim((string)($_GET['q'] ?? ''));

    if (strlen($q) < 2) {
        respond(200, ['success' => true, 'users' => []]);
    }

    $like = '%' . $q . '%';
    $stmt = $db->prepare("
        SELECT u.id, u.username, u.display_name, u.avatar_url, u.favorite_unit, u.elo_rating,
               f.id AS friendship_id, f.requester_id, f.addressee_id, f.status AS rel_status
        FROM users u
        LEFT JOIN friends f
          ON (f.requester_id = ? AND f.addressee_id = u.id)
          OR (f.requester_id = u.id AND f.addressee_id = ?)
        WHERE u.id != ?
          AND u.is_active = 1 AND u.is_banned = 0
          AND (u.username LIKE ? OR u.display_name LIKE ?)
        ORDER BY u.elo_rating DESC
        LIMIT 8
    ");
    $stmt->execute([$myId, $myId, $myId, $like, $like]);

    $users = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rel = 'none';
        if ($r['rel_status'] === 'accepted') {
            $rel = 'friends';
        } elseif ($r['rel_status'] === 'blocked') {
            continue;
        } elseif ($r['rel_status'] === 'pending') {
            $rel = ((int)$r['requester_id'] === $myId) ? 'outgoing_pending' : 'incoming_pending';
        }

        $users[] = [
            'user_id'       => (int)$r['id'],
            'username'      => $r['username'],
            'display_name'  => $r['display_name'] ?: $r['username'],
            'avatar_emoji'  => unitEmoji($r['favorite_unit']),
            'elo_rating'    => (int)$r['elo_rating'],
            'relation'      => $rel,
            'friendship_id' => $r['friendship_id'] ? (int)$r['friendship_id'] : null,
        ];
    }

    respond(200, ['success' => true, 'users' => $users]);
}


function actionRequest(array $body, array $player, PDO $db): void
{
    $myId     = $player['user_id'];
    $targetId = isset($body['target_id']) ? (int)$body['target_id'] : 0;
    $username = trim((string)($body['username'] ?? ''));

    if ($targetId > 0) {
        $stmt = $db->prepare("SELECT id, username FROM users WHERE id = ? AND is_active = 1 AND is_banned = 0 LIMIT 1");
        $stmt->execute([$targetId]);
    } elseif ($username !== '') {
        $stmt = $db->prepare("SELECT id, username FROM users WHERE LOWER(username) = LOWER(?) AND is_active = 1 AND is_banned = 0 LIMIT 1");
        $stmt->execute([$username]);
    } else {
        respond(400, ['error' => 'Provide a username to add']);
    }

    $target = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        respond(404, ['error' => 'Player not found']);
    }

    $themId   = (int)$target['id'];
    $themName = (string)$target['username'];
    if ($themId === $myId) {
        respond(400, ['error' => 'You cannot add yourself']);
    }

    $chk = $db->prepare("
        SELECT id, requester_id, addressee_id, status
        FROM friends
        WHERE (requester_id = ? AND addressee_id = ?)
           OR (requester_id = ? AND addressee_id = ?)
        LIMIT 1
    ");
    $chk->execute([$myId, $themId, $themId, $myId]);
    $existing = $chk->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        if ($existing['status'] === 'accepted') {
            respond(400, ['error' => "You are already friends with {$themName}"]);
        }
        if ($existing['status'] === 'blocked') {
            respond(403, ['error' => 'Unable to send friend request']);
        }
        // Mutual pending request: they already sent one to us!
        if ((int)$existing['requester_id'] === $themId) {
            $db->prepare("UPDATE friends SET status = 'accepted', updated_at = NOW() WHERE id = ?")
               ->execute([$existing['id']]);
            respond(200, [
                'success' => true,
                'status'  => 'accepted',
                'message' => "🌻 {$themName} had already requested you — you are now friends!",
            ]);
        }
        respond(400, ['error' => "Friend request already sent to {$themName}"]);
    }

    $db->prepare("INSERT INTO friends (requester_id, addressee_id, status) VALUES (?, ?, 'pending')")
       ->execute([$myId, $themId]);

    respond(201, [
        'success' => true,
        'status'  => 'pending',
        'message' => "🌱 Friend request sent to {$themName}!",
    ]);
}


function actionRespond(array $body, array $player, PDO $db): void
{
    $myId         = $player['user_id'];
    $friendshipId = (int)($body['friendship_id'] ?? 0);
    $decision     = strtolower(trim((string)($body['decision'] ?? '')));

    if (!$friendshipId || !in_array($decision, ['accept', 'decline'], true)) {
        respond(400, ['error' => 'Missing friendship_id or valid decision']);
    }

    $stmt = $db->prepare("
        SELECT f.id, u.username
        FROM friends f
        JOIN users u ON u.id = f.requester_id
        WHERE f.id = ? AND f.addressee_id = ? AND f.status = 'pending'
        LIMIT 1
    ");
    $stmt->execute([$friendshipId, $myId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        respond(404, ['error' => 'Friend request not found']);
    }

    if ($decision === 'accept') {
        $db->prepare("UPDATE friends SET status = 'accepted', updated_at = NOW() WHERE id = ?")
           ->execute([$friendshipId]);
        respond(200, [
            'success' => true,
            'status'  => 'accepted',
            'message' => "🌻 You and {$row['username']} are now friends!",
        ]);
    }

    $db->prepare("DELETE FROM friends WHERE id = ?")->execute([$friendshipId]);
    respond(200, [
        'success' => true,
        'status'  => 'declined',
        'message' => 'Friend request declined',
    ]);
}


function actionRemove(array $body, array $player, PDO $db): void
{
    $myId     = $player['user_id'];
    $friendId = (int)($body['friend_id'] ?? 0);

    if (!$friendId) {
        respond(400, ['error' => 'Missing friend_id']);
    }

    $stmt = $db->prepare("
        DELETE FROM friends
        WHERE (requester_id = ? AND addressee_id = ?)
           OR (requester_id = ? AND addressee_id = ?)
    ");
    $stmt->execute([$myId, $friendId, $friendId, $myId]);

    respond(200, [
        'success' => true,
        'removed' => $stmt->rowCount() > 0,
        'message' => 'Removed from friends list',
    ]);
}


// ═══════════════════════════════════════════════════════════
// ACTIONS — DIRECT 1V1 FRIEND CHALLENGES
// ═══════════════════════════════════════════════════════════

function actionChallengeSend(array $body, array $player, PDO $db): void
{
    $myId     = $player['user_id'];
    $friendId = (int)($body['friend_id'] ?? 0);
    $mode     = in_array($body['mode'] ?? '', ['casual', 'ranked'], true) ? $body['mode'] : 'casual';
    $hostSide = in_array($body['host_side'] ?? '', ['random', 'plants', 'zombies'], true) ? $body['host_side'] : 'random';

    if (!$friendId || $friendId === $myId) {
        respond(400, ['error' => 'Invalid friend selected']);
    }

    // Verify accepted friendship + load target player details
    $stmt = $db->prepare("
        SELECT u.id, u.username, u.display_name, u.elo_rating
        FROM friends f
        JOIN users u ON u.id = ?
        WHERE ((f.requester_id = ? AND f.addressee_id = ?) OR (f.requester_id = ? AND f.addressee_id = ?))
          AND f.status = 'accepted'
          AND u.is_active = 1 AND u.is_banned = 0
        LIMIT 1
    ");
    $stmt->execute([$friendId, $myId, $friendId, $friendId, $myId]);
    $friend = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$friend) {
        respond(403, ['error' => 'You can only challenge accepted friends']);
    }

    // Check target isn't currently in an active game
    $activeMap = fetchActiveGamesMap([$myId, $friendId], $db);
    if (isset($activeMap[$friendId])) {
        respond(400, ['error' => "{$friend['username']} is already in an active match"]);
    }

    // Cancel any older pending challenge sent by this user
    cancelPendingChallengesBySender($myId);

    $challengeId = generateUuid();
    $now         = time();
    $challenge   = [
        'challenge_id' => $challengeId,
        'mode'         => $mode,
        'host_side'    => $hostSide,
        'status'       => 'pending',
        'challenger'   => [
            'user_id'  => $myId,
            'username' => $player['username'],
            'elo'      => $player['elo'],
        ],
        'target'       => [
            'user_id'  => (int)$friend['id'],
            'username' => (string)$friend['username'],
            'elo'      => (int)$friend['elo_rating'],
        ],
        'created_at'   => $now,
        'expires_at'   => $now + CHALLENGE_TTL,
        'match_id'     => null,
        'plant_uid'    => null,
        'zombie_uid'   => null,
    ];

    writeJson(challengeFile($challengeId), $challenge);

    respond(201, [
        'success'      => true,
        'challenge_id' => $challengeId,
        'expires_in'   => CHALLENGE_TTL,
        'challenge'    => formatChallengeForUser($challenge, $myId),
        'message'      => "⚔️ Challenge sent to {$friend['username']}!",
    ]);
}


function actionChallengeRespond(array $body, array $player, PDO $db): void
{
    $myId        = $player['user_id'];
    $challengeId = cleanId($body['challenge_id'] ?? '');
    $decision    = strtolower(trim((string)($body['decision'] ?? '')));

    if (!$challengeId || !in_array($decision, ['accept', 'decline'], true)) {
        respond(400, ['error' => 'Missing challenge_id or valid decision']);
    }

    $file = challengeFile($challengeId);
    if (!file_exists($file)) {
        respond(404, ['error' => 'Challenge expired or not found']);
    }

    $result = null;
    $code   = 200;

    withFileLock($file, function () use ($file, $myId, $decision, &$result, &$code) {
        $ch = readJson($file);
        if (!is_array($ch)) {
            $code   = 404;
            $result = ['error' => 'Challenge not found'];
            return;
        }

        if ((int)$ch['target']['user_id'] !== $myId) {
            $code   = 403;
            $result = ['error' => 'This challenge is not for you'];
            return;
        }

        $now = time();
        if ($ch['status'] !== 'pending' || $now > (int)$ch['expires_at']) {
            if ($ch['status'] === 'pending') {
                $ch['status'] = 'expired';
                writeJson($file, $ch);
            }
            $code   = 400;
            $result = ['error' => "Challenge is {$ch['status']}", 'status' => $ch['status']];
            return;
        }

        if ($decision === 'decline') {
            $ch['status']   = 'declined';
            $ch['ended_at'] = $now;
            writeJson($file, $ch);
            $result = ['success' => true, 'status' => 'declined'];
            return;
        }

        // ACCEPT: assign sides and write an active match record compatible with Game.php
        $hostSide = $ch['host_side'] ?? 'random';
        $hostIsPlants = match ($hostSide) {
            'plants'  => true,
            'zombies' => false,
            default   => random_int(0, 1) === 0,
        };

        $plantPlayer  = $hostIsPlants ? $ch['challenger'] : $ch['target'];
        $zombiePlayer = $hostIsPlants ? $ch['target']     : $ch['challenger'];
        $matchId      = generateUuid();

        $match = [
            'match_id'      => $matchId,
            'mode'          => $ch['mode'],
            'status'        => 'active',
            'is_challenge'  => true,
            'plant_player'  => $plantPlayer,
            'zombie_player' => $zombiePlayer,
            'confirmed'     => ['plants' => true, 'zombies' => true],
            'created_at'    => $now,
            'started_at'    => $now,
            'ended_at'      => null,
            'winner'        => null,
        ];
        writeJson(QUEUE_DIR . "match_{$matchId}.json", $match);

        $ch['status']     = 'accepted';
        $ch['match_id']   = $matchId;
        $ch['plant_uid']  = (int)$plantPlayer['user_id'];
        $ch['zombie_uid'] = (int)$zombiePlayer['user_id'];
        $ch['ended_at']   = $now;
        writeJson($file, $ch);

        $mySide = ((int)$plantPlayer['user_id'] === $myId) ? 'plants' : 'zombies';
        $result = [
            'success'  => true,
            'status'   => 'accepted',
            'match_id' => $matchId,
            'side'     => $mySide,
            'mode'     => $ch['mode'],
        ];
    });

    respond($code, $result);
}


function actionChallengeCancel(array $body, array $player): void
{
    $myId        = $player['user_id'];
    $challengeId = cleanId($body['challenge_id'] ?? '');

    if (!$challengeId) {
        respond(400, ['error' => 'Missing challenge_id']);
    }

    $file = challengeFile($challengeId);
    if (!file_exists($file)) {
        respond(200, ['success' => true, 'status' => 'cancelled']);
    }

    withFileLock($file, function () use ($file, $myId) {
        $ch = readJson($file);
        if (!is_array($ch)) return;
        if ((int)$ch['challenger']['user_id'] === $myId && $ch['status'] === 'pending') {
            $ch['status']   = 'cancelled';
            $ch['ended_at'] = time();
            writeJson($file, $ch);
        }
    });

    respond(200, ['success' => true, 'status' => 'cancelled']);
}


// ═══════════════════════════════════════════════════════════
// PRESENCE & CHALLENGE HELPERS
// ═══════════════════════════════════════════════════════════

function touchPresence(int $userId): array
{
    $map = [];
    withFileLock(PRESENCE_FILE, function () use ($userId, &$map) {
        $now    = time();
        $loaded = readJson(PRESENCE_FILE);
        $map    = is_array($loaded) ? $loaded : [];

        // Purge presence entries older than 24 hours to keep the file tiny
        foreach ($map as $k => $ts) {
            if (($now - (int)$ts) > 86400) unset($map[$k]);
        }

        $map[(string)$userId] = $now;
        writeJson(PRESENCE_FILE, $map);
    });
    return $map;
}

function fetchActiveGamesMap(array $userIds, PDO $db): array
{
    if (empty($userIds)) return [];
    $placeholders = implode(',', array_fill(0, count($userIds), '?'));
    $stmt = $db->prepare("
        SELECT mode, plant_player_id, zombie_player_id
        FROM games
        WHERE status = 'active'
          AND TIMESTAMPDIFF(MINUTE, updated_at, NOW()) < 15
          AND (plant_player_id IN ({$placeholders}) OR zombie_player_id IN ({$placeholders}))
    ");
    $stmt->execute(array_merge($userIds, $userIds));

    $active = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $g) {
        if ($g['plant_player_id'])  $active[(int)$g['plant_player_id']]  = $g['mode'];
        if ($g['zombie_player_id']) $active[(int)$g['zombie_player_id']] = $g['mode'];
    }
    return $active;
}

function inspectChallengesForUser(int $userId): array
{
    $now      = time();
    $incoming = null;
    $outgoing = null;

    foreach (glob(CHALLENGE_DIR . 'challenge_*.json') ?: [] as $file) {
        $ch = readJson($file);
        if (!is_array($ch)) continue;

        $age = $now - (int)($ch['created_at'] ?? 0);
        // Garbage-collect old challenge files (> 90 seconds)
        if ($age > 90) {
            @unlink($file);
            @unlink($file . '.lock');
            continue;
        }

        // Mark expired if past deadline
        if (($ch['status'] ?? '') === 'pending' && $now > (int)($ch['expires_at'] ?? 0)) {
            withFileLock($file, function () use ($file, &$ch) {
                $fresh = readJson($file);
                if (is_array($fresh) && ($fresh['status'] ?? '') === 'pending') {
                    $fresh['status'] = 'expired';
                    writeJson($file, $fresh);
                    $ch = $fresh;
                }
            });
        }

        $isTarget     = (int)($ch['target']['user_id'] ?? 0) === $userId;
        $isChallenger = (int)($ch['challenger']['user_id'] ?? 0) === $userId;

        if ($isTarget && ($ch['status'] ?? '') === 'pending') {
            $incoming = formatChallengeForUser($ch, $userId);
        }

        // Return outgoing challenge while pending OR within 15s of resolution so sender sees accept/decline
        if ($isChallenger) {
            $st = $ch['status'] ?? '';
            if ($st === 'pending' || (in_array($st, ['accepted', 'declined', 'expired'], true) && ($now - (int)($ch['ended_at'] ?? $now)) <= 15)) {
                if (!$outgoing || (int)$ch['created_at'] >= (int)($outgoing['created_at'] ?? 0)) {
                    $outgoing = formatChallengeForUser($ch, $userId);
                }
            }
        }
    }

    return [$incoming, $outgoing];
}

function cancelPendingChallengesBySender(int $userId): void
{
    foreach (glob(CHALLENGE_DIR . 'challenge_*.json') ?: [] as $file) {
        $ch = readJson($file);
        if (!is_array($ch)) continue;
        if ((int)($ch['challenger']['user_id'] ?? 0) === $userId && ($ch['status'] ?? '') === 'pending') {
            withFileLock($file, function () use ($file) {
                $m = readJson($file);
                if (is_array($m) && ($m['status'] ?? '') === 'pending') {
                    $m['status']   = 'cancelled';
                    $m['ended_at'] = time();
                    writeJson($file, $m);
                }
            });
        }
    }
}

function formatChallengeForUser(array $ch, int $userId): array
{
    $now    = time();
    $mySide = null;
    if (!empty($ch['plant_uid'])) {
        $mySide = ((int)$ch['plant_uid'] === $userId) ? 'plants' : 'zombies';
    }

    $targetSideHint = match ($ch['host_side'] ?? 'random') {
        'plants'  => 'zombies',
        'zombies' => 'plants',
        default   => 'random',
    };

    return [
        'challenge_id'     => $ch['challenge_id'],
        'mode'             => $ch['mode'],
        'host_side'        => $ch['host_side'] ?? 'random',
        'target_side_hint' => $targetSideHint,
        'status'           => $ch['status'],
        'challenger'       => $ch['challenger'],
        'target'           => $ch['target'],
        'time_left'        => max(0, (int)$ch['expires_at'] - $now),
        'created_at'       => (int)$ch['created_at'],
        'match_id'         => $ch['match_id'] ?? null,
        'side'             => $mySide,
    ];
}

function challengeFile(string $id): string
{
    return CHALLENGE_DIR . "challenge_{$id}.json";
}

function unitEmoji(?string $unitKey): string
{
    return match ($unitKey) {
        'peashooter' => '🌱',
        'sunflower'  => '🌻',
        'wallnut'    => '🪨',
        'chomper'    => '🌿',
        'snowpea'    => '❄️',
        'cherrybomb' => '🍒',
        default      => '🌻',
    };
}

function formatAgo(int $secs): string
{
    if ($secs < 60)    return 'Just now';
    if ($secs < 3600)  return intdiv($secs, 60) . 'm ago';
    if ($secs < 86400) return intdiv($secs, 3600) . 'h ago';
    return intdiv($secs, 86400) . 'd ago';
}


// ═══════════════════════════════════════════════════════════
// FILE LOCKING & UTILS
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
