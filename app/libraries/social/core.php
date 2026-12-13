<?php
declare(strict_types=1);
// ING Studio — Inti modul sosial media: konfigurasi, HTTP ke API platform, akun terhubung, tautan media bertanda tangan, penyusun caption.
// Dimuat oleh app/social_lib.php. Fungsi bersifat global (tanpa namespace) agar kompatibel dengan endpoint lama.

const SOCIAL_MIME = [
    'image/jpeg'      => ['image', 'jpg'],
    'image/png'       => ['image', 'png'],
    'video/mp4'       => ['video', 'mp4'],
    'video/quicktime' => ['video', 'mov'],
];

// Nilai di $GLOBALS['cfg'] (gabungan app/config.php + config/database.php + config/platforms/*.json, lihat load_config() di
// app/bootstrap.php) menimpa bawaan ini. Wajib diisi: config/platforms/facebook.json → app_id, app_secret; base_url di app/config.php.
function social_cfg(): array {
    return $GLOBALS['cfg'] + [
        'base_url'   => 'https://ai.iotomagz.com',
        'graph_base' => 'https://graph.facebook.com/v23.0',   // cek versi terbaru di developers.facebook.com
        'fb_dialog'  => 'https://www.facebook.com/v23.0/dialog/oauth',
        // Login Instagram (tanpa Facebook Page). Isi app_id & app_secret di config/platforms/instagram.json untuk mengaktifkan.
        // Threads (Threads API, host graph.threads.net — BUKAN graph.instagram.com). Isi app_id & app_secret di config/platforms/threads.json.
        'threads_dialog'     => 'https://threads.net/oauth/authorize',
        'threads_token_url'  => 'https://graph.threads.net/oauth/access_token',
        'threads_graph_base' => 'https://graph.threads.net/v1.0',
        'ig_dialog'     => 'https://www.instagram.com/oauth/authorize',
        'ig_token_url'  => 'https://api.instagram.com/oauth/access_token',
        'ig_graph_base' => 'https://graph.instagram.com/v23.0',
        'media_dir'  => dirname(APP_DIR) . '/storage/social',   // di luar public/
    ];
}

function social_media_dir(): string {
    $d = social_cfg()['media_dir'];
    if (!is_dir($d) && !mkdir($d, 0750, true)) throw new RuntimeException('folder media tidak bisa dibuat: ' . $d);
    return $d;
}

// Satu pintu HTTP ke API platform. Melempar RuntimeException kalau gagal / ada field "error".
function social_http(string $method, string $url, array $fields = []): array {
    if ($method === 'GET' && $fields) $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($fields);
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300, CURLOPT_CONNECTTIMEOUT => 15]);
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $fields); }
    $body = curl_exec($ch);
    if ($body === false) throw new RuntimeException('koneksi gagal: ' . curl_error($ch));
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $j = json_decode((string)$body, true);
    if ($code >= 400 || !is_array($j) || isset($j['error'])) {
        $m = is_array($j) && isset($j['error']['message']) ? $j['error']['message'] : substr((string)$body, 0, 200);
        throw new RuntimeException("HTTP $code: $m");
    }
    return $j;
}

// Kolom tambahan untuk akun Login Instagram: api ('fb' = token Page lewat Facebook, 'igl' = token Login Instagram)
// dan token_exp (kedaluwarsa token). Dibuat otomatis sekali; kalau user DB tidak boleh ALTER, jalankan database/social.sql.
function social_ensure_cols(): bool {
    static $ok = null; if ($ok !== null) return $ok;
    try {
        $db = db(); $have = [];
        foreach ($db->query('SHOW COLUMNS FROM social_accounts')->fetchAll(PDO::FETCH_ASSOC) as $col) $have[$col['Field']] = true;
        if (!isset($have['api']))       $db->exec("ALTER TABLE social_accounts ADD COLUMN api VARCHAR(8) NOT NULL DEFAULT 'fb'");
        if (!isset($have['token_exp'])) $db->exec('ALTER TABLE social_accounts ADD COLUMN token_exp INT NULL');
        return $ok = true;
    } catch (Throwable $e) {
        Logger::error('social_ensure_cols: ' . $e->getMessage());
        return $ok = false;
    }
}

// Kolom tambahan scheduled_posts: tt_music = 1 → post foto/carousel TikTok dikirim dengan auto_add_music (musik rekomendasi TikTok).
// Dibuat otomatis sekali; kalau user DB tidak boleh ALTER, jalankan baris ALTER di database/social.sql. Mengembalikan false kalau kolom belum ada.
function social_ensure_post_cols(): bool {
    static $ok = null; if ($ok !== null) return $ok;
    try {
        $db = db(); $have = [];
        foreach ($db->query('SHOW COLUMNS FROM scheduled_posts')->fetchAll(PDO::FETCH_ASSOC) as $col) $have[$col['Field']] = true;
        if (!isset($have['tt_music'])) $db->exec('ALTER TABLE scheduled_posts ADD COLUMN tt_music TINYINT(1) NOT NULL DEFAULT 0');
        return $ok = true;
    } catch (Throwable $e) {
        Logger::error('social_ensure_post_cols: ' . $e->getMessage());
        return $ok = false;
    }
}

// ── Pembatas akses akun sosial ──
// Akun sosial milik pengguna yang menghubungkannya (kolom connected_by). Pengguna/admin lain TIDAK bisa melihat,
// memakai, menjadwalkan, atau mengirim lewat akun itu. Hanya Administrator Utama (superadmin) yang melihat semuanya.
function social_is_super(array $me): bool { return ($me['role'] ?? '') === 'superadmin'; }

// Berbagi akses: pemilik akun (atau Administrator Utama) bisa mengizinkan user/admin lain MEMAKAI akun itu
// (menjadwalkan & melihat antreannya). Yang diberi akses tidak bisa membagikan lagi, memutuskan, atau mengambil alih akun.
// Tabel dibuat otomatis sekali; kalau user DB tidak boleh CREATE, jalankan database/social.sql. Kalau tabel tidak ada,
// akses dibagikan dianggap kosong (akun tetap aman: hanya pemilik + Administrator Utama).
function social_ensure_access(): bool {
    static $ok = null; if ($ok !== null) return $ok;
    try {
        db()->exec('CREATE TABLE IF NOT EXISTS social_account_access (
            account_id INT NOT NULL, username VARCHAR(64) NOT NULL, granted_by VARCHAR(64) NOT NULL, created_at INT NOT NULL,
            PRIMARY KEY (account_id, username), KEY idx_user (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        return $ok = true;
    } catch (Throwable $e) {
        // Mungkin tabelnya sudah ada tetapi user DB tak boleh CREATE: tes baca saja.
        try { db()->query('SELECT 1 FROM social_account_access LIMIT 1'); return $ok = true; }
        catch (Throwable $e2) { Logger::error('social_ensure_access: ' . $e->getMessage()); return $ok = false; }
    }
}

/** Potongan WHERE untuk tabel social_accounts (alias $alias): akun milik sendiri + akun yang dibagikan kepadanya. [sql, params] */
function social_scope(array $me, string $alias = 'a'): array {
    if (social_is_super($me)) return ['1=1', []];
    $u = (string)($me['username'] ?? '');
    if (!social_ensure_access()) return ["$alias.connected_by = ?", [$u]];
    return ["($alias.connected_by = ? OR EXISTS (SELECT 1 FROM social_account_access x WHERE x.account_id = $alias.id AND x.username = ?))", [$u, $u]];
}

/** Apakah $me boleh memakai akun sosial $accountId (milik sendiri / dibagikan)? */
function social_can_use_account(array $me, int $accountId): bool {
    [$w, $p] = social_scope($me, 'a');
    $st = db()->prepare("SELECT 1 FROM social_accounts a WHERE a.id = ? AND $w");
    $st->execute(array_merge([$accountId], $p));
    return (bool)$st->fetchColumn();
}

/** Apakah $me boleh mengelola jadwal $postId (jadwal itu menunjuk ke akun yang boleh ia pakai)? */
function social_can_use_post(array $me, int $postId): bool {
    [$w, $p] = social_scope($me, 'a');
    $st = db()->prepare("SELECT 1 FROM scheduled_posts sp JOIN social_accounts a ON a.id = sp.account_id WHERE sp.id = ? AND $w");
    $st->execute(array_merge([$postId], $p));
    return (bool)$st->fetchColumn();
}

/** Hanya pemilik akun atau Administrator Utama yang boleh mengatur siapa saja yang diberi akses. */
function social_can_share(array $me, int $accountId): bool {
    if (social_is_super($me)) return (bool)db()->query('SELECT 1 FROM social_accounts WHERE id=' . (int)$accountId)->fetchColumn();
    $st = db()->prepare('SELECT 1 FROM social_accounts WHERE id=? AND connected_by=?');
    $st->execute([$accountId, (string)($me['username'] ?? '')]);
    return (bool)$st->fetchColumn();
}

/** Daftar username yang diberi akses ke satu akun. */
function social_shared_with(int $accountId): array {
    if (!social_ensure_access()) return [];
    $st = db()->prepare('SELECT username FROM social_account_access WHERE account_id=? ORDER BY username');
    $st->execute([$accountId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** Ganti seluruh daftar akses sebuah akun. $usernames sudah divalidasi pemanggil. */
function social_set_shares(int $accountId, array $usernames, string $by): void {
    if (!social_ensure_access()) throw new RuntimeException('tabel social_account_access belum ada — jalankan database/social.sql');
    $db = db(); $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM social_account_access WHERE account_id=?')->execute([$accountId]);
        $ins = $db->prepare('INSERT INTO social_account_access (account_id, username, granted_by, created_at) VALUES (?,?,?,?)');
        foreach (array_values(array_unique($usernames)) as $u) $ins->execute([$accountId, $u, $by, time()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

function social_upsert_account(string $platform, string $extId, string $name, string $token, string $by, string $api = 'fb', ?int $exp = null): void {
    $db = db();
    $cols = social_ensure_cols();
    if (in_array($api, ['igl', 'thr', 'x', 'tt', 'yt'], true) && !$cols) throw new RuntimeException('kolom api/token_exp belum ada di tabel social_accounts — jalankan database/social.sql (bagian ALTER)');
    $st = $db->prepare('SELECT id, connected_by FROM social_accounts WHERE platform=? AND external_id=?');
    $st->execute([$platform, $extId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $id = $row ? $row['id'] : false;
    $tok = enc($token);
    if ($id) {
        // Akun yang sudah ada hanya diperbarui (id, jadwal, dan riwayatnya tetap). Token lama tidak ditimpa dengan token kosong.
        if (trim($token) === '') return;
        // Akun milik pengguna lain tidak boleh diambil alih. Administrator Utama boleh menyambung ulang (memperbarui token)
        // tanpa mengubah pemiliknya, supaya akun itu tetap tidak terlihat oleh pengguna lain.
        $owner = (string)$row['connected_by'];
        $isSuper = (function () use ($db, $by): bool {
            $q = $db->prepare('SELECT role FROM users WHERE username=?'); $q->execute([$by]);
            return $q->fetchColumn() === 'superadmin';
        })();
        if ($owner !== $by && !$isSuper) throw new RuntimeException('akun ini sudah dihubungkan oleh pengguna lain');
        $keep = $owner !== '' ? $owner : $by;
        $db->prepare('UPDATE social_accounts SET name=?, token_enc=?, connected_by=? WHERE id=?')->execute([$name, $tok, $keep, $id]);
        if ($cols) $db->prepare('UPDATE social_accounts SET api=?, token_exp=? WHERE id=?')->execute([$api, $exp, $id]);
    } else {
        $db->prepare('INSERT INTO social_accounts (platform, external_id, name, token_enc, connected_by, created_at) VALUES (?,?,?,?,?,?)')
           ->execute([$platform, $extId, $name, $tok, $by, time()]);
        if ($cols) $db->prepare('UPDATE social_accounts SET api=?, token_exp=? WHERE id=?')->execute([$api, $exp, (int)$db->lastInsertId()]);
    }
}

// Instagram TIDAK menerima unggahan file: Meta mengunduh media dari URL publik. Karena media disimpan di luar public/,
// dipakai tautan bertanda tangan + kedaluwarsa (api/media.php). PNG diubah ke JPEG di sana (Instagram hanya menerima JPEG).
function social_media_sig(string $file, int $exp, int $jpeg): string {
    $key = hash('sha256', (string)$GLOBALS['cfg']['app_key'] . '|public-media', true);
    return hash_hmac('sha256', "$file|$exp|$jpeg", $key);
}

function social_media_url(string $file, bool $jpeg = false, int $ttl = 7200): string {
    $exp = time() + $ttl; $j = $jpeg ? 1 : 0;
    return rtrim((string)social_cfg()['base_url'], '/') . '/api/media.php?' . http_build_query([
        'f' => $file, 'e' => $exp, 'j' => $j, 's' => social_media_sig($file, $exp, $j)]);
}

function social_compose(string $caption, string $hashtags): string {
    $c = trim($caption); $h = trim($hashtags);
    return $h === '' ? $c : ($c === '' ? $h : "$c\n\n$h");
}
