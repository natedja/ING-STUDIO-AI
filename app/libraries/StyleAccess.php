<?php
declare(strict_types=1);
/**
 * Hak akses "Gaya desain judul" per user/admin, dengan pengelompokan (grup gaya).
 *
 *  - Daftar gaya (STYLES) = sumber kebenaran; urutannya = nomor gaya di panel pengaturan.
 *  - Administrator Utama selalu boleh semua gaya.
 *  - User/admin TANPA baris akses = boleh semua gaya (perilaku lama, jadi tidak ada yang terkunci saat update).
 *  - Hak efektif = gaya yang dicentang langsung  ∪  gaya milik grup yang ditetapkan ke akun itu.
 *  - Admin hanya boleh memberi gaya yang ia punya sendiri, dan hanya ke akun level "user".
 */
final class StyleAccess
{
    /** kunci => label. Kunci 'ioto' dipakai untuk "ioto Frame" (video) sekaligus "Frame iotomagz" (carousel). */
    public const STYLES = [
        'card'    => 'Kartu Putih',
        'neon'    => 'Neon',
        'news'    => 'Breaking',
        'outline' => 'Outline',
        'sticker' => 'Sticker',
        'ioto'    => 'ioto Frame / Frame iotomagz',
        'hm'      => 'Humas Media',
        'kota'    => 'Frame Kota WOW',
    ];

    public static function ensure(PDO $db): bool
    {
        static $ok = null; if ($ok !== null) return $ok;
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS style_groups (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NOT NULL UNIQUE, styles TEXT NOT NULL,
                created_by VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $db->exec('CREATE TABLE IF NOT EXISTS style_user_access (
                username VARCHAR(64) NOT NULL PRIMARY KEY, styles TEXT NOT NULL, group_ids TEXT NOT NULL,
                updated_by VARCHAR(64) NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            return $ok = true;
        } catch (Throwable $e) {
            try { $db->query('SELECT 1 FROM style_groups LIMIT 1'); $db->query('SELECT 1 FROM style_user_access LIMIT 1'); return $ok = true; }
            catch (Throwable $e2) { Logger::error('StyleAccess::ensure: ' . $e->getMessage()); return $ok = false; }
        }
    }

    /** Buang kunci yang tidak dikenal + duplikat; urutan mengikuti STYLES. */
    public static function clean(array $keys): array
    {
        $want = array_flip(array_map('strval', $keys));
        return array_values(array_filter(array_keys(self::STYLES), fn($k) => isset($want[$k])));
    }

    /** @return array<int,array{id:int,name:string,styles:string[]}> */
    public static function groups(PDO $db): array
    {
        $out = [];
        foreach ($db->query('SELECT id, name, styles FROM style_groups ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'styles' => self::clean((array)json_decode((string)$r['styles'], true))];
        }
        return $out;
    }

    /** Baris akses satu akun: null = tidak ada (boleh semua). */
    public static function userRow(PDO $db, string $username): ?array
    {
        $st = $db->prepare('SELECT styles, group_ids FROM style_user_access WHERE username = ?');
        $st->execute([$username]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return ['styles' => self::clean((array)json_decode((string)$r['styles'], true)),
                'groups' => array_values(array_map('intval', (array)json_decode((string)$r['group_ids'], true)))];
    }

    /** Daftar gaya yang boleh dipakai akun ini. null = semua gaya. */
    public static function allowedFor(PDO $db, array $u): ?array
    {
        if (($u['role'] ?? '') === 'superadmin') return null;
        if (!self::ensure($db)) return null;                       // tabel tak bisa dibuat → jangan mengunci siapa pun
        $row = self::userRow($db, (string)$u['username']);
        if ($row === null) return null;
        $set = $row['styles'];
        if ($row['groups']) foreach (self::groups($db) as $g) if (in_array($g['id'], $row['groups'], true)) $set = array_merge($set, $g['styles']);
        return self::clean($set);
    }

    public static function forget(PDO $db, string $username): void
    {
        try { $db->prepare('DELETE FROM style_user_access WHERE username = ?')->execute([$username]); } catch (Throwable $e) { /* tabel belum ada */ }
    }
}
