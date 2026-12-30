<?php
/**
 * Verdant Siege — Garden Shop & Locker API
 * ─────────────────────────────────────────────────────────────
 * All endpoints require JWT auth (Authorization: Bearer <token>).
 *
 * Actions:
 *   GET  catalog  → ensure starter cosmetics exist, return wallet + shop catalog + equipped map
 *   POST buy      → atomic DB transaction: verify price & balance, deduct coins/gems, insert/increment user_inventory
 *   POST equip    → equip or unequip an owned item (enforcing one active item per cosmetic slot)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../utils/Database.php';
require_once __DIR__ . '/../service/AuthService.php';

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

$db          = Database::getInstance()->getConnection();
$authService = new AuthService($db);

$body   = jsonBody();
$player = authenticateShopUser($body, $authService, $db);
$action = $_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? 'catalog';

try {
    ensureStarterCosmetics($db);

    match ($action) {
        'catalog' => actionCatalog($player['user_id'], $db),
        'buy'     => actionBuy($body, $player['user_id'], $db),
        'equip'   => actionEquip($body, $player['user_id'], $db),
        default   => respond(400, ['error' => "Unknown action: {$action}"])
    };
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    respond(500, ['error' => 'Server error', 'detail' => $e->getMessage()]);
}


// ═══════════════════════════════════════════════════════════
// AUTH & SEED
// ═══════════════════════════════════════════════════════════

function authenticateShopUser(array $body, AuthService $auth, PDO $db): array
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
    $stmt = $db->prepare("SELECT id, is_active, is_banned FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$uid]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$u || !(int)$u['is_active'] || (int)$u['is_banned']) {
        respond(403, ['error' => 'Account unavailable']);
    }

    return ['user_id' => (int)$u['id']];
}

/**
 * Ensures affordable coin-priced cosmetics exist alongside the original seed items
 * so new players (500 starting coins) can buy and equip board themes & frames right away.
 */
function ensureStarterCosmetics(PDO $db): void
{
    $stmt = $db->prepare("
        INSERT IGNORE INTO items (item_key, item_type, name, emoji, coin_price, gem_price, description)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");

    $starters = [
        ['cosmetic_board_sunset',    'cosmetic', 'Golden Dusk Board',    '🌅', 250, 0, 'Warm golden-hour garden battlefield theme'],
        ['cosmetic_board_graveyard', 'cosmetic', 'Moonlit Lawn Board',   '🪦', 400, 0, 'Eerie twilight violet graveyard lawn theme'],
        ['skin_plant_sprout',        'skin',     'Emerald Sprout Frame', '🌿', 200, 0, 'Glowing emerald frame for your avatar & cards'],
    ];

    foreach ($starters as $row) {
        $stmt->execute($row);
    }
}

/**
 * Maps an item to its exclusive equip slot so only one Board Theme or one Frame Skin
 * is active at a time, while Boosts and Battle Pass can stay active independently.
 */
function itemSlot(string $itemKey, string $itemType): string
{
    if (str_starts_with($itemKey, 'cosmetic_board_')) return 'board_theme';
    if (str_starts_with($itemKey, 'skin_'))           return 'frame_skin';
    if ($itemType === 'boost')                        return 'boost';
    if ($itemType === 'battle_pass')                  return 'battle_pass';
    if ($itemType === 'consumable')                   return 'consumable';
    return 'other';
}


// ═══════════════════════════════════════════════════════════
// ACTIONS
// ═══════════════════════════════════════════════════════════

function actionCatalog(int $userId, PDO $db): void
{
    respond(200, buildShopPayload($userId, $db));
}


function actionBuy(array $body, int $userId, PDO $db): void
{
    $itemKey = trim((string)($body['item_key'] ?? ''));
    $itemId  = isset($body['item_id']) ? (int)$body['item_id'] : 0;

    if ($itemKey === '' && $itemId <= 0) {
        respond(400, ['error' => 'Missing item_key or item_id']);
    }

    $db->beginTransaction();

    // Lock user wallet row
    $uStmt = $db->prepare("SELECT id, coins, gems FROM users WHERE id = ? FOR UPDATE");
    $uStmt->execute([$userId]);
    $wallet = $uStmt->fetch(PDO::FETCH_ASSOC);
    if (!$wallet) {
        $db->rollBack();
        respond(404, ['error' => 'User not found']);
    }

    // Fetch catalog item
    if ($itemId > 0) {
        $iStmt = $db->prepare("SELECT * FROM items WHERE id = ? AND is_available = 1 LIMIT 1");
        $iStmt->execute([$itemId]);
    } else {
        $iStmt = $db->prepare("SELECT * FROM items WHERE item_key = ? AND is_available = 1 LIMIT 1");
        $iStmt->execute([$itemKey]);
    }
    $item = $iStmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) {
        $db->rollBack();
        respond(404, ['error' => 'Item not found or unavailable']);
    }

    $iid       = (int)$item['id'];
    $coinPrice = (int)$item['coin_price'];
    $gemPrice  = (int)$item['gem_price'];
    $stackable = ($item['item_type'] === 'consumable');

    // Check existing ownership
    $invStmt = $db->prepare("SELECT id, quantity, equipped FROM user_inventory WHERE user_id = ? AND item_id = ? FOR UPDATE");
    $invStmt->execute([$userId, $iid]);
    $owned = $invStmt->fetch(PDO::FETCH_ASSOC);

    if ($owned && !$stackable) {
        $db->rollBack();
        respond(400, ['error' => "You already own {$item['name']}!"]);
    }

    // Check sufficient balance
    $myCoins = (int)$wallet['coins'];
    $myGems  = (int)$wallet['gems'];
    if ($coinPrice > 0 && $myCoins < $coinPrice) {
        $db->rollBack();
        respond(400, ['error' => "Not enough coins (need {$coinPrice} 🪙, have {$myCoins} 🪙)"]);
    }
    if ($gemPrice > 0 && $myGems < $gemPrice) {
        $db->rollBack();
        respond(400, ['error' => "Not enough gems (need {$gemPrice} 💎, have {$myGems} 💎)"]);
    }

    // Deduct balance
    $db->prepare("UPDATE users SET coins = coins - ?, gems = gems - ?, updated_at = NOW() WHERE id = ?")
       ->execute([$coinPrice, $gemPrice, $userId]);

    // Grant item (and auto-equip non-consumable cosmetics/skins/passes on purchase!)
    $slot      = itemSlot((string)$item['item_key'], (string)$item['item_type']);
    $autoEquip = !$stackable;

    if ($autoEquip) {
        unequipSlot($userId, $slot, $db);
    }

    if ($owned) {
        $db->prepare("UPDATE user_inventory SET quantity = quantity + 1 WHERE id = ?")
           ->execute([$owned['id']]);
    } else {
        $db->prepare("
            INSERT INTO user_inventory (user_id, item_id, quantity, equipped)
            VALUES (?, ?, 1, ?)
        ")->execute([$userId, $iid, $autoEquip ? 1 : 0]);
    }

    $db->commit();

    $payload = buildShopPayload($userId, $db);
    $payload['message'] = $autoEquip
        ? "{$item['emoji']} Purchased & equipped {$item['name']}!"
        : "{$item['emoji']} Purchased {$item['name']}!";

    respond(200, $payload);
}


function actionEquip(array $body, int $userId, PDO $db): void
{
    $itemKey = trim((string)($body['item_key'] ?? ''));
    $equip   = isset($body['equip']) ? (bool)$body['equip'] : true;

    if ($itemKey === '') {
        respond(400, ['error' => 'Missing item_key']);
    }

    $db->beginTransaction();

    $stmt = $db->prepare("
        SELECT ui.id AS inv_id, ui.quantity, ui.equipped, i.id AS item_id, i.item_key, i.item_type, i.name, i.emoji
        FROM user_inventory ui
        JOIN items i ON i.id = ui.item_id
        WHERE ui.user_id = ? AND i.item_key = ?
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([$userId, $itemKey]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || (int)$row['quantity'] <= 0) {
        $db->rollBack();
        respond(404, ['error' => 'You do not own this item']);
    }

    $slot = itemSlot((string)$row['item_key'], (string)$row['item_type']);

    if ($equip) {
        unequipSlot($userId, $slot, $db);
        $db->prepare("UPDATE user_inventory SET equipped = 1 WHERE id = ?")->execute([$row['inv_id']]);
        $msg = "{$row['emoji']} Equipped {$row['name']}!";
    } else {
        $db->prepare("UPDATE user_inventory SET equipped = 0 WHERE id = ?")->execute([$row['inv_id']]);
        $msg = "Unequipped {$row['name']}";
    }

    $db->commit();

    $payload = buildShopPayload($userId, $db);
    $payload['message'] = $msg;
    respond(200, $payload);
}


// ═══════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════

function unequipSlot(int $userId, string $slot, PDO $db): void
{
    $stmt = $db->prepare("
        SELECT ui.id, i.item_key, i.item_type
        FROM user_inventory ui
        JOIN items i ON i.id = ui.item_id
        WHERE ui.user_id = ? AND ui.equipped = 1
    ");
    $stmt->execute([$userId]);

    $idsToClear = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (itemSlot((string)$r['item_key'], (string)$r['item_type']) === $slot) {
            $idsToClear[] = (int)$r['id'];
        }
    }

    if (!empty($idsToClear)) {
        $ph = implode(',', array_fill(0, count($idsToClear), '?'));
        $db->prepare("UPDATE user_inventory SET equipped = 0 WHERE id IN ({$ph})")->execute($idsToClear);
    }
}

function buildShopPayload(int $userId, PDO $db): array
{
    $wStmt = $db->prepare("SELECT coins, gems FROM users WHERE id = ? LIMIT 1");
    $wStmt->execute([$userId]);
    $wallet = $wStmt->fetch(PDO::FETCH_ASSOC) ?: ['coins' => 0, 'gems' => 0];

    $stmt = $db->prepare("
        SELECT
            i.id,
            i.item_key,
            i.item_type,
            i.name,
            i.description,
            i.emoji,
            i.coin_price,
            i.gem_price,
            i.is_limited,
            COALESCE(ui.quantity, 0) AS quantity,
            COALESCE(ui.equipped, 0) AS equipped
        FROM items i
        LEFT JOIN user_inventory ui ON ui.item_id = i.id AND ui.user_id = ?
        WHERE i.is_available = 1
        ORDER BY
            (i.gem_price > 0) ASC,
            i.coin_price ASC,
            i.gem_price ASC,
            i.id ASC
    ");
    $stmt->execute([$userId]);

    $items    = [];
    $equipped = [
        'board_theme' => null,
        'frame_skin'  => null,
        'boost'       => null,
        'battle_pass' => null,
        'consumable'  => null,
    ];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $slot       = itemSlot((string)$r['item_key'], (string)$r['item_type']);
        $qty        = (int)$r['quantity'];
        $isEquipped = (bool)$r['equipped'] && $qty > 0;

        if ($isEquipped && array_key_exists($slot, $equipped)) {
            $equipped[$slot] = $r['item_key'];
        }

        $items[] = [
            'id'          => (int)$r['id'],
            'item_key'    => $r['item_key'],
            'item_type'   => $r['item_type'],
            'slot'        => $slot,
            'name'        => $r['name'],
            'description' => $r['description'],
            'emoji'       => $r['emoji'] ?: '🎁',
            'coin_price'  => (int)$r['coin_price'],
            'gem_price'   => (int)$r['gem_price'],
            'is_limited'  => (bool)$r['is_limited'],
            'stackable'   => $r['item_type'] === 'consumable',
            'owned'       => $qty > 0,
            'quantity'    => $qty,
            'equipped'    => $isEquipped,
        ];
    }

    return [
        'success'  => true,
        'wallet'   => [
            'coins' => (int)$wallet['coins'],
            'gems'  => (int)$wallet['gems'],
        ],
        'equipped' => $equipped,
        'items'    => $items,
    ];
}

function jsonBody(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) return $_POST;
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $_POST;
}

function respond(int $code, array $payload): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}
