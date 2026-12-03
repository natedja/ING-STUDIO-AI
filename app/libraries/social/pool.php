<?php
declare(strict_types=1);
// ING Studio — Pool Media: simpan, daftar, caption, hapus, dan layani file media.
// Dimuat oleh app/social_lib.php. Fungsi bersifat global (tanpa namespace) agar kompatibel dengan endpoint lama.

const POOL_MAX_SLIDES = 10;

// ── Kuota penyimpanan per pengguna ──
// Jatah total 3 GB per akun (user maupun admin): 1 GB Pustaka Media + 2 GB Media Pool.
//  • Media Pool tersimpan di server → kuota ditegakkan di sini (pool_save menolak upload yang melewati jatah).
//  • Pustaka Media: GAMBAR tersimpan di server (storage/library, terkompres; lihat app/library_lib.php) dan kuotanya
//    ditegakkan di sana; VIDEO hasil render sementara masih di browser (IndexedDB) dan dihitung studio.html.
//    api/pool.php?a=usage menyampaikan jatah + pemakaian gambar di server supaya satu sumber kebenaran.
// Bisa diubah di app/config.php: 'quota_library_mb' => 1024, 'quota_pool_mb' => 2048.
const QUOTA_LIBRARY_MB = 1024;
const QUOTA_POOL_MB    = 2048;

function quota_limits(): array {
    $c = $GLOBALS['cfg'] ?? [];
    $lib  = max(0, (int)($c['quota_library_mb'] ?? QUOTA_LIBRARY_MB)) * 1048576;
    $pool = max(0, (int)($c['quota_pool_mb']    ?? QUOTA_POOL_MB))    * 1048576;
    return ['library' => $lib, 'pool' => $pool, 'total' => $lib + $pool];
}

// Byte yang dipakai Media Pool milik $username (semua media + thumbnail item buatannya). Dihitung dari ukuran file
// sebenarnya di disk, jadi menghapus item otomatis mengembalikan jatah dan tidak butuh perubahan skema database.
function pool_usage(string $username): int {
    $st = db()->prepare('SELECT media, thumb FROM pool_items WHERE created_by=?');
    $st->execute([$username]);
    $dir = social_media_dir(); $sum = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $files = json_decode((string)$r['media'], true) ?: [];
        if (!empty($r['thumb'])) $files[] = $r['thumb'];
        foreach ($files as $f) { $sz = @filesize($dir . '/' . basename((string)$f)); if ($sz !== false) $sum += $sz; }
    }
    return $sum;
}

function pool_usage_info(string $username): array {
    $q = quota_limits(); $used = pool_usage($username);
    return ['pool' => ['used' => $used, 'quota' => $q['pool']],
            'library' => ['quota' => $q['library'], 'used' => function_exists('lib_usage') ? lib_usage($username) : 0],
            'total_quota' => $q['total']];
}

function pool_fmt_bytes(int $b): string {
    if ($b >= 1073741824) return rtrim(rtrim(number_format($b / 1073741824, 2, '.', ''), '0'), '.') . ' GB';
    return rtrim(rtrim(number_format($b / 1048576, 1, '.', ''), '0'), '.') . ' MB';
}

function pool_mime(string $file): string { return (string)(new finfo(FILEINFO_MIME_TYPE))->file($file); }

// Simpan item baru; kalau client_key sudah ada, hanya caption/hashtag yang diperbarui (generate ulang caption).
function pool_save(string $key, string $caption, string $hashtags, array $files, ?string $thumbTmp, string $by, ?array $actor = null): array {
    if (!preg_match('/^[A-Za-z0-9-]{8,40}$/', $key)) throw new InvalidArgumentException('key tidak valid');
    $db = db();
    $st = $db->prepare('SELECT id FROM pool_items WHERE client_key=?');
    $st->execute([$key]);
    if ($id = $st->fetchColumn()) {
        // key yang sudah ada milik akun lain tidak boleh disentuh (isolasi Media Pool)
        if ($actor !== null && !pool_can_access($actor, (array)pool_item((int)$id))) throw new InvalidArgumentException('key tidak valid');
        pool_set_caption((int)$id, $caption, $hashtags); return ['id' => (int)$id, 'created' => false];
    }

    if (!$files) throw new InvalidArgumentException('tidak ada media');
    $kinds = [];
    foreach ($files as $f) {
        $mime = pool_mime($f);
        if (!isset(SOCIAL_MIME[$mime])) throw new InvalidArgumentException(
            "format media tidak didukung ($mime). Gambar: JPG/PNG. Video: MP4 (render memakai Chrome/Edge 126 ke atas).");
        $kinds[SOCIAL_MIME[$mime][0]] = 1;
    }
    if (count($kinds) !== 1) throw new InvalidArgumentException('gambar dan video tidak boleh dicampur');
    if (isset($kinds['video'])) {
        if (count($files) !== 1) throw new InvalidArgumentException('video harus satu file');
        $type = 'video';
    } else {
        if (count($files) > POOL_MAX_SLIDES) throw new InvalidArgumentException('maksimal ' . POOL_MAX_SLIDES . ' slide');
        $type = count($files) === 1 ? 'image' : 'carousel';
    }
    // Kuota Media Pool: jatah pembuat item (bukan Administrator Utama yang menghapus/menyimpan atas nama orang lain).
    $incoming = 0;
    foreach ($files as $f) $incoming += (int)@filesize($f);
    if ($type === 'video' && $thumbTmp !== null) $incoming += (int)@filesize($thumbTmp);
    $quota = quota_limits()['pool']; $used = pool_usage($by);
    if ($used + $incoming > $quota) throw new InvalidArgumentException(
        'Kuota Media Pool penuh: terpakai ' . pool_fmt_bytes($used) . ' dari ' . pool_fmt_bytes($quota)
        . ', upload ini butuh ' . pool_fmt_bytes($incoming) . '. Hapus item lama di Pool Media untuk mengosongkan ruang.');
    $dir = social_media_dir(); $names = []; $thumb = null;
    $put = function (string $tmp) use ($dir, &$names): string {
        $fn = bin2hex(random_bytes(12)) . '.' . SOCIAL_MIME[pool_mime($tmp)][1];
        if (!copy($tmp, "$dir/$fn")) throw new RuntimeException('gagal menyimpan media');
        $names[] = $fn;
        return $fn;
    };
    try {
        $media = array_map($put, $files);
        if ($type === 'video' && $thumbTmp !== null && pool_mime($thumbTmp) === 'image/jpeg') $thumb = $put($thumbTmp);
        $db->prepare('INSERT INTO pool_items (client_key, type, caption, hashtags, media, thumb, created_by, created_at) VALUES (?,?,?,?,?,?,?,?)')
           ->execute([$key, $type, trim($caption), trim($hashtags), json_encode($media), $thumb, $by, time()]);
    } catch (Throwable $e) {
        foreach ($names as $n) @unlink("$dir/$n");
        throw $e;
    }
    return ['id' => (int)$db->lastInsertId(), 'created' => true];
}

function pool_item(int $id): ?array {
    $st = db()->prepare('SELECT * FROM pool_items WHERE id=?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ── Isolasi Media Pool ──
// Tiap user/admin hanya melihat & mengubah item buatannya sendiri; Administrator Utama melihat semuanya.
// Tambahan hanya-lihat: item yang dipakai jadwal pada akun sosial yang boleh dipakai $me (mis. akun yang dibagikan
// kepadanya) tetap bisa dilihat thumbnail-nya supaya antrean Jadwal Posting tidak berlubang.
function pool_can_access(array $me, array $item, bool $viewOnly = false): bool {
    if (!$item) return false;
    if (social_is_super($me) || (string)($item['created_by'] ?? '') === (string)($me['username'] ?? '')) return true;
    if (!$viewOnly) return false;
    [$w, $p] = social_scope($me, 'a');
    $st = db()->prepare("SELECT 1 FROM scheduled_posts sp JOIN social_accounts a ON a.id = sp.account_id WHERE sp.pool_id = ? AND $w LIMIT 1");
    $st->execute(array_merge([(int)$item['id']], $p));
    return (bool)$st->fetchColumn();
}

function pool_list(?string $type = null, ?array $me = null): array {
    $db = db();
    $w = []; $args = [];
    if ($type !== null) { $w[] = 'type=?'; $args[] = $type; }
    if ($me !== null && !social_is_super($me)) { $w[] = 'created_by=?'; $args[] = (string)$me['username']; }
    $st = $db->prepare('SELECT * FROM pool_items' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY id DESC');
    $st->execute($args);
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'type' => $r['type'], 'caption' => $r['caption'], 'hashtags' => $r['hashtags'],
        'count' => count(json_decode((string)$r['media'], true) ?: []), 'created_by' => $r['created_by'], 'created_at' => (int)$r['created_at'],
    ], $st->fetchAll(PDO::FETCH_ASSOC));
}

function pool_set_caption(int $id, string $caption, string $hashtags): void {
    db()->prepare('UPDATE pool_items SET caption=?, hashtags=? WHERE id=?')->execute([trim($caption), trim($hashtags), $id]);
}

function pool_active_posts(int $id): int {
    $st = db()->prepare("SELECT COUNT(*) FROM scheduled_posts WHERE pool_id=? AND status IN ('pending','processing')");
    $st->execute([$id]);
    return (int)$st->fetchColumn();
}

// $user = hasil require_login()/current_user(): ['id','username','role'].
function pool_delete(int $id, array $user): void {
    $it = pool_item($id);
    if (!$it) throw new InvalidArgumentException('item tidak ditemukan');
    if ($user['role'] !== 'superadmin' && $it['created_by'] !== $user['username'])
        throw new InvalidArgumentException('hanya pembuat item atau Administrator Utama yang bisa menghapus');
    if (($n = pool_active_posts($id)) > 0) throw new InvalidArgumentException("masih ada $n jadwal menunggu untuk item ini; batalkan dulu");
    $dir = social_media_dir();
    foreach (array_merge(json_decode((string)$it['media'], true) ?: [], $it['thumb'] ? [$it['thumb']] : []) as $f) @unlink("$dir/$f");
    db()->prepare('DELETE FROM pool_items WHERE id=?')->execute([$id]);
}

// Path file milik item: media ke-$idx, atau thumbnail ($thumb=true; untuk non-video = media pertama).
function pool_file(int $id, int $idx, bool $thumb): ?string {
    $it = pool_item($id);
    if (!$it) return null;
    $media = json_decode((string)$it['media'], true) ?: [];
    $fn = $thumb ? ($it['thumb'] ?: ($media[0] ?? null)) : ($media[$idx] ?? null);
    $p = $fn ? social_media_dir() . '/' . $fn : null;
    return $p !== null && is_file($p) ? $p : null;
}

// Kirim file dengan dukungan Range (supaya <video> bisa di-seek).
function pool_serve(string $path): void {
    $size = (int)filesize($path); $start = 0; $end = $size - 1;
    header('Content-Type: ' . pool_mime($path));
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=3600');
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] !== '') { $start = (int)$m[1]; if ($m[2] !== '') $end = min((int)$m[2], $end); }
        else $start = max(0, $size - (int)$m[2]);
        if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); return; }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Length: ' . ($end - $start + 1));
    $fp = fopen($path, 'rb'); fseek($fp, $start);
    for ($left = $end - $start + 1; $left > 0 && !feof($fp); ) { $b = (string)fread($fp, min(65536, $left)); echo $b; $left -= strlen($b); }
    fclose($fp);
}
