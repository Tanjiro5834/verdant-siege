<?php
/**
 * Verdant Siege — Game API (turn-based PvP, server-authoritative)
 * ─────────────────────────────────────────────────────────────
 * Actions:
 *   POST init        → join the match, get full state + unit catalog
 *   POST place_unit  → validate (side, zone, cost, allowance) and place a unit
 *   POST end_turn    → run combat/movement for the side, hand the turn over
 *   POST surrender   → forfeit
 *   GET  state       → snapshot (also usable as a polling fallback)
 *   GET  stream      → SSE stream, pushes a snapshot whenever the match changes
 *
 * Rules:
 *   - Plants place in columns 0–3, zombies in 5–8.
 *   - Plants pay sun (income: sunflowers, at the end of the plant turn).
 *   - Zombies pay brain (+2 every zombie turn). ONLY the zombie player spawns
 *     zombies; each wave has a deploy allowance (WAVE_BASE + wave).
 *   - A wave is cleared once its allowance is deployed and no zombie is alive.
 *   - Turn timer is enforced here; 3 consecutive missed turns = forfeit.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../utils/Database.php';
require_once __DIR__ . '/../utils/UnitCatalog.php';
require_once __DIR__ . '/../service/AuthService.php';

// ── CONFIG ────────────────────────────────────────────────────
const GAME_CACHE_DIR   = __DIR__ . '/../cache/game/';
const QUEUE_CACHE_DIR  = __DIR__ . '/../cache/queue/';
const SSE_TIMEOUT      = 55;   // seconds before the stream asks the client to reconnect
const SSE_POLL_MS      = 500;  // tick-file check interval
const TURN_TIME        = 30;   // seconds per turn
const TURN_GRACE       = 3;    // network slack before a timeout is applied
const FIRST_TURN_BONUS = 30;   // extra seconds on turn 1 (both boards must load)
const MAX_TIMEOUTS     = 3;    // consecutive missed turns before forfeit
const ROWS             = 5;
const COLS             = 9;
const PLANT_MAX_COL    = 3;
const ZOMBIE_MIN_COL   = 5;
const START_SUN        = 150;
const START_BRAIN      = 5;
const BRAIN_REGEN      = 2;
const MAX_SUN          = 999;
const MAX_BRAIN        = 99;
const WAVE_BASE        = 2;    // wave N allows WAVE_BASE + N zombie deployments

// ── BOOTSTRAP ─────────────────────────────────────────────────
if (!is_dir(GAME_CACHE_DIR)) mkdir(GAME_CACHE_DIR, 0755, true);

$db          = Database::getInstance()->getConnection();
$authService = new AuthService($db);

$token = AuthService::extractToken();
if (!$token) respond(401, ['error' => 'No token provided']);

try {
    $player = $authService->verifyToken($token);
} catch (Throwable $e) {
    respond(401, ['error' => 'Invalid or expired token']);
}

$body   = jsonBody();
$action = $_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? '';

try {
    match ($action) {
        'init'       => actionInit($body, $player, $db),
        'place_unit' => actionPlaceUnit($body, $player, $db),
        'end_turn'   => actionEndTurn($body, $player, $db),
        'surrender'  => actionSurrender($body, $player, $db),
        'state'      => actionState($player, $db),
        'stream'     => actionStream($player, $db),
        default      => respond(400, ['error' => "Unknown action: {$action}"])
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

    $side = determineSide($game, (int)$player['user_id']);
    if (!$side) respond(403, ['error' => 'You are not a player in this match']);

    maybeTimeout($matchId, $db);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $db);
    respond(200, array_merge($payload, [
        'success'       => true,
        'game_id'       => (int)$game['id'],
        'side'          => $side,
        'mode'          => $game['mode'],
        'plant_player'  => ['user_id' => $game['plant_player_id'],  'username' => $game['plant_username']],
        'zombie_player' => ['user_id' => $game['zombie_player_id'], 'username' => $game['zombie_username']],
        'catalog'       => UnitCatalog::all(),   // client syncs costs/stats from here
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

    $db->beginTransaction();
    $game = lockGame($matchId, $db);
    if (!$game) fail($db, 404, 'Match not found');
    if ($game['status'] !== 'active') fail($db, 400, 'Game is not active');

    $side = determineSide($game, (int)$player['user_id']);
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

    // Economy
    $cost = (int)$stats['cost'];
    if ($side === 'plants') {
        if ((int)$game['plant_sun'] < $cost) fail($db, 400, 'Not enough sun');
    } else {
        if ((int)$game['zombie_brain'] < $cost) fail($db, 400, 'Not enough brain');
        $quota = waveQuota((int)$game['current_wave']);
        if ((int)$game['wave_deployed'] >= $quota) fail($db, 400, "Wave {$game['current_wave']} allowance used ({$quota}/{$quota})");
    }

    // Cell occupied? (dead units are deleted, so any row means occupied)
    $occ = $db->prepare("SELECT id FROM game_units WHERE game_id=? AND row_pos=? AND col_pos=?");
    $occ->execute([(int)$game['id'], $row, $col]);
    if ($occ->fetch()) fail($db, 400, 'Cell already occupied');

    $db->prepare("
        INSERT INTO game_units (game_id, unit_key, side, row_pos, col_pos, hp, max_hp, placed_at_turn)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([(int)$game['id'], $unitKey, $side, $row, $col, $stats['hp'], $stats['hp'], (int)$game['turn_number']]);

    if ($side === 'plants') {
        $db->prepare("UPDATE games SET plant_sun = plant_sun - ? WHERE id=?")->execute([$cost, $game['id']]);
    } else {
        $db->prepare("UPDATE games SET zombie_brain = zombie_brain - ?, wave_deployed = wave_deployed + 1 WHERE id=?")
           ->execute([$cost, $game['id']]);
    }

    logAction((int)$game['id'], (int)$game['turn_number'], 'place_unit', $side,
        ['unit_key' => $unitKey, 'row' => $row, 'col' => $col, 'cost' => $cost], $db);

    $db->commit();
    pushTick($matchId);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $db);
    respond(200, array_merge($payload, ['success' => true]));
}

/** POST end_turn — Body: { match_id } */
function actionEndTurn(array $body, array $player, PDO $db): void
{
    $matchId = cleanId($body['match_id'] ?? '');
    if (!$matchId) respond(400, ['error' => 'Missing match_id']);

    $db->beginTransaction();
    $game = lockGame($matchId, $db);
    if (!$game) fail($db, 404, 'Match not found');
    if ($game['status'] !== 'active') fail($db, 400, 'Game not active');

    $side = determineSide($game, (int)$player['user_id']);
    if (!$side) fail($db, 403, 'Not your game');

    if (timeoutDue($game)) {
        applyTimeout($game, $db);
        $db->commit();
        pushTick($matchId);
        respond(400, ['error' => 'Your turn timed out']);
    }
    if ($game['current_turn'] !== $side) fail($db, 400, 'Not your turn');

    // Acting manually clears the missed-turn counter
    $col = $side === 'plants' ? 'plant_timeouts' : 'zombie_timeouts';
    $db->prepare("UPDATE games SET {$col}=0 WHERE id=?")->execute([$game['id']]);

    $result = advanceTurn($game, $side, $db);
    logAction((int)$game['id'], (int)$game['turn_number'], 'end_turn', $side, ['combat_log' => $result['combat_log']], $db);

    $db->commit();
    pushTick($matchId);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $db);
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

    $db->beginTransaction();
    $game = lockGame($matchId, $db);
    if (!$game) fail($db, 404, 'Match not found');
    if ($game['status'] !== 'active') fail($db, 400, 'Game not active');

    $side = determineSide($game, (int)$player['user_id']);
    if (!$side) fail($db, 403, 'Not your game');

    $winner = $side === 'plants' ? 'zombies' : 'plants';
    logAction((int)$game['id'], (int)$game['turn_number'], 'surrender', $side, [], $db);
    endGame((int)$game['id'], $matchId, $winner, $db);

    $db->commit();
    pushTick($matchId);
    respond(200, ['success' => true, 'winner' => $winner]);
}

/** GET state — snapshot. Doubles as the polling fallback when SSE is unavailable. */
function actionState(array $player, PDO $db): void
{
    $matchId = cleanId($_GET['match_id'] ?? '');
    if (!$matchId) respond(400, ['error' => 'Missing match_id']);

    $game = getGame($matchId, $db);
    if (!$game) respond(404, ['error' => 'Match not found']);

    $side = determineSide($game, (int)$player['user_id']);
    if (!$side) respond(403, ['error' => 'Not your game']);

    maybeTimeout($matchId, $db);

    $payload = buildStatePayload((int)$game['id'], $matchId, $side, $db);
    respond(200, array_merge($payload, ['success' => true, 'side' => $side]));
}

/** GET stream — Server-Sent Events. */
function actionStream(array $player, PDO $db): void
{
    $matchId = cleanId($_GET['match_id'] ?? '');

    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) @ob_end_clean();

    $game = $matchId ? getGame($matchId, $db) : null;
    $side = $game ? determineSide($game, (int)$player['user_id']) : null;
    if (!$game || !$side) {
        sendSSE('error', ['error' => 'Match not found or not yours']);
        exit();
    }

    set_time_limit(SSE_TIMEOUT + 5);
    $gameId    = (int)$game['id'];
    $tickFile  = tickFile($matchId);
    $lastTick  = '';
    $started   = time();
    $lastCheck = 0;
    $lastPing  = $started;

    $state = buildStatePayload($gameId, $matchId, $side, $db);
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
                $state = buildStatePayload($gameId, $matchId, $side, $db);
                sendSSE('state', $state);
                if ($state['status'] === 'completed') break;
            }
        }

        // Every 2s make sure a stalled turn gets timed out (any connected player triggers it)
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
    $gameId = (int)$game['id'];
    $matchId = (string)$game['match_uuid'];

    if ($side === 'plants') {
        $log    = runPlantAttacks($gameId, $db);
        $income = sunIncome($gameId, $db);

        $db->prepare("
            UPDATE games
               SET current_turn='zombies', turn_number=turn_number+1,
                   plant_sun = LEAST(?, plant_sun + ?), turn_started_at=NOW()
             WHERE id=?
        ")->execute([MAX_SUN, $income, $gameId]);

        if ($income > 0) $log[] = ['type' => 'sun_income', 'amount' => $income];
        return ['game_over' => false, 'winner' => null, 'combat_log' => $log];
    }

    // Zombie turn: attack + march
    $log = runZombiePhase($gameId, $db);

    if (getBaseHp($gameId, $db) <= 0) {
        endGame($gameId, $matchId, 'zombies', $db);
        return ['game_over' => true, 'winner' => 'zombies', 'combat_log' => $log];
    }

    // Wave cleared = allowance fully deployed AND nothing left alive
    $fresh = fetchGameById($gameId, $db);
    $wave  = (int)$fresh['current_wave'];
    if ((int)$fresh['wave_deployed'] >= waveQuota($wave) && countAliveZombies($gameId, $db) === 0) {
        if ($wave >= (int)$fresh['max_waves']) {
            endGame($gameId, $matchId, 'plants', $db);
            return ['game_over' => true, 'winner' => 'plants', 'combat_log' => $log];
        }
        $db->prepare("UPDATE games SET current_wave=current_wave+1, wave_deployed=0 WHERE id=?")->execute([$gameId]);
        $log[] = ['type' => 'wave_cleared', 'wave' => $wave];
    }

    $db->prepare("
        UPDATE games
           SET current_turn='plants', turn_number=turn_number+1,
               zombie_brain = LEAST(?, zombie_brain + ?), turn_started_at=NOW()
         WHERE id=?
    ")->execute([MAX_BRAIN, BRAIN_REGEN, $gameId]);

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

    $db->prepare("UPDATE games SET {$col}=? WHERE id=?")->execute([$missed, $gameId]);
    logAction($gameId, (int)$game['turn_number'], 'end_turn', $side, ['auto' => true, 'missed' => $missed], $db);

    if ($missed >= MAX_TIMEOUTS) {
        logAction($gameId, (int)$game['turn_number'], 'surrender', $side, ['reason' => 'timeouts'], $db);
        endGame($gameId, $matchId, $side === 'plants' ? 'zombies' : 'plants', $db);
        return;
    }
    advanceTurn($game, $side, $db);
}

/** Called by stream/state/init: time out a stalled turn if one is due. */
function maybeTimeout(string $matchId, PDO $db): void
{
    $game = getGame($matchId, $db);
    if (!$game || !timeoutDue($game)) return;

    $db->beginTransaction();
    $locked = lockGame($matchId, $db);          // re-check under lock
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

function runPlantAttacks(int $gameId, PDO $db): array
{
    $log  = [];
    $grid = buildGrid(getUnitsRaw($gameId, $db));

    for ($r = 0; $r < ROWS; $r++) {
        if (empty($grid[$r])) continue;
        $cols = array_keys($grid[$r]);
        sort($cols);

        foreach ($cols as $c) {
            $unit = $grid[$r][$c] ?? null;
            if (!$unit || $unit['side'] !== 'plants') continue;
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
                $log[] = attackEntry('attack', $r, $c, $unit['unit_key'], $t, (int)$stats['atk'], $left, $killed);
                break;   // one target per plant per turn
            }
        }
    }
    return $log;
}

function attackEntry(string $type, int $r, int $c, string $fromKey, array $target, int $dmg, int $left, bool $killed): array
{
    $e = [
        'type'    => $type,
        'from'    => ['row' => $r, 'col' => $c, 'unit' => $fromKey],
        'to'      => ['row' => $target['row_pos'], 'col' => $target['col_pos'], 'unit' => $target['unit_key']],
        'damage'  => $dmg,
        'hp_left' => $left,
    ];
    if ($killed) $e['killed'] = true;
    return $e;
}

function runZombiePhase(int $gameId, PDO $db): array
{
    $log  = [];
    $grid = buildGrid(getUnitsRaw($gameId, $db));

    for ($r = 0; $r < ROWS; $r++) {
        if (empty($grid[$r])) continue;
        $cols = array_keys($grid[$r]);
        sort($cols);                       // leftmost first so the front zombie frees space for those behind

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

                if ($next < 0) {                          // standing at the plant base edge
                    if ($moves <= 0) break;
                    damageBase($gameId, (int)$stats['atk'], $db);
                    $db->prepare("DELETE FROM game_units WHERE id=?")->execute([$z['id']]);
                    unset($grid[$r][$cur]);
                    $log[] = ['type' => 'base_damage', 'damage' => (int)$stats['atk'], 'row' => $r];
                    break;
                }

                $occupant = $grid[$r][$next] ?? null;

                if ($occupant) {
                    if ($occupant['side'] === 'plants') { // attack the plant, stop
                        [, $killed] = hurtUnit($grid, $occupant, (int)$stats['atk'], $db);
                        $log[] = [
                            'type'   => 'zombie_attack',
                            'from'   => ['row' => $r, 'col' => $cur],
                            'to'     => ['row' => $r, 'col' => $next],
                            'damage' => (int)$stats['atk'],
                            'killed' => $killed,
                        ];
                    }
                    break;                                // plant or zombie ahead: can't advance
                }

                if ($moves <= 0) break;

                $db->prepare("UPDATE game_units SET col_pos=? WHERE id=?")->execute([$next, $z['id']]);
                $z['col_pos'] = $next;
                $grid[$r][$next] = $z;
                unset($grid[$r][$cur]);
                $log[] = ['type' => 'zombie_move', 'row' => $r, 'from_col' => $cur, 'to_col' => $next];
                $cur = $next;
                $moves--;
                if ($moves <= 0) break;                   // moved this turn; attack next turn
            }
        }
    }

    $db->prepare("UPDATE game_units SET slowed=0 WHERE game_id=?")->execute([$gameId]);
    return $log;
}


// ═════════════════════════════════════════════════════════════
// GAME HELPERS
// ═════════════════════════════════════════════════════════════

function gameSelect(): string
{
    return "
    SELECT g.*,
           p.username AS plant_username,
           z.username AS zombie_username,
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
    if (!getGame($matchId, $db)) return null;   // make sure the row exists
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
    $stmt = $db->prepare("SELECT unit_key, side, row_pos, col_pos, hp, max_hp FROM game_units WHERE game_id=?");
    $stmt->execute([$gameId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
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

/** Idempotent: only the first call on an active game writes results. */
function endGame(int $gameId, string $matchId, string $winner, PDO $db): void
{
    $upd = $db->prepare("
        UPDATE games
           SET status='completed', winner_side=?, ended_at=NOW(),
               duration_secs = TIMESTAMPDIFF(SECOND, started_at, NOW())
         WHERE id=? AND status='active'
    ");
    $upd->execute([$winner, $gameId]);
    if ($upd->rowCount() === 0) return;

    $game = fetchGameById($gameId, $db);
    if (!$game) return;

    $plantId  = $game['plant_player_id'];
    $zombieId = $game['zombie_player_id'];
    $rows = [
        ['plants',  $plantId,  $zombieId],
        ['zombies', $zombieId, $plantId],
    ];
    $ins = $db->prepare("
        INSERT INTO match_history
            (game_id, user_id, opponent_id, side, result, elo_change, elo_after, duration_secs)
        VALUES (?, ?, ?, ?, ?, 0, (SELECT elo_rating FROM users WHERE id=?), ?)
    ");
    foreach ($rows as [$side, $uid, $opp]) {
        if (!$uid) continue;
        $ins->execute([$gameId, $uid, $opp, $side, $side === $winner ? 'win' : 'loss', $uid, $game['duration_secs']]);
    }

    markQueueMatchCompleted($matchId, $winner);
}

/** Stop matchmaking from re-serving a finished match (see MatchMaking::findExistingMatch). */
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

/** Snapshot for ONE player: only their own resource is included. */
function buildStatePayload(int $gameId, string $matchId, string $side, PDO $db): array
{
    $g     = fetchGameById($gameId, $db) ?? [];
    $limit = TURN_TIME + ((int)($g['turn_number'] ?? 1) === 1 ? FIRST_TURN_BONUS : 0);
    $wave  = (int)($g['current_wave'] ?? 1);

    return [
        'match_id'      => $matchId,
        'side'          => $side,
        'current_turn'  => $g['current_turn'] ?? 'plants',
        'turn_number'   => (int)($g['turn_number'] ?? 1),
        'time_left'     => max(0, $limit - (int)($g['turn_elapsed'] ?? 0)),
        'wave'          => $wave,
        'max_waves'     => (int)($g['max_waves'] ?? 5),
        'wave_quota'    => waveQuota($wave),
        'wave_deployed' => (int)($g['wave_deployed'] ?? 0),
        'status'        => $g['status'] ?? 'active',
        'winner'        => $g['winner_side'] ?? null,
        'base_hp'       => (int)($g['base_hp'] ?? 30),
        'sun'           => $side === 'plants'  ? (int)($g['plant_sun'] ?? 0)    : null,
        'brain'         => $side === 'zombies' ? (int)($g['zombie_brain'] ?? 0) : null,
        'units'         => getUnits($gameId, $db),
        'tick'          => time(),
    ];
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
