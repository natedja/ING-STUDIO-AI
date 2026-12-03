<?php
declare(strict_types=1);
/**
 * Pencatatan error & aktivitas.
 *   - File harian  : storage/logs/app-YYYY-MM-DD.log (satu baris per kejadian; log > 30 hari dihapus otomatis).
 *   - Audit (DB)   : Logger::audit() juga menulis ke tabel activity_logs (dibuat otomatis; gagal pun tidak mengganggu aplikasi).
 * Logger TIDAK PERNAH melempar error. Nilai konteks yang namanya mengandung password/token/secret/key disensor.
 */
final class Logger
{
    private const KEEP_DAYS = 30;
    private static bool $tableReady = false;

    public static function debug(string $msg, array $ctx = []): void   { self::write('DEBUG', $msg, $ctx); }
    public static function info(string $msg, array $ctx = []): void    { self::write('INFO', $msg, $ctx); }
    public static function warning(string $msg, array $ctx = []): void { self::write('WARN', $msg, $ctx); }
    public static function error(string $msg, array $ctx = []): void   { self::write('ERROR', $msg, $ctx); }

    /** Jejak aktivitas penting (login, kelola akun, putus akun sosial). */
    public static function audit(string $action, array $ctx = [], ?string $actor = null): void
    {
        $actor = $actor ?? (string)($_SESSION['uname'] ?? '-');
        self::write('AUDIT', $action, $ctx + ['actor' => $actor]);
        try {
            if (!function_exists('db')) return;
            $pdo = db();
            if (!self::$tableReady) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS activity_logs (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    actor VARCHAR(64) NOT NULL,
                    action VARCHAR(64) NOT NULL,
                    detail TEXT NULL,
                    ip VARCHAR(45) NOT NULL,
                    INDEX (created_at), INDEX (action)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                self::$tableReady = true;
            }
            $pdo->prepare('INSERT INTO activity_logs (actor, action, detail, ip) VALUES (?, ?, ?, ?)')
                ->execute([substr($actor, 0, 64), substr($action, 0, 64), json_encode(self::redact($ctx), JSON_UNESCAPED_UNICODE), self::ip()]);
        } catch (Throwable $e) {
            // audit ke database bersifat tambahan; file log tetap tercatat di atas
        }
    }

    private static function ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '-'), 0, 45); }

    private static function redact(array $ctx): array
    {
        foreach ($ctx as $k => $v) {
            if (is_array($v)) { $ctx[$k] = self::redact($v); continue; }
            if (preg_match('/pass|token|secret|key|authorization/i', (string)$k)) $ctx[$k] = '***';
        }
        return $ctx;
    }

    private static function dir(): string
    {
        $d = (defined('STORAGE_DIR') ? STORAGE_DIR : dirname(__DIR__, 2) . '/storage') . '/logs';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        return $d;
    }

    private static function write(string $level, string $msg, array $ctx): void
    {
        try {
            $msg  = str_replace(["\r", "\n"], ' ', $msg);
            $line = '[' . date('Y-m-d H:i:s') . '] ' . $level . ' ' . self::ip() . ' ' . $msg;
            if ($ctx) $line .= ' ' . json_encode(self::redact($ctx), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $dir = self::dir();
            $ok  = is_dir($dir) && @file_put_contents($dir . '/app-' . date('Y-m-d') . '.log', $line . "\n", FILE_APPEND | LOCK_EX) !== false;
            if (!$ok) error_log($line);   // folder tidak bisa ditulis → jatuh ke log error PHP/server
            if (random_int(1, 200) === 1) self::prune($dir);
        } catch (Throwable $e) {
            // jangan pernah mengganggu alur aplikasi
        }
    }

    private static function prune(string $dir): void
    {
        foreach (glob($dir . '/app-*.log') ?: [] as $f) {
            if (@filemtime($f) < time() - self::KEEP_DAYS * 86400) @unlink($f);
        }
    }
}
