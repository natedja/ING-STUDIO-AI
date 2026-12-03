<?php
declare(strict_types=1);
/**
 * Koneksi database tunggal (PDO) dan tabel pengaturan (settings).
 * Kredensial dibaca dari config/database.php (digabung oleh app/bootstrap.php ke $GLOBALS['cfg']).
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c    = $GLOBALS['cfg'];
            $port = !empty($c['db_port']) ? ';port=' . (int)$c['db_port'] : '';
            self::$pdo = new PDO(
                "mysql:host={$c['db_host']}{$port};dbname={$c['db_name']};charset=utf8mb4",
                $c['db_user'],
                $c['db_pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
        }
        return self::$pdo;
    }

    public static function setting(string $name): ?string
    {
        $st = self::pdo()->prepare('SELECT value FROM settings WHERE name = ?');
        $st->execute([$name]);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function setSetting(string $name, string $value): void
    {
        self::pdo()
            ->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
            ->execute([$name, $value]);
    }
}
