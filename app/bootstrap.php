<?php
declare(strict_types=1);
// Inisialisasi sistem: konfigurasi, header keamanan, sesi, dan fungsi bantu global.
// Logika inti ada di app/libraries/ (Database, Security, Logger); fungsi db(), csrf(), enc(), dec(), ... di bawah
// hanyalah jalan pintas supaya semua endpoint & modul lama tetap berjalan.
define('APP_DIR', __DIR__);
define('ROOT_DIR', dirname(__DIR__));
define('CONFIG_DIR', ROOT_DIR . '/config');
define('STORAGE_DIR', ROOT_DIR . '/storage');

require APP_DIR . '/libraries/Logger.php';
require APP_DIR . '/libraries/Security.php';
require APP_DIR . '/libraries/Database.php';
require APP_DIR . '/libraries/DesignStyles.php';
require APP_DIR . '/libraries/Inbox.php';

const ROLES = Security::ROLES;
const IDLE_LIMIT = Security::IDLE_LIMIT;

/**
 * Peta isi config/platforms/<platform>.json → kunci datar di $GLOBALS['cfg'] yang dipakai modul sosial.
 * Menambah platform / opsi baru cukup menambah baris di sini.
 */
const PLATFORM_KEYMAP = [
    'facebook'  => ['app_id' => 'meta_app_id', 'app_secret' => 'meta_app_secret', 'extra_scopes' => 'extra_scopes',
                    'graph_base' => 'graph_base', 'dialog' => 'fb_dialog', 'webhook_verify_token' => 'fb_webhook_token'],
    'instagram' => ['app_id' => 'ig_app_id', 'app_secret' => 'ig_app_secret', 'redirect_uri' => 'ig_redirect_uri',
                    'graph_base' => 'ig_graph_base', 'dialog' => 'ig_dialog', 'token_url' => 'ig_token_url', 'webhook_verify_token' => 'ig_webhook_token'],
    'threads'   => ['app_id' => 'threads_app_id', 'app_secret' => 'threads_app_secret', 'redirect_uri' => 'threads_redirect_uri',
                    'graph_base' => 'threads_graph_base', 'dialog' => 'threads_dialog', 'token_url' => 'threads_token_url', 'webhook_verify_token' => 'threads_webhook_token'],
    'twitter'   => ['api_key' => 'x_api_key', 'api_secret' => 'x_api_secret', 'bearer_token' => 'x_bearer_token',
                    'client_id' => 'x_client_id', 'client_secret' => 'x_client_secret', 'redirect_uri' => 'x_redirect_uri'],
    'tiktok'    => ['client_key' => 'tiktok_client_key', 'client_secret' => 'tiktok_client_secret', 'redirect_uri' => 'tiktok_redirect_uri'],
    'youtube'   => ['client_id' => 'yt_client_id', 'client_secret' => 'yt_client_secret', 'redirect_uri' => 'yt_redirect_uri',
                    'privacy' => 'yt_privacy', 'shorts' => 'yt_shorts'],
];

/**
 * Gabungkan konfigurasi: app/config.php (app_key, base_url) → config/database.php → config/platforms/*.json.
 * Berkas yang lebih belakang menimpa yang lebih depan, dan nilai kosong di JSON tidak menimpa apa pun, jadi
 * app/config.php model lama (yang masih memuat db_* / meta_* / ig_*) tetap berfungsi.
 */
function load_config(): array
{
    $cfg = (array)require APP_DIR . '/config.php';
    if (is_file(CONFIG_DIR . '/database.php')) $cfg = array_merge($cfg, (array)require CONFIG_DIR . '/database.php');
    foreach (PLATFORM_KEYMAP as $platform => $map) {
        $f = CONFIG_DIR . "/platforms/$platform.json";
        if (!is_file($f)) continue;
        $j = json_decode((string)file_get_contents($f), true);
        if (!is_array($j)) { Logger::error("config/platforms/$platform.json bukan JSON yang valid"); continue; }
        foreach ($map as $jsonKey => $cfgKey) {
            if (isset($j[$jsonKey]) && is_scalar($j[$jsonKey]) && trim((string)$j[$jsonKey]) !== '') $cfg[$cfgKey] = trim((string)$j[$jsonKey]);
        }
    }
    return $cfg;
}

if (!is_file(APP_DIR . '/config.php')) { http_response_code(500); exit('Konfigurasi belum dibuat (app/config.php).'); }
$GLOBALS['cfg'] = load_config();
ini_set('display_errors', '0');

set_exception_handler(function (Throwable $e): void {
    Logger::error('Exception tak tertangani: ' . get_class($e) . ': ' . $e->getMessage(), ['at' => basename($e->getFile()) . ':' . $e->getLine()]);
    if (PHP_SAPI === 'cli') { fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n"); exit(1); }
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); }
    echo 'Kesalahan server.';
});

Security::sendHeaders();
Security::startSession();

function db(): PDO { return Database::pdo(); }
function csrf(): string { return Security::csrfToken(); }
function csrf_ok(): bool { return Security::csrfOk(); }
function enc(string $plain): string { return Security::encrypt($plain); }
function dec(string $b64): ?string { return Security::decrypt($b64); }
function can_manage(string $actor, string $target): bool { return Security::canManage($actor, $target); }
/** Menautkan (menambah) akun sosial media: Administrator Utama dan Admin. Memutuskan akun tetap hanya Administrator Utama. */
function can_link_social(array $u): bool { return in_array($u['role'] ?? '', ['superadmin', 'admin'], true); }
function setting_get(string $name): ?string { return Database::setting($name); }
function setting_set(string $name, string $value): void { Database::setSetting($name, $value); }

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) return null;
    if (time() - (int)($_SESSION['last'] ?? 0) > IDLE_LIMIT) { $_SESSION = []; return null; }
    $st = db()->prepare('SELECT id, username, role FROM users WHERE id = ? AND active = 1');
    $st->execute([$_SESSION['uid']]);
    $u = $st->fetch();
    if (!$u) { $_SESSION = []; return null; }
    $_SESSION['last'] = time();
    $_SESSION['uname'] = $u['username'];   // dipakai Logger::audit()
    return $u;
}
function json_out(array $d, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}
function require_login(bool $json = false): array
{
    $u = current_user();
    if (!$u) {
        if ($json) json_out(['error' => 'Sesi berakhir, silakan login ulang.'], 401);
        header('Location: login.php'); exit;
    }
    return $u;
}
function load_api_cfg(): array
{
    $v = setting_get('api_config'); if (!$v) return [];
    $j = dec($v); $a = $j ? json_decode($j, true) : null;
    return is_array($a) ? $a : [];
}
