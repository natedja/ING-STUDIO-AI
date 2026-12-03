<?php
declare(strict_types=1);
/**
 * Keamanan: header HTTP, sesi, token CSRF, enkripsi AES-256-GCM, dan aturan level akun.
 *
 * PENTING: format enkripsi (base64 dari iv[12] + tag[16] + ciphertext, kunci = sha256(app_key)) TIDAK BOLEH
 * diubah — token akun sosial dan API Config yang sudah tersimpan di database dibuka dengan format ini.
 */
final class Security
{
    public const ROLES      = ['superadmin', 'admin', 'user'];
    public const IDLE_LIMIT = 12 * 3600;   // sesi berakhir bila 12 jam tidak aktif

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }

    public static function sendHeaders(): void
    {
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        if (self::isHttps()) header('Strict-Transport-Security: max-age=15552000');
    }

    /** Mulai sesi web. Di CLI (cron/tools) sesi tidak dibutuhkan, jadi tidak dibuat. */
    public static function startSession(): void
    {
        if (PHP_SAPI === 'cli') { $_SESSION = []; return; }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('ing_sid');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => self::isHttps(), 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf'];
    }

    public static function csrfOk(): bool
    {
        $t = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
        return is_string($t) && $t !== '' && hash_equals($_SESSION['csrf'] ?? '', $t);
    }

    public static function encrypt(string $plain): string
    {
        $k = hash('sha256', $GLOBALS['cfg']['app_key'], true);
        $iv = random_bytes(12);
        $tag = '';
        $c = openssl_encrypt($plain, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $c);
    }

    public static function decrypt(string $b64): ?string
    {
        $raw = base64_decode($b64, true);
        if ($raw === false || strlen($raw) < 29) return null;
        $k = hash('sha256', $GLOBALS['cfg']['app_key'], true);
        $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $p === false ? null : $p;
    }

    /** superadmin mengelola admin & user; admin hanya mengelola user. */
    public static function canManage(string $actor, string $target): bool
    {
        return $actor === 'superadmin' ? $target !== 'superadmin' : ($actor === 'admin' && $target === 'user');
    }
}
