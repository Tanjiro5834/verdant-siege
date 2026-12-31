<?php
/**
 * Verdant Siege — User Settings API
 * ─────────────────────────────────────────────────────────────
 * Persists audio & UI preferences to the `user_settings` table.
 *
 * Actions:
 *   GET  get   → fetch current user's settings (creating default row if missing)
 *   POST save  → update sound_enabled, music_enabled, effects_enabled, language
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../utils/Database.php';
require_once __DIR__ . '/../service/AuthService.php';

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
$userId = authenticateSettingsUser($body, $authService);
$action = $_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? 'get';

try {
    match ($action) {
        'get'   => actionGet($userId, $db),
        'save'  => actionSave($body, $userId, $db),
        default => respond(400, ['error' => "Unknown action: {$action}"])
    };
} catch (Throwable $e) {
    respond(500, ['error' => 'Server error', 'detail' => $e->getMessage()]);
}


function authenticateSettingsUser(array $body, AuthService $auth): int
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

    return (int)($claims['user_id'] ?? 0);
}


function fetchOrCreateSettings(int $userId, PDO $db): array
{
    $db->prepare("INSERT IGNORE INTO user_settings (user_id) VALUES (?)")->execute([$userId]);
    $stmt = $db->prepare("
        SELECT sound_enabled, music_enabled, effects_enabled, language
        FROM user_settings
        WHERE user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [
        'sound_enabled'   => 1,
        'music_enabled'   => 1,
        'effects_enabled' => 1,
        'language'        => 'en',
    ];

    return [
        'sound_enabled'   => (bool)$row['sound_enabled'],
        'music_enabled'   => (bool)$row['music_enabled'],
        'effects_enabled' => (bool)$row['effects_enabled'],
        'language'        => (string)($row['language'] ?: 'en'),
    ];
}


function actionGet(int $userId, PDO $db): void
{
    respond(200, [
        'success'  => true,
        'settings' => fetchOrCreateSettings($userId, $db),
    ]);
}


function actionSave(array $body, int $userId, PDO $db): void
{
    $current = fetchOrCreateSettings($userId, $db);

    $sound   = array_key_exists('sound_enabled', $body)   ? (bool)$body['sound_enabled']   : $current['sound_enabled'];
    $music   = array_key_exists('music_enabled', $body)   ? (bool)$body['music_enabled']   : $current['music_enabled'];
    $effects = array_key_exists('effects_enabled', $body) ? (bool)$body['effects_enabled'] : $current['effects_enabled'];
    $lang    = isset($body['language']) && preg_match('/^[a-z]{2,10}$/i', (string)$body['language'])
        ? strtolower((string)$body['language'])
        : $current['language'];

    $db->prepare("
        UPDATE user_settings
           SET sound_enabled = ?, music_enabled = ?, effects_enabled = ?, language = ?
         WHERE user_id = ?
    ")->execute([
        $sound   ? 1 : 0,
        $music   ? 1 : 0,
        $effects ? 1 : 0,
        $lang,
        $userId,
    ]);

    respond(200, [
        'success'  => true,
        'settings' => fetchOrCreateSettings($userId, $db),
        'message'  => '⚙️ Settings saved!',
    ]);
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
