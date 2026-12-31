<?php
/**
 * Verdant Siege — Game API (turn-based PvP, server-authoritative)
 * ─────────────────────────────────────────────────────────────
 * Actions:
 *   POST init         → join the match, get full state + unit catalog
 *   POST place_unit   → validate (side, zone, cost, allowance) and place a unit
 *   POST remove_unit  → plant shovel: remove own plant on your turn for 50% sun refund
 *   POST end_turn     → run combat/movement for the side, hand the turn over
 *   POST surrender    → forfeit
 *   GET  state        → snapshot (also usable as a polling fallback)
 *   GET  stream       → SSE stream, pushes a snapshot whenever the match changes
 *
 * Rules:
 *   - Plants place in columns 0–3, zombies in 5–8.
 *   - Plants pay sun (income: +25 base daylight + 25 per sunflower at end of plant turn,
 *     plus +50 wave-clear bonus).
 *   - Zombies pay brain (+2 every zombie turn, +1 wave-clear bonus). ONLY the zombie
 *     player spawns zombies; each wave has a deploy allowance (WAVE_BASE + wave).
 *   - A wave is cleared once its allowance is deployed and no zombie is alive.
 *   - Turn timer is enforced here; 3 consecutive missed turns = forfeit.
 *   - Match end computes real Elo changes, updates streaks/wins/losses/coins in `users`,
 *     and writes `match_history` rows for both players.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../utils/Database.php';
require_once __DIR__ . '/../utils/UnitCatalog.php';
require_once __DIR__ . '/../service/AuthService.php';

// ── CONFIG ────────────────────────────────────────────────────
const GAME_CACHE_DIR    = __DIR__ . '/../cache/game/';
const QUEUE_CACHE_DIR   = __DIR__ . '/../cache/queue/';
const CHAT_CACHE_DIR    = __DIR__ . '/../cache/chat/';
const SSE_TIMEOUT       = 55;   // seconds before the stream asks the client to reconnect
const SSE_POLL_MS       = 500;  // tick-file check interval
const TURN_TIME         = 30;   // seconds per turn
const TURN_GRACE        = 3;    // network slack before a timeout is applied
const FIRST_TURN_BONUS  = 30;   // extra seconds on turn 1 (both boards must load)
const MAX_TIMEOUTS      = 3;    // consecutive missed turns before forfeit
const ROWS              = 5;
const COLS              = 9;
const PLANT_MAX_COL     = 3;
const ZOMBIE_MIN_COL    = 5;
const START_SUN         = 150;
const START_BRAIN       = 5;
const BASE_SUN_REGEN    = 25;   // passive daylight sun per plant turn (prevents 0-sun soft-lock)
const WAVE_BONUS_SUN    = 50;   // bonus sun awarded to plants when a wave is cleared
const WAVE_BONUS_BRAIN  = 1;    // bonus brain awarded to zombies entering a new wave
const BRAIN_REGEN       = 2;
const MAX_SUN           = 999;
const MAX_BRAIN         = 99;
const WAVE_BASE         = 2;    // wave N allows WAVE_BASE + N zombie deployments
const ELO_K_RANKED      = 32;
const ELO_K_CASUAL      = 12;

// ── CORS & PREFLIGHT ──────────────────────────────────────────
$origin = $_SERVER['HTTP_ORIGIN'] ?? 'http://localhost';
header("Access-Control-Allow-Origin: {$origin}");
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// ── BOOTSTRAP ─────────────────────────────────────────────────
if (!is_dir(GAME_CACHE_DIR)) mkdir(GAME_CACHE_DIR, 0755, true);

$db          = Database::getInstance()->getConnection();
$authService = new AuthService($db);

$body   = jsonBody();
$token  = extractRequestToken($body);
if (!$token) respond(401, ['error' => 'No token provided']);

try {
    $player = $authService->verifyToken($token);
} catch (Throwable $e) {
    respond(401, ['error' => 'Invalid or expired token']);
}

$action = $_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? '';

try {
    match ($action) {
        'init'        => actionInit($body, $player, $db),
        'place_unit'  => actionPlaceUnit($body, $player, $db),
        'remove_unit' => actionRemoveUnit($body, $player, $db),
        'end_turn'    => actionEndTurn($body, $player, $db),
        'surrender'   => actionSurrender($body, $player, $db),
        'state'       => actionState($player, $db),
        'stream'      => actionStream($player, $db),
        default       => respond(400, ['error' => "Unknown action: {$action}"])
    };
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    respond(500, ['error' => 'Server error', 'detail' => $e->getMessage()]);
}


// ═════════════════════════════════════════════════════════════
// ACTIONS
// ═════════════════════════════════════════════════════════════

function actionInit(array $body, array $player, PDO $db): void
{
    $matchId = cleanId($body['match_id'] ?? $_GET['match_id'] ?? '');
    if (!$matchId) respond(400, ['error' => 'Missing match_id']);

    $game = getGame($matchId, $db);
    if (!$game) respond(404, ['error' => 'Match not found']);

    $userId = (int)$player['user_id'];
    $side   = determineSide($game, $userId);
    if (!$side) respond(403, ['error' => 'You are not a player in this match']);

    maybeTimeout($matchId, $db);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $userId, $db);
    respond(200, array_merge($payload, [
        'success' => true,
        'game_id' => (int)$game['id'],
        'catalog' => UnitCatalog::all(),   // client syncs costs/stats from here
    ]));
}

/** POST place_unit — Body: { match_id, unit_key, row, col } */
function actionPlaceUnit(array $body, array $player, PDO $db): void
{
    $matchId = cleanId($body['match_id'] ?? '');
    $unitKey = cleanKey($body['unit_key'] ?? '');
    $row     = isset($body['row']) ? (int)$body['row'] : -1;
    $col     = isset($body['col']) ? (int)$body['col'] : -1;

    if (!$matchId || !$unitKey) respond(400, ['error' => 'Missing match_id or unit_key']);
    if ($row < 0 || $row >= ROWS || $col < 0 || $col >= COLS) respond(400, ['error' => 'Cell is off the board']);

    $stats = UnitCatalog::get($unitKey);
    if (!$stats) respond(400, ['error' => "Unknown unit: {$unitKey}"]);

    $userId = (int)$player['user_id'];

    $db->beginTransaction();
    $game = lockGame($matchId, $db);
    if (!$game) fail($db, 404, 'Match not found');
    if ($game['status'] !== 'active') fail($db, 400, 'Game is not active');

    $side = determineSide($game, $userId);
    if (!$side) fail($db, 403, 'Not your game');

    if (timeoutDue($game)) {
        applyTimeout($game, $db);
        $db->commit();
        pushTick($matchId);
        respond(400, ['error' => 'Your turn timed out']);
    }

    if ($game['current_turn'] !== $side) fail($db, 400, "Not your turn — waiting for {$game['current_turn']} player");
    if ($stats['side'] !== $side)        fail($db, 400, "You are playing {$side} and cannot place {$unitKey}");

    if ($side === 'plants'  && $col > PLANT_MAX_COL)  fail($db, 400, 'Plants go in columns 0–3');
    if ($side === 'zombies' && $col < ZOMBIE_MIN_COL) fail($db, 400, 'Zombies go in columns 5–8');

    // Enforce tactical per-unit seed recharge cooldown
    $turnNo    = (int)$game['turn_number'];
    $cooldowns = getUnitCooldowns((int)$game['id'], $side, $turnNo, $db);
    if (!empty($cooldowns[$unitKey])) {
        $left = (int)$cooldowns[$unitKey]['turns_left'];
        $word = $left === 1 ? 'turn' : 'turns';
        fail($db, 400, ucfirst($unitKey) . " is recharging ({$left} {$word} left)");
    }

    $cost = (int)$stats['cost'];
    if ($side === 'plants') {
        if ((int)$game['plant_sun'] < $cost) fail($db, 400, 'Not enough sun');
    } else {
        if ((int)$game['zombie_brain'] < $cost) fail($db, 400, 'Not enough brain');
        $quota = waveQuota((int)$game['current_wave']);
        if ((int)$game['wave_deployed'] >= $quota) fail($db, 400, "Wave {$game['current_wave']} allowance used ({$quota}/{$quota})");
    }

    $occ = $db->prepare("SELECT id FROM game_units WHERE game_id=? AND row_pos=? AND col_pos=?");
    $occ->execute([(int)$game['id'], $row, $col]);
    if ($occ->fetch()) fail($db, 400, 'Cell already occupied');

    $insUnit = $db->prepare("
        INSERT INTO game_units (game_id, unit_key, side, row_pos, col_pos, hp, max_hp, placed_at_turn)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $insUnit->execute([(int)$game['id'], $unitKey, $side, $row, $col, $stats['hp'], $stats['hp'], (int)$game['turn_number']]);
    $newUnitId = (int)$db->lastInsertId();

    if ($side === 'plants') {
        $db->prepare("UPDATE games SET plant_sun = plant_sun - ? WHERE id=?")->execute([$cost, $game['id']]);
    } else {
        $db->prepare("UPDATE games SET zombie_brain = zombie_brain - ?, wave_deployed = wave_deployed + 1 WHERE id=?")
           ->execute([$cost, $game['id']]);
    }

    // Immediate PvZ reaction attack: if an attacking plant is placed when a zombie is already in range, fire immediately!
    $deployCombatLog = [];
    $firedUnitId     = null;
    if ($side === 'plants' && (int)($stats['atk'] ?? 0) > 0) {
        $deployCombatLog = runDeployPlantAttack((int)$game['id'], $newUnitId, $unitKey, $row, $col, $stats, $db);
        if (!empty($deployCombatLog)) {
            $firedUnitId = $newUnitId;
        }
    }

    $actionPayload = ['unit_key' => $unitKey, 'row' => $row, 'col' => $col, 'cost' => $cost];
    if ($firedUnitId !== null) {
        $actionPayload['fired_unit_id'] = $firedUnitId;
        $actionPayload['combat_log']    = $deployCombatLog;
    }
    logAction((int)$game['id'], (int)$game['turn_number'], 'place_unit', $side, $actionPayload, $db);

    $db->commit();
    pushTick($matchId);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $userId, $db);
    respond(200, array_merge($payload, [
        'success'    => true,
        'combat_log' => $deployCombatLog,
    ]));
}

/** POST remove_unit (Plant Shovel) — Body: { match_id, row, col } */
function actionRemoveUnit(array $body, array $player, PDO $db): void
{
    $matchId = cleanId($body['match_id'] ?? '');
    $row     = isset($body['row']) ? (int)$body['row'] : -1;
    $col     = isset($body['col']) ? (int)$body['col'] : -1;

    if (!$matchId) respond(400, ['error' => 'Missing match_id']);
    if ($row < 0 || $row >= ROWS || $col < 0 || $col >= COLS) respond(400, ['error' => 'Cell is off the board']);

    $userId = (int)$player['user_id'];

    $db->beginTransaction();
    $game = lockGame($matchId, $db);
    if (!$game) fail($db, 404, 'Match not found');
    if ($game['status'] !== 'active') fail($db, 400, 'Game is not active');

    $side = determineSide($game, $userId);
    if (!$side) fail($db, 403, 'Not your game');

    if (timeoutDue($game)) {
        applyTimeout($game, $db);
        $db->commit();
        pushTick($matchId);
        respond(400, ['error' => 'Your turn timed out']);
    }

    if ($side !== 'plants')              fail($db, 400, 'Only the plant player can shovel plants');
    if ($game['current_turn'] !== $side) fail($db, 400, 'You can only shovel during your turn');

    $stmt = $db->prepare("SELECT id, unit_key, side FROM game_units WHERE game_id=? AND row_pos=? AND col_pos=? LIMIT 1");
    $stmt->execute([(int)$game['id'], $row, $col]);
    $unit = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$unit || $unit['side'] !== 'plants') {
        fail($db, 400, 'No plant on that cell');
    }

    $stats  = UnitCatalog::get((string)$unit['unit_key']) ?? ['cost' => 0];
    $refund = intdiv((int)$stats['cost'], 2);

    $db->prepare("DELETE FROM game_units WHERE id=?")->execute([$unit['id']]);
    $db->prepare("UPDATE games SET plant_sun = LEAST(?, plant_sun + ?) WHERE id=?")
       ->execute([MAX_SUN, $refund, $game['id']]);

    logAction((int)$game['id'], (int)$game['turn_number'], 'remove_unit', $side,
        ['unit_key' => $unit['unit_key'], 'row' => $row, 'col' => $col, 'refund' => $refund], $db);

    $db->commit();
    pushTick($matchId);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $userId, $db);
    respond(200, array_merge($payload, ['success' => true, 'refund' => $refund]));
}

/** POST end_turn — Body: { match_id } */
function actionEndTurn(array $body, array $player, PDO $db): void
{
    $matchId = cleanId($body['match_id'] ?? '');
    if (!$matchId) respond(400, ['error' => 'Missing match_id']);

    $userId = (int)$player['user_id'];

    $db->beginTransaction();
    $game = lockGame($matchId, $db);
    if (!$game) fail($db, 404, 'Match not found');
    if ($game['status'] !== 'active') fail($db, 400, 'Game not active');

    $side = determineSide($game, $userId);
    if (!$side) fail($db, 403, 'Not your game');

    if (timeoutDue($game)) {
        applyTimeout($game, $db);
        $db->commit();
        pushTick($matchId);
        respond(400, ['error' => 'Your turn timed out']);
    }
    if ($game['current_turn'] !== $side) fail($db, 400, 'Not your turn');

    $col = $side === 'plants' ? 'plant_timeouts' : 'zombie_timeouts';
    $db->prepare("UPDATE games SET {$col}=0 WHERE id=?")->execute([$game['id']]);

    $result = advanceTurn($game, $side, $db);
    logAction((int)$game['id'], (int)$game['turn_number'], 'end_turn', $side, ['combat_log' => $result['combat_log']], $db);

    $db->commit();
    pushTick($matchId);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $userId, $db);
    respond(200, array_merge($payload, [
        'success'    => true,
        'game_over'  => $result['game_over'],
        'winner'     => $result['winner'],
        'combat_log' => $result['combat_log'],
        'game_state' => $payload,
    ]));
}

/** POST surrender — Body: { match_id } */
function actionSurrender(array $body, array $player, PDO $db): void
{
    $matchId = cleanId($body['match_id'] ?? '');
    if (!$matchId) respond(400, ['error' => 'Missing match_id']);

    $userId = (int)$player['user_id'];

    $db->beginTransaction();
    $game = lockGame($matchId, $db);
    if (!$game) fail($db, 404, 'Match not found');
    if ($game['status'] !== 'active') fail($db, 400, 'Game not active');

    $side = determineSide($game, $userId);
    if (!$side) fail($db, 403, 'Not your game');

    $winner = $side === 'plants' ? 'zombies' : 'plants';
    logAction((int)$game['id'], (int)$game['turn_number'], 'surrender', $side, ['reason' => 'surrender'], $db);
    endGame((int)$game['id'], $matchId, $winner, $db, 'surrender');

    $db->commit();
    pushTick($matchId);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $userId, $db);
    respond(200, array_merge($payload, ['success' => true, 'winner' => $winner]));
}

/** GET state — snapshot. Doubles as the polling fallback when SSE is unavailable. */
function actionState(array $player, PDO $db): void
{
    $matchId = cleanId($_GET['match_id'] ?? '');
    if (!$matchId) respond(400, ['error' => 'Missing match_id']);

    $game = getGame($matchId, $db);
    if (!$game) respond(404, ['error' => 'Match not found']);

    $userId = (int)$player['user_id'];
    $side   = determineSide($game, $userId);
    if (!$side) respond(403, ['error' => 'Not your game']);

    maybeTimeout($matchId, $db);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $userId, $db);
    respond(200, array_merge($payload, ['success' => true, 'side' => $side]));
}

/** GET stream — Server-Sent Events. */
function actionStream(array $player, PDO $db): void
{
    $matchId = cleanId($_GET['match_id'] ?? '');
    $userId  = (int)$player['user_id'];

    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) @ob_end_clean();

    $game = $matchId ? getGame($matchId, $db) : null;
    $side = $game ? determineSide($game, $userId) : null;
    if (!$game || !$side) {
        sendSSE('error', ['error' => 'Match not found or not yours']);
        exit();
    }

    set_time_limit(SSE_TIMEOUT + 5);
    $gameId    = (int)$game['id'];
    $tickFile  = tickFile($matchId);
    $lastTick  = file_exists($tickFile) ? (string)file_get_contents($tickFile) : '';
    $started   = time();
    $lastCheck = 0;
    $lastPing  = $started;

    maybeTimeout($matchId, $db);
    $state = buildStatePayload($gameId, $matchId, $side, $userId, $db);
    sendSSE('state', $state);
    if ($state['status'] === 'completed') exit();

    while (true) {
        if (connection_aborted()) break;
        $now = time();

        clearstatcache(true, $tickFile);
        if (file_exists($tickFile)) {
            $tick = (string)file_get_contents($tickFile);
            if ($tick !== $lastTick) {
                $lastTick = $tick;
                $state = buildStatePayload($gameId, $matchId, $side, $userId, $db);
                sendSSE('state', $state);
                if ($state['status'] === 'completed') break;
            }
        }

        if ($now - $lastCheck >= 2) {
            $lastCheck = $now;
            maybeTimeout($matchId, $db);
        }

        if ($now - $lastPing >= 15) {
            $lastPing = $now;
            sendSSE('ping', ['t' => $now]);
        }

        if ($now - $started >= SSE_TIMEOUT) {
            sendSSE('reconnect', ['reason' => 'timeout']);
            break;
        }

        usleep(SSE_POLL_MS * 1000);
    }
    exit();
}


// ═════════════════════════════════════════════════════════════
// TURN FLOW
// ═════════════════════════════════════════════════════════════

/**
 * Finish the current side's turn. MUST be called inside a transaction
 * holding the game row lock. Returns ['game_over','winner','combat_log'].
 */
function advanceTurn(array $game, string $side, PDO $db): array
{
    $gameId  = (int)$game['id'];
    $matchId = (string)$game['match_uuid'];

    if ($side === 'plants') {
        $log          = runPlantAttacks($gameId, $db, (int)$game['turn_number']);
        $flowerIncome = sunIncome($gameId, $db);
        $totalIncome  = BASE_SUN_REGEN + $flowerIncome;

        // Check if plant attacks wiped out the final wave's zombies
        $fresh = fetchGameById($gameId, $db);
        $wave  = (int)$fresh['current_wave'];
        if ((int)$fresh['wave_deployed'] >= waveQuota($wave) && countAliveZombies($gameId, $db) === 0) {
            if ($wave >= (int)$fresh['max_waves']) {
                endGame($gameId, $matchId, 'plants', $db, 'waves_cleared');
                return ['game_over' => true, 'winner' => 'plants', 'combat_log' => $log];
            }
            $totalIncome += WAVE_BONUS_SUN;
            $db->prepare("
                UPDATE games
                   SET current_wave = current_wave + 1,
                       wave_deployed = 0,
                       zombie_brain = LEAST(?, zombie_brain + ?)
                 WHERE id=?
            ")->execute([MAX_BRAIN, WAVE_BONUS_BRAIN, $gameId]);
            $log[] = ['type' => 'wave_cleared', 'wave' => $wave, 'next_wave' => $wave + 1, 'sun_bonus' => WAVE_BONUS_SUN];
        }

        $db->prepare("
            UPDATE games
               SET current_turn='zombies', turn_number=turn_number+1,
                   plant_sun = LEAST(?, plant_sun + ?), turn_started_at=NOW()
             WHERE id=?
        ")->execute([MAX_SUN, $totalIncome, $gameId]);

        $log[] = [
            'type'          => 'sun_income',
            'amount'        => $totalIncome,
            'sunflower_sun' => $flowerIncome,
            'passive_sun'   => BASE_SUN_REGEN,
        ];
        return ['game_over' => false, 'winner' => null, 'combat_log' => $log];
    }

    // Zombie turn: attack + march
    $log = runZombiePhase($gameId, $db);

    if (getBaseHp($gameId, $db) <= 0) {
        endGame($gameId, $matchId, 'zombies', $db, 'base_destroyed');
        return ['game_over' => true, 'winner' => 'zombies', 'combat_log' => $log];
    }

    // Wave cleared = allowance fully deployed AND nothing left alive
    $fresh = fetchGameById($gameId, $db);
    $wave  = (int)$fresh['current_wave'];
    $bonusBrain = 0;
    if ((int)$fresh['wave_deployed'] >= waveQuota($wave) && countAliveZombies($gameId, $db) === 0) {
        if ($wave >= (int)$fresh['max_waves']) {
            endGame($gameId, $matchId, 'plants', $db, 'waves_cleared');
            return ['game_over' => true, 'winner' => 'plants', 'combat_log' => $log];
        }
        $bonusBrain = WAVE_BONUS_BRAIN;
        $db->prepare("
            UPDATE games
               SET current_wave = current_wave + 1,
                   wave_deployed = 0,
                   plant_sun = LEAST(?, plant_sun + ?)
             WHERE id=?
        ")->execute([MAX_SUN, WAVE_BONUS_SUN, $gameId]);
        $log[] = ['type' => 'wave_cleared', 'wave' => $wave, 'next_wave' => $wave + 1, 'sun_bonus' => WAVE_BONUS_SUN];
    }

    $db->prepare("
        UPDATE games
           SET current_turn='plants', turn_number=turn_number+1,
               zombie_brain = LEAST(?, zombie_brain + ?), turn_started_at=NOW()
         WHERE id=?
    ")->execute([MAX_BRAIN, BRAIN_REGEN + $bonusBrain, $gameId]);

    return ['game_over' => false, 'winner' => null, 'combat_log' => $log];
}

function timeoutDue(array $game): bool
{
    if ($game['status'] !== 'active') return false;
    $limit = TURN_TIME + TURN_GRACE + ((int)$game['turn_number'] === 1 ? FIRST_TURN_BONUS : 0);
    return (int)($game['turn_elapsed'] ?? 0) > $limit;
}

/** Auto-end the stalled side's turn (inside a locked transaction). */
function applyTimeout(array $game, PDO $db): void
{
    $side    = (string)$game['current_turn'];
    $col     = $side === 'plants' ? 'plant_timeouts' : 'zombie_timeouts';
    $missed  = (int)$game[$col] + 1;
    $gameId  = (int)$game['id'];
    $matchId = (string)$game['match_uuid'];
    $turnNo  = (int)$game['turn_number'];

    $db->prepare("UPDATE games SET {$col}=? WHERE id=?")->execute([$missed, $gameId]);

    if ($missed >= MAX_TIMEOUTS) {
        logAction($gameId, $turnNo, 'surrender', $side, ['reason' => 'timeouts', 'missed' => $missed], $db);
        endGame($gameId, $matchId, $side === 'plants' ? 'zombies' : 'plants', $db, 'timeouts');
        return;
    }

    $result = advanceTurn($game, $side, $db);
    logAction($gameId, $turnNo, 'end_turn', $side, [
        'auto'       => true,
        'missed'     => $missed,
        'combat_log' => $result['combat_log'],
    ], $db);
}

/** Called by stream/state/init: time out a stalled turn if one is due. */
function maybeTimeout(string $matchId, PDO $db): void
{
    $game = getGame($matchId, $db);
    if (!$game || !timeoutDue($game)) return;

    $db->beginTransaction();
    $locked = lockGame($matchId, $db);
    if ($locked && timeoutDue($locked)) {
        applyTimeout($locked, $db);
        $db->commit();
        pushTick($matchId);
    } else {
        $db->rollBack();
    }
}


// ═════════════════════════════════════════════════════════════
// COMBAT
// ═════════════════════════════════════════════════════════════

function buildGrid(array $units): array
{
    $grid = [];
    foreach ($units as $u) {
        $u['row_pos'] = (int)$u['row_pos'];
        $u['col_pos'] = (int)$u['col_pos'];
        $u['hp']      = (int)$u['hp'];
        $grid[$u['row_pos']][$u['col_pos']] = $u;
    }
    return $grid;
}

/** Apply damage; dead units are DELETED so their cell is free again. Returns [hp_left, killed]. */
function hurtUnit(array &$grid, array $unit, int $dmg, PDO $db): array
{
    $r  = $unit['row_pos'];
    $c  = $unit['col_pos'];
    $hp = $grid[$r][$c]['hp'] - $dmg;

    if ($hp <= 0) {
        $db->prepare("DELETE FROM game_units WHERE id=?")->execute([$unit['id']]);
        unset($grid[$r][$c]);
        return [0, true];
    }
    $db->prepare("UPDATE game_units SET hp=? WHERE id=?")->execute([$hp, $unit['id']]);
    $grid[$r][$c]['hp'] = $hp;
    return [$hp, false];
}

/**
 * Immediate reaction shot when a plant is placed into a lane that already has a zombie in range.
 * Counts as that unit's attack for the current turn so turn DPS remains balanced.
 */
function runDeployPlantAttack(int $gameId, int $unitId, string $unitKey, int $r, int $c, array $stats, PDO $db): array
{
    $log  = [];
    $grid = buildGrid(getUnitsRaw($gameId, $db));

    if (!empty($stats['splash'])) {
        $targets = [];
        for ($dr = -1; $dr <= 1; $dr++) {
            for ($dc = -1; $dc <= 1; $dc++) {
                $t = $grid[$r + $dr][$c + $dc] ?? null;
                if ($t && $t['side'] === 'zombies') $targets[] = $t;
            }
        }
        if (!$targets) return [];
        foreach ($targets as $t) {
            [$left, $killed] = hurtUnit($grid, $t, (int)$stats['atk'], $db);
            $log[] = attackEntry('attack', $r, $c, $unitKey, $t, (int)$stats['atk'], $left, $killed);
        }
        $db->prepare("DELETE FROM game_units WHERE id=?")->execute([$unitId]);
        $log[] = ['type' => 'explode', 'row' => $r, 'col' => $c];
        return $log;
    }

    for ($tc = $c + 1; $tc < COLS && ($tc - $c) <= (int)$stats['range']; $tc++) {
        $t = $grid[$r][$tc] ?? null;
        if (!$t || $t['side'] !== 'zombies') continue;

        [$left, $killed] = hurtUnit($grid, $t, (int)$stats['atk'], $db);
        if (!$killed && !empty($stats['slow'])) {
            $db->prepare("UPDATE game_units SET slowed=1 WHERE id=?")->execute([$t['id']]);
        }
        $log[] = attackEntry('attack', $r, $c, $unitKey, $t, (int)$stats['atk'], $left, $killed, !empty($stats['slow']));
        break;
    }

    return $log;
}

function getAlreadyFiredUnitIds(int $gameId, int $turnNumber, PDO $db): array
{
    if ($turnNumber <= 0) return [];
    $stmt = $db->prepare("
        SELECT payload
        FROM game_actions
        WHERE game_id = ? AND turn_number = ? AND action_type = 'place_unit'
    ");
    $stmt->execute([$gameId, $turnNumber]);
    $ids = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $raw) {
        if (!$raw) continue;
        $p = json_decode((string)$raw, true);
        if (!empty($p['fired_unit_id'])) {
            $ids[(int)$p['fired_unit_id']] = true;
        }
    }
    return $ids;
}

function runPlantAttacks(int $gameId, PDO $db, int $turnNumber = 0): array
{
    $log          = [];
    $grid         = buildGrid(getUnitsRaw($gameId, $db));
    $alreadyFired = getAlreadyFiredUnitIds($gameId, $turnNumber, $db);

    for ($r = 0; $r < ROWS; $r++) {
        if (empty($grid[$r])) continue;
        $cols = array_keys($grid[$r]);
        sort($cols);

        foreach ($cols as $c) {
            $unit = $grid[$r][$c] ?? null;
            if (!$unit || $unit['side'] !== 'plants') continue;
            if (isset($alreadyFired[(int)$unit['id']])) continue;
            $stats = UnitCatalog::get($unit['unit_key']);
            if (!$stats || $stats['atk'] <= 0) continue;

            // Cherry Bomb: explode over the 3x3 area if any zombie is inside, then die.
            if (!empty($stats['splash'])) {
                $targets = [];
                for ($dr = -1; $dr <= 1; $dr++) {
                    for ($dc = -1; $dc <= 1; $dc++) {
                        $t = $grid[$r + $dr][$c + $dc] ?? null;
                        if ($t && $t['side'] === 'zombies') $targets[] = $t;
                    }
                }
                if (!$targets) continue;
                foreach ($targets as $t) {
                    [$left, $killed] = hurtUnit($grid, $t, (int)$stats['atk'], $db);
                    $log[] = attackEntry('attack', $r, $c, $unit['unit_key'], $t, (int)$stats['atk'], $left, $killed);
                }
                $db->prepare("DELETE FROM game_units WHERE id=?")->execute([$unit['id']]);
                unset($grid[$r][$c]);
                $log[] = ['type' => 'explode', 'row' => $r, 'col' => $c];
                continue;
            }

            // Single target: nearest zombie ahead within range
            for ($tc = $c + 1; $tc < COLS && ($tc - $c) <= (int)$stats['range']; $tc++) {
                $t = $grid[$r][$tc] ?? null;
                if (!$t || $t['side'] !== 'zombies') continue;

                [$left, $killed] = hurtUnit($grid, $t, (int)$stats['atk'], $db);
                if (!$killed && !empty($stats['slow'])) {
                    $db->prepare("UPDATE game_units SET slowed=1 WHERE id=?")->execute([$t['id']]);
                }
                $log[] = attackEntry('attack', $r, $c, $unit['unit_key'], $t, (int)$stats['atk'], $left, $killed, !empty($stats['slow']));
                break;   // one target per plant per turn
            }
        }
    }
    return $log;
}

function attackEntry(string $type, int $r, int $c, string $fromKey, array $target, int $dmg, int $left, bool $killed, bool $slow = false): array
{
    $e = [
        'type'    => $type,
        'from'    => ['row' => $r, 'col' => $c, 'unit' => $fromKey],
        'to'      => ['row' => $target['row_pos'], 'col' => $target['col_pos'], 'unit' => $target['unit_key']],
        'damage'  => $dmg,
        'hp_left' => $left,
    ];
    if ($killed) $e['killed'] = true;
    if ($slow)   $e['slow']   = true;
    return $e;
}

function runZombiePhase(int $gameId, PDO $db): array
{
    $log  = [];
    $grid = buildGrid(getUnitsRaw($gameId, $db));

    for ($r = 0; $r < ROWS; $r++) {
        if (empty($grid[$r])) continue;
        $cols = array_keys($grid[$r]);
        sort($cols);   // leftmost first so the front zombie frees space for those behind

        foreach ($cols as $startCol) {
            $z = $grid[$r][$startCol] ?? null;
            if (!$z || $z['side'] !== 'zombies') continue;

            $stats = UnitCatalog::get($z['unit_key']);
            if (!$stats) continue;

            $moves = (int)$stats['speed'];
            if ((int)$z['slowed'] === 1) $moves = max(0, $moves - 1);   // Snow Pea chill

            $cur = $startCol;
            while (true) {
                $next = $cur - 1;

                if ($next < 0) {
                    if ($moves <= 0) break;
                    damageBase($gameId, (int)$stats['atk'], $db);
                    $db->prepare("DELETE FROM game_units WHERE id=?")->execute([$z['id']]);
                    unset($grid[$r][$cur]);
                    $log[] = ['type' => 'base_damage', 'damage' => (int)$stats['atk'], 'row' => $r, 'unit' => $z['unit_key']];
                    break;
                }

                $occupant = $grid[$r][$next] ?? null;

                if ($occupant) {
                    if ($occupant['side'] === 'plants') {
                        [$left, $killed] = hurtUnit($grid, $occupant, (int)$stats['atk'], $db);
                        $log[] = [
                            'type'    => 'zombie_attack',
                            'from'    => ['row' => $r, 'col' => $cur, 'unit' => $z['unit_key']],
                            'to'      => ['row' => $r, 'col' => $next, 'unit' => $occupant['unit_key']],
                            'damage'  => (int)$stats['atk'],
                            'hp_left' => $left,
                            'killed'  => $killed,
                        ];
                    }
                    break;
                }

                if ($moves <= 0) break;

                $db->prepare("UPDATE game_units SET col_pos=? WHERE id=?")->execute([$next, $z['id']]);
                $z['col_pos'] = $next;
                $grid[$r][$next] = $z;
                unset($grid[$r][$cur]);
                $log[] = ['type' => 'zombie_move', 'row' => $r, 'from_col' => $cur, 'to_col' => $next, 'unit' => $z['unit_key']];
                $cur = $next;
                $moves--;
                if ($moves <= 0) break;
            }
        }
    }

    $db->prepare("UPDATE game_units SET slowed=0 WHERE game_id=?")->execute([$gameId]);
    return $log;
}


// ═════════════════════════════════════════════════════════════
// GAME HELPERS & SETTLEMENT
// ═════════════════════════════════════════════════════════════

function gameSelect(): string
{
    return "
    SELECT g.*,
           p.username   AS plant_username,
           p.elo_rating AS plant_elo,
           z.username   AS zombie_username,
           z.elo_rating AS zombie_elo,
           TIMESTAMPDIFF(SECOND, g.turn_started_at, NOW()) AS turn_elapsed
    FROM games g
    LEFT JOIN users p ON p.id = g.plant_player_id
    LEFT JOIN users z ON z.id = g.zombie_player_id
    ";
}

function fetchGameById(int $gameId, PDO $db): ?array
{
    $stmt = $db->prepare(gameSelect() . " WHERE g.id = ? LIMIT 1");
    $stmt->execute([$gameId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Load the game; creates the row from the matchmaking cache on first access. */
function getGame(string $matchId, PDO $db): ?array
{
    $stmt = $db->prepare(gameSelect() . " WHERE g.match_uuid = ? LIMIT 1");
    $stmt->execute([$matchId]);
    $game = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($game) return $game;

    $cacheFile = QUEUE_CACHE_DIR . 'match_' . $matchId . '.json';
    if (!file_exists($cacheFile)) return null;

    $match = json_decode((string)file_get_contents($cacheFile), true);
    if (!$match) return null;

    $db->prepare("
        INSERT IGNORE INTO games (
            match_uuid, mode, status, plant_player_id, zombie_player_id,
            max_waves, current_wave, current_turn, turn_number,
            base_hp, plant_sun, zombie_brain, wave_deployed, turn_started_at, started_at
        ) VALUES (?, ?, 'active', ?, ?, 5, 1, 'plants', 1, 30, ?, ?, 0, NOW(), NOW())
    ")->execute([
        $matchId,
        $match['mode'] ?? 'casual',
        $match['plant_player']['user_id'],
        $match['zombie_player']['user_id'],
        START_SUN,
        START_BRAIN,
    ]);

    $stmt->execute([$matchId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Row-lock the game inside the caller's transaction, then return fresh data. */
function lockGame(string $matchId, PDO $db): ?array
{
    if (!getGame($matchId, $db)) return null;
    $lock = $db->prepare("SELECT id FROM games WHERE match_uuid=? FOR UPDATE");
    $lock->execute([$matchId]);
    $id = $lock->fetchColumn();
    return $id ? fetchGameById((int)$id, $db) : null;
}

function waveQuota(int $wave): int
{
    return WAVE_BASE + $wave;
}

function getUnits(int $gameId, PDO $db): array
{
    $stmt = $db->prepare("SELECT unit_key, side, row_pos, col_pos, hp, max_hp, slowed FROM game_units WHERE game_id=?");
    $stmt->execute([$gameId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['row_pos'] = (int)$r['row_pos'];
        $r['col_pos'] = (int)$r['col_pos'];
        $r['hp']      = (int)$r['hp'];
        $r['max_hp']  = (int)$r['max_hp'];
        $r['slowed']  = (int)$r['slowed'];
    }
    return $rows;
}

function getUnitsRaw(int $gameId, PDO $db): array
{
    $stmt = $db->prepare("SELECT * FROM game_units WHERE game_id=?");
    $stmt->execute([$gameId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function countAliveZombies(int $gameId, PDO $db): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM game_units WHERE game_id=? AND side='zombies'");
    $stmt->execute([$gameId]);
    return (int)$stmt->fetchColumn();
}

function sunIncome(int $gameId, PDO $db): int
{
    $stmt = $db->prepare("SELECT unit_key FROM game_units WHERE game_id=? AND side='plants'");
    $stmt->execute([$gameId]);
    $sum = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $key) {
        $sum += (int)(UnitCatalog::get((string)$key)['sunGen'] ?? 0);
    }
    return $sum;
}

function getBaseHp(int $gameId, PDO $db): int
{
    $stmt = $db->prepare("SELECT base_hp FROM games WHERE id=?");
    $stmt->execute([$gameId]);
    return (int)$stmt->fetchColumn();
}

function damageBase(int $gameId, int $dmg, PDO $db): void
{
    $db->prepare("UPDATE games SET base_hp = GREATEST(0, CAST(base_hp AS SIGNED) - ?) WHERE id=?")
       ->execute([$dmg, $gameId]);
}

function determineSide(array $game, int $userId): ?string
{
    if ((int)$game['plant_player_id']  === $userId) return 'plants';
    if ((int)$game['zombie_player_id'] === $userId) return 'zombies';
    return null;
}

/**
 * Idempotent PvP settlement: marks game completed, calculates Elo changes,
 * awards coins, updates user wins/losses/streaks, and writes match_history rows.
 */
function endGame(int $gameId, string $matchId, string $winner, PDO $db, string $reason = 'combat'): void
{
    $upd = $db->prepare("
        UPDATE games
           SET status='completed', winner_side=?, ended_at=NOW(),
               duration_secs = GREATEST(1, TIMESTAMPDIFF(SECOND, started_at, NOW()))
         WHERE id=? AND status='active'
    ");
    $upd->execute([$winner, $gameId]);
    if ($upd->rowCount() === 0) return;

    $game = fetchGameById($gameId, $db);
    if (!$game) return;

    $plantId  = $game['plant_player_id']  ? (int)$game['plant_player_id']  : null;
    $zombieId = $game['zombie_player_id'] ? (int)$game['zombie_player_id'] : null;
    $mode     = (string)($game['mode'] ?? 'casual');

    $uStmt = $db->prepare("SELECT id, elo_rating, current_streak, best_streak FROM users WHERE id=? FOR UPDATE");

    $pRow = null;
    $zRow = null;
    if ($plantId) {
        $uStmt->execute([$plantId]);
        $pRow = $uStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($zombieId) {
        $uStmt->execute([$zombieId]);
        $zRow = $uStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $plantElo  = $pRow ? (int)$pRow['elo_rating'] : 1200;
    $zombieElo = $zRow ? (int)$zRow['elo_rating'] : 1200;

    // Standard Elo formula
    $k         = $mode === 'ranked' ? ELO_K_RANKED : ELO_K_CASUAL;
    $expectedP = 1.0 / (1.0 + pow(10.0, ($zombieElo - $plantElo) / 400.0));
    $scoreP    = $winner === 'plants' ? 1.0 : 0.0;
    $plantDelta = (int)round($k * ($scoreP - $expectedP));
    if ($winner === 'plants'  && $plantDelta < 1)  $plantDelta = 1;
    if ($winner === 'zombies' && $plantDelta > -1) $plantDelta = -1;
    $zombieDelta = -$plantDelta;

    $updUser = $db->prepare("
        UPDATE users SET
            elo_rating         = ?,
            wins               = wins + ?,
            losses             = losses + ?,
            total_matches      = total_matches + 1,
            current_streak     = ?,
            best_streak        = ?,
            coins              = coins + ?,
            total_coins_earned = total_coins_earned + ?,
            gems               = gems + ?,
            total_gems_earned  = total_gems_earned + ?,
            updated_at         = NOW()
        WHERE id = ?
    ");

    $insHist = $db->prepare("
        INSERT INTO match_history
            (game_id, user_id, opponent_id, side, result, elo_change, elo_after, duration_secs)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $participants = [
        ['plants',  $plantId,  $zombieId, $pRow, $plantDelta],
        ['zombies', $zombieId, $plantId,  $zRow, $zombieDelta],
    ];

    foreach ($participants as [$pSide, $uid, $oppId, $uRow, $delta]) {
        if (!$uid || !$uRow) continue;
        $isWin  = ($pSide === $winner);
        $result = $isWin ? 'win' : 'loss';
        $newElo = max(100, (int)$uRow['elo_rating'] + $delta);

        $cur  = (int)$uRow['current_streak'];
        $best = (int)$uRow['best_streak'];
        if ($isWin) {
            $cur  = $cur >= 0 ? $cur + 1 : 1;
            $best = max($best, $cur);
        } else {
            $cur  = $cur <= 0 ? $cur - 1 : -1;
        }

        $eq    = getUserEquippedCosmetics($uid, $db);
        $coins = rewardCoins($mode, $isWin, $reason, $pSide, $eq);
        $gems  = rewardGems($mode, $isWin, $reason);

        $updUser->execute([
            $newElo,
            $isWin ? 1 : 0,
            $isWin ? 0 : 1,
            $cur,
            $best,
            $coins,
            $coins,
            $gems,
            $gems,
            $uid,
        ]);

        $insHist->execute([
            $gameId,
            $uid,
            $oppId,
            $pSide,
            $result,
            $delta,
            $newElo,
            (int)$game['duration_secs'],
        ]);
    }

    markQueueMatchCompleted($matchId, $winner);
}

function rewardCoins(string $mode, bool $isWin, string $reason, string $side = 'plants', array $equipped = []): int
{
    if (!$isWin && $reason === 'timeouts') return 0;

    $base = $isWin
        ? ($mode === 'ranked' ? 50 : 35)
        : ($mode === 'ranked' ? 15 : 12);

    $mult = 1.0;
    if (($equipped['boost'] ?? null) === 'boost_xp_2x') {
        $mult += 0.5;
    } elseif (($equipped['boost'] ?? null) === 'boost_brain_2x' && $side === 'zombies') {
        $mult += 0.5;
    }
    if (!empty($equipped['battle_pass'])) {
        $mult += 0.25;
    }

    return (int)round($base * $mult);
}

function rewardGems(string $mode, bool $isWin, string $reason): int
{
    if (!$isWin && $reason === 'timeouts') return 0;
    if ($isWin) return $mode === 'ranked' ? 10 : 5;
    return 2;
}

function getUserEquippedCosmetics(?int $userId, PDO $db): array
{
    $eq = [
        'board_theme' => null,
        'frame_skin'  => null,
        'boost'       => null,
        'battle_pass' => null,
    ];
    if (!$userId) return $eq;

    $stmt = $db->prepare("
        SELECT i.item_key, i.item_type
        FROM user_inventory ui
        JOIN items i ON i.id = ui.item_id
        WHERE ui.user_id = ? AND ui.equipped = 1 AND ui.quantity > 0
    ");
    $stmt->execute([$userId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (string)$r['item_key'];
        if (str_starts_with($k, 'cosmetic_board_'))  $eq['board_theme'] = $k;
        elseif (str_starts_with($k, 'skin_'))        $eq['frame_skin']  = $k;
        elseif ($r['item_type'] === 'boost')         $eq['boost']       = $k;
        elseif ($r['item_type'] === 'battle_pass')   $eq['battle_pass'] = $k;
    }
    return $eq;
}

/** Stop matchmaking from re-serving a finished match. */
function markQueueMatchCompleted(string $matchId, string $winner): void
{
    $file = QUEUE_CACHE_DIR . 'match_' . $matchId . '.json';
    if (!file_exists($file)) return;
    $match = json_decode((string)file_get_contents($file), true);
    if (!is_array($match)) return;
    $match['status']   = 'completed';
    $match['winner']   = $winner;
    $match['ended_at'] = time();
    file_put_contents($file, json_encode($match, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function logAction(int $gameId, int $turn, string $type, string $side, array $payload, PDO $db): void
{
    $db->prepare("
        INSERT INTO game_actions (game_id, turn_number, action_type, actor_side, payload)
        VALUES (?, ?, ?, ?, ?)
    ")->execute([$gameId, $turn, $type, $side, json_encode($payload)]);
}

/** Latest combat/turn/surrender event so BOTH clients can replay projectiles, deploy shots, & alerts. */
function getLastTurnEvent(int $gameId, PDO $db): ?array
{
    $stmt = $db->prepare("
        SELECT id, turn_number, action_type, actor_side, payload
        FROM game_actions
        WHERE game_id = ?
          AND (action_type IN ('end_turn', 'surrender')
               OR (action_type = 'place_unit' AND payload LIKE '%combat_log%'))
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$gameId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;

    $decoded = $row['payload'] ? json_decode((string)$row['payload'], true) : [];
    return [
        'id'          => (int)$row['id'],
        'turn_number' => (int)$row['turn_number'],
        'action_type' => $row['action_type'],
        'actor_side'  => $row['actor_side'],
        'auto'        => !empty($decoded['auto']),
        'missed'      => isset($decoded['missed']) ? (int)$decoded['missed'] : 0,
        'reason'      => $decoded['reason'] ?? null,
        'combat_log'  => $decoded['combat_log'] ?? [],
    ];
}

function buildResultSummary(array $g, int $gameId, int $userId, string $side, ?array $lastEvent, PDO $db): ?array
{
    if (($g['status'] ?? '') !== 'completed') return null;

    $stmt = $db->prepare("
        SELECT result, elo_change, elo_after, duration_secs
        FROM match_history
        WHERE game_id = ? AND user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$gameId, $userId]);
    $mh = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $reason = 'waves_cleared';
    if ($lastEvent && $lastEvent['action_type'] === 'surrender') {
        $reason = ($lastEvent['reason'] ?? '') === 'timeouts' ? 'timeouts' : 'surrender';
    } elseif ((int)($g['base_hp'] ?? 30) <= 0) {
        $reason = 'base_destroyed';
    }

    $isWin = (($g['winner_side'] ?? '') === $side);
    $mode  = (string)($g['mode'] ?? 'casual');
    $eq    = getUserEquippedCosmetics($userId, $db);

    return [
        'result'        => $mh['result'] ?? ($isWin ? 'win' : 'loss'),
        'elo_change'    => $mh ? (int)$mh['elo_change'] : 0,
        'elo_after'     => $mh ? (int)$mh['elo_after']  : null,
        'coins_earned'  => rewardCoins($mode, $isWin, $reason, $side, $eq),
        'gems_earned'   => rewardGems($mode, $isWin, $reason),
        'duration_secs' => (int)($mh['duration_secs'] ?? $g['duration_secs'] ?? 0),
        'reason'        => $reason,
        'actor_side'    => $lastEvent['actor_side'] ?? null,
    ];
}

/**
 * Computes active turn-based recharge cooldowns for one player's seed packets.
 * Each of a side's own turns is 2 `turn_number` steps apart (`T1 -> T3 -> T5` for Plants).
 * `pvpCd = 1` means usable once per turn (ready on your very next turn);
 * `pvpCd = 2` means 1 full own-turn wait; `pvpCd = 3` means 2 own-turns wait, etc.
 */
function getUnitCooldowns(int $gameId, string $side, int $currentTurn, PDO $db): array
{
    $stmt = $db->prepare("
        SELECT turn_number, payload
        FROM game_actions
        WHERE game_id = ? AND actor_side = ? AND action_type = 'place_unit'
        ORDER BY id DESC
    ");
    $stmt->execute([$gameId, $side]);

    $lastPlaced = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $p   = $row['payload'] ? json_decode((string)$row['payload'], true) : null;
        $key = $p['unit_key'] ?? '';
        if ($key !== '' && !isset($lastPlaced[$key])) {
            $lastPlaced[$key] = (int)$row['turn_number'];
        }
    }

    $active = [];
    foreach ($lastPlaced as $key => $placedTurn) {
        $stats = UnitCatalog::get($key);
        $pvpCd = (int)($stats['pvpCd'] ?? 0);
        if ($pvpCd <= 0) continue;

        $readyTurn = $placedTurn + ($pvpCd * 2);
        if ($currentTurn < $readyTurn) {
            $turnsLeft = (int)ceil(($readyTurn - $currentTurn) / 2.0);
            $active[$key] = [
                'turns_left'  => $turnsLeft,
                'total_turns' => $pvpCd,
                'ready_turn'  => $readyTurn,
            ];
        }
    }
    return $active;
}

/** Snapshot for ONE player: only their own resource & seed cooldowns are included (fog of war). */
function buildStatePayload(int $gameId, string $matchId, string $side, int $userId, PDO $db): array
{
    $g         = fetchGameById($gameId, $db) ?? [];
    $limit     = TURN_TIME + ((int)($g['turn_number'] ?? 1) === 1 ? FIRST_TURN_BONUS : 0);
    $wave      = (int)($g['current_wave'] ?? 1);
    $lastEvent = getLastTurnEvent($gameId, $db);

    $plantId   = isset($g['plant_player_id'])  ? (int)$g['plant_player_id']  : null;
    $zombieId  = isset($g['zombie_player_id']) ? (int)$g['zombie_player_id'] : null;
    $plantEq   = getUserEquippedCosmetics($plantId, $db);
    $zombieEq  = getUserEquippedCosmetics($zombieId, $db);
    $myEq      = $side === 'plants' ? $plantEq : $zombieEq;

    return [
        'match_id'       => $matchId,
        'mode'           => $g['mode'] ?? 'casual',
        'side'           => $side,
        'current_turn'   => $g['current_turn'] ?? 'plants',
        'turn_number'    => (int)($g['turn_number'] ?? 1),
        'time_left'      => max(0, $limit - (int)($g['turn_elapsed'] ?? 0)),
        'turn_limit'     => $limit,
        'wave'           => $wave,
        'max_waves'      => (int)($g['max_waves'] ?? 5),
        'wave_quota'     => waveQuota($wave),
        'wave_deployed'  => (int)($g['wave_deployed'] ?? 0),
        'status'         => $g['status'] ?? 'active',
        'winner'         => $g['winner_side'] ?? null,
        'base_hp'        => (int)($g['base_hp'] ?? 30),
        'sun'            => $side === 'plants'  ? (int)($g['plant_sun'] ?? 0)    : null,
        'brain'          => $side === 'zombies' ? (int)($g['zombie_brain'] ?? 0) : null,
        'cooldowns'      => getUnitCooldowns($gameId, $side, (int)($g['turn_number'] ?? 1), $db),
        'my_cosmetics'   => $myEq,
        'plant_player'   => [
            'user_id'     => $plantId,
            'username'    => $g['plant_username'] ?? 'Plants',
            'elo'         => isset($g['plant_elo']) ? (int)$g['plant_elo'] : 1200,
            'timeouts'    => (int)($g['plant_timeouts'] ?? 0),
            'frame_skin'  => $plantEq['frame_skin'],
            'battle_pass' => $plantEq['battle_pass'],
        ],
        'zombie_player'  => [
            'user_id'     => $zombieId,
            'username'    => $g['zombie_username'] ?? 'Zombies',
            'elo'         => isset($g['zombie_elo']) ? (int)$g['zombie_elo'] : 1200,
            'timeouts'    => (int)($g['zombie_timeouts'] ?? 0),
            'frame_skin'  => $zombieEq['frame_skin'],
            'battle_pass' => $zombieEq['battle_pass'],
        ],
        'units'          => getUnits($gameId, $db),
        'last_event'     => $lastEvent,
        'chat'           => getMatchChat($matchId),
        'result_summary' => buildResultSummary($g, $gameId, $userId, $side, $lastEvent, $db),
        'tick'           => time(),
    ];
}

function getMatchChat(string $matchId): array
{
    $file = CHAT_CACHE_DIR . "match_{$matchId}.json";
    if (!file_exists($file)) return [];
    $raw = file_get_contents($file);
    if (!$raw) return [];
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || empty($decoded['messages']) || !is_array($decoded['messages'])) {
        return [];
    }
    return array_slice($decoded['messages'], -25);
}


// ═════════════════════════════════════════════════════════════
// SSE TICK FILE
// ═════════════════════════════════════════════════════════════

function tickFile(string $matchId): string
{
    return GAME_CACHE_DIR . "tick_{$matchId}.txt";
}

/** Writing a new value wakes every SSE loop watching this match. */
function pushTick(string $matchId): void
{
    file_put_contents(tickFile($matchId), (string)microtime(true), LOCK_EX);
}

function sendSSE(string $event, array $data): void
{
    echo "event: {$event}\n";
    echo "data: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
    if (ob_get_level() > 0) @ob_flush();
    flush();
}


// ═════════════════════════════════════════════════════════════
// UTILITIES
// ═════════════════════════════════════════════════════════════

function jsonBody(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) return $_POST;
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $_POST;
}

function extractRequestToken(array $body): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION']
           ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
           ?? '';
    if (str_starts_with($header, 'Bearer ')) {
        return trim(substr($header, 7));
    }
    if (!empty($body['token'])) return (string)$body['token'];
    if (!empty($_GET['token'])) return (string)$_GET['token'];
    return null;
}

/** UUID-ish ids only. */
function cleanId(mixed $val): string
{
    return preg_replace('/[^a-fA-F0-9\-]/', '', (string)$val) ?? '';
}

/** Unit keys are lowercase letters/underscores only. */
function cleanKey(mixed $val): string
{
    return preg_replace('/[^a-z_]/', '', strtolower((string)$val)) ?? '';
}

/** Roll back any open transaction, then answer. */
function fail(PDO $db, int $code, string $message): never
{
    if ($db->inTransaction()) $db->rollBack();
    respond($code, ['error' => $message]);
}

function respond(int $code, array $payload): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}
