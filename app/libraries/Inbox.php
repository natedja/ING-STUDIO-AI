<?php
declare(strict_types=1);
/**
 * Kotak masuk "Kirim ke ING Studio" — menampung ringkasan isu dari aplikasi lain (saat ini: Analisaas)
 * sampai dibuka oleh seorang pengguna ING Studio, lalu mengisinya ke Langkah 1 (Prompt & Tema).
 *
 *  - Pengirim (server Analisaas) memanggil api/inbox.php?a=receive dengan header X-Inbox-Token
 *    (nilai = 'inbox_token' di app/config.php). Hasilnya id acak 48 hex + tautan pembuka.
 *  - Pengguna membuka  index.php?inbox=<id>  (login dulu bila perlu). Item itu "diklaim" oleh akun pertama
 *    yang membukanya; akun lain ditolak. Akun yang sama boleh membuka ulang sampai kedaluwarsa.
 *  - Item kedaluwarsa 48 jam setelah diterima dan dibersihkan otomatis.
 */
final class Inbox
{
    public const TTL_HOURS = 48;
    public const MAX_BODY  = 65536;   // byte, batas isi permintaan
    public const MAX_SRC   = 8;       // jumlah tautan sumber yang dibawa

    public static function ensure(PDO $db): bool
    {
        static $ok = null; if ($ok !== null) return $ok;
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS inbox_items (
                id CHAR(48) NOT NULL PRIMARY KEY,
                source VARCHAR(32) NOT NULL DEFAULT \'analisaas\',
                payload MEDIUMTEXT NOT NULL,
                claimed_by VARCHAR(64) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at DATETIME NOT NULL,
                INDEX (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            return $ok = true;
        } catch (Throwable $e) {
            try { $db->query('SELECT 1 FROM inbox_items LIMIT 1'); return $ok = true; }
            catch (Throwable $e2) { Logger::error('Tabel inbox_items tidak bisa dibuat: ' . $e->getMessage()); return $ok = false; }
        }
    }

    private static function str($v, int $max): string
    {
        $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)(is_scalar($v) ? $v : '')) ?? '');
        return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
    }

    /** Bersihkan & batasi payload dari pengirim. Mengembalikan array siap simpan, atau string pesan kesalahan. */
    public static function clean(array $in): array|string
    {
        $title = self::str($in['title'] ?? '', 200);
        $summary = self::str($in['summary'] ?? '', 6000);
        if ($title === '') return 'Judul isu kosong.';
        if ($summary === '') return 'Ringkasan isu kosong.';

        $provs = [];
        foreach ((array)($in['provinces'] ?? []) as $p) { $p = self::str($p, 40); if ($p !== '' && !in_array($p, $provs, true)) $provs[] = $p; if (count($provs) >= 40) break; }

        $sources = [];
        foreach ((array)($in['sources'] ?? []) as $s) {
            if (!is_array($s)) continue;
            $url = self::str($s['url'] ?? '', 500);
            if (!preg_match('~^https?://[^\s<>"\']+$~i', $url)) continue;
            $sources[] = ['title' => self::str($s['title'] ?? '', 200), 'url' => $url, 'media' => self::str($s['media'] ?? '', 80), 'province' => self::str($s['province'] ?? '', 40)];
            if (count($sources) >= self::MAX_SRC) break;
        }

        $sent = self::str($in['sentiment'] ?? '', 10);
        return [
            'origin'    => 'analisaas',
            'issue_id'  => (int)($in['issue_id'] ?? 0),
            'title'     => $title,
            'summary'   => $summary,
            'summary_temp' => !empty($in['summary_temp']),
            'provinces' => $provs,
            'category'  => self::str($in['category'] ?? '', 40),
            'sentiment' => in_array($sent, ['positif', 'netral', 'negatif'], true) ? $sent : '',
            'score'     => max(0, min(100, (int)($in['score'] ?? 0))),
            'event_at'  => self::str($in['event_at'] ?? '', 40),
            'sources'   => $sources,
        ];
    }

    /** Simpan satu item; kembalikan id-nya. */
    public static function store(array $clean): string
    {
        $db = db(); self::ensure($db);
        $db->exec('DELETE FROM inbox_items WHERE expires_at < NOW()');
        $id = bin2hex(random_bytes(24));
        $db->prepare('INSERT INTO inbox_items (id, source, payload, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ' . self::TTL_HOURS . ' HOUR))')
           ->execute([$id, 'analisaas', json_encode($clean, JSON_UNESCAPED_UNICODE)]);
        return $id;
    }

    /**
     * Klaim item untuk $username. Mengembalikan payload (array), atau string pesan kesalahan.
     * Atomik: UPDATE hanya berhasil bila item belum diklaim atau sudah milik akun yang sama.
     */
    public static function claim(string $id, string $username): array|string
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $id)) return 'Tautan kiriman tidak valid.';
        $db = db(); if (!self::ensure($db)) return 'Kotak masuk belum siap (cek log server).';
        $db->prepare('UPDATE inbox_items SET claimed_by = ? WHERE id = ? AND expires_at > NOW() AND (claimed_by IS NULL OR claimed_by = ?)')
           ->execute([$username, $id, $username]);
        $st = $db->prepare('SELECT payload, claimed_by FROM inbox_items WHERE id = ? AND expires_at > NOW()');
        $st->execute([$id]); $row = $st->fetch();
        if (!$row) return 'Kiriman dari Analisaas sudah kedaluwarsa atau tidak ditemukan. Kirim ulang dari Analisaas.';
        if (($row['claimed_by'] ?? '') !== $username) return 'Kiriman ini sudah diambil akun lain.';
        $p = json_decode((string)$row['payload'], true);
        return is_array($p) ? $p : 'Isi kiriman rusak. Kirim ulang dari Analisaas.';
    }
}
