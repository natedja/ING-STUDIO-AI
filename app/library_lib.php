<?php
declare(strict_types=1);
// ING Studio — Perpustakaan Gambar di SERVER (dulu di IndexedDB browser, jadi beda tiap browser/perangkat).
// Dimuat oleh public/api/library.php dan public/api/pool.php.
//
//  • File disimpan di storage/library/ (di luar public/), nama acak; kepemilikan dicatat di tabel library_images.
//  • Tiap gambar DIKOMPRES saat disimpan: sisi terpanjang dibatasi (bawaan 2048 px), lalu di-encode ulang ke WebP
//    (kualitas bawaan 80; transparansi tetap terjaga). Kalau GD tidak punya WebP → JPEG (atau PNG kalau ada transparansi).
//    Kalau hasil kompres ternyata lebih besar dari file asli (dan tidak diperkecil), file asli yang disimpan.
//  • Satu thumbnail kecil (480 px) ikut dibuat supaya grid Pustaka cepat dibuka.
//  • Kuota: ukuran file di disk (gambar + thumbnail) dihitung ke jatah Pustaka Media (quota_library_mb) milik akun itu.
// Pengaturan opsional di app/config.php: 'library_max_px' => 2048, 'library_quality' => 80.

const LIB_MAX_PIXELS   = 50000000;   // tolak gambar > 50 megapiksel (GD butuh ±4 byte/piksel di memori)
const LIB_MAX_UPLOAD   = 30 * 1048576;
const LIB_THUMB_PX     = 480;
const LIB_SOURCES      = ['gen', 'article', 'upload'];

function lib_dir(): string {
    $d = dirname(APP_DIR) . '/storage/library';
    if (!is_dir($d) && !mkdir($d, 0750, true) && !is_dir($d)) throw new RuntimeException('folder pustaka tidak bisa dibuat: ' . $d);
    return $d;
}

// Tabel dibuat otomatis sekali (definisinya juga ada di database/social.sql untuk instalasi yang user DB-nya tidak boleh CREATE).
function lib_ensure(): bool {
    static $ok = null; if ($ok !== null) return $ok;
    try {
        db()->exec('CREATE TABLE IF NOT EXISTS library_images (
            id         VARCHAR(32)  NOT NULL PRIMARY KEY,
            username   VARCHAR(64)  NOT NULL,
            client_id  VARCHAR(40)  NULL,
            file       VARCHAR(48)  NOT NULL,
            thumb      VARCHAR(48)  NOT NULL,
            mime       VARCHAR(16)  NOT NULL,
            bytes      INT UNSIGNED NOT NULL,
            orig_bytes INT UNSIGNED NOT NULL DEFAULT 0,
            width      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            height     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            prompt     TEXT         NOT NULL,
            source     VARCHAR(12)  NOT NULL DEFAULT \'gen\',
            created_at INT UNSIGNED NOT NULL,
            UNIQUE KEY uq_client (username, client_id),
            KEY idx_user (username, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        return $ok = true;
    } catch (Throwable $e) {
        Logger::error('lib_ensure: ' . $e->getMessage());
        return $ok = false;
    }
}

// ── Kompresi ───────────────────────────────────────────────────────────────

function lib_webp_ok(): bool { return function_exists('imagewebp'); }

// Apakah gambar punya piksel transparan? Cukup diambil sampel (grid ±64×64) supaya cepat.
function lib_has_alpha(GdImage $im): bool {
    $w = imagesx($im); $h = imagesy($im);
    $sx = max(1, intdiv($w, 64)); $sy = max(1, intdiv($h, 64));
    for ($y = 0; $y < $h; $y += $sy)
        for ($x = 0; $x < $w; $x += $sx)
            if (((imagecolorat($im, $x, $y) >> 24) & 0x7F) > 8) return true;
    return false;
}

function lib_blank(int $w, int $h, bool $alpha): GdImage {
    $c = imagecreatetruecolor($w, $h);
    if ($alpha) { imagealphablending($c, false); imagesavealpha($c, true); imagefill($c, 0, 0, (int)imagecolorallocatealpha($c, 0, 0, 0, 127)); }
    else        { imagefill($c, 0, 0, (int)imagecolorallocate($c, 255, 255, 255)); }
    return $c;
}

function lib_resize(GdImage $im, int $nw, int $nh, bool $alpha): GdImage {
    $dst = lib_blank($nw, $nh, $alpha);
    if (!$alpha) imagealphablending($dst, true);
    imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, imagesx($im), imagesy($im));
    return $dst;
}

// Encode ke string. Mengembalikan [data, mime, ext].
function lib_encode(GdImage $im, bool $alpha, int $quality): array {
    ob_start();
    if (lib_webp_ok()) {
        imagepalettetotruecolor($im);
        if ($alpha) { imagealphablending($im, false); imagesavealpha($im, true); }
        imagewebp($im, null, $quality);
        return [(string)ob_get_clean(), 'image/webp', 'webp'];
    }
    if ($alpha) { imagealphablending($im, false); imagesavealpha($im, true); imagepng($im, null, 9); return [(string)ob_get_clean(), 'image/png', 'png']; }
    imageinterlace($im, true);
    imagejpeg($im, null, min(95, $quality + 2));
    return [(string)ob_get_clean(), 'image/jpeg', 'jpg'];
}

/**
 * Kompres satu file gambar.
 * @return array{data:string,mime:string,ext:string,w:int,h:int,orig:int,thumb:string,thumb_ext:string}
 */
function lib_compress(string $tmp): array {
    $orig = (int)@filesize($tmp);
    if ($orig <= 0) throw new InvalidArgumentException('File gambar kosong.');
    if ($orig > LIB_MAX_UPLOAD) throw new InvalidArgumentException('Gambar terlalu besar (maks ' . intdiv(LIB_MAX_UPLOAD, 1048576) . ' MB).');
    $info = @getimagesize($tmp);
    $mime = $info['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) throw new InvalidArgumentException('Format gambar tidak didukung (' . ($mime ?: 'tidak dikenal') . '). Gunakan JPG, PNG, WebP, atau GIF.');
    if (($info[0] ?? 0) * ($info[1] ?? 0) > LIB_MAX_PIXELS) throw new InvalidArgumentException('Resolusi gambar terlalu besar (maks 50 megapiksel).');

    $cfg = $GLOBALS['cfg'] ?? [];
    $maxPx   = max(256, min(8192, (int)($cfg['library_max_px'] ?? 2048)));
    $quality = max(40, min(95, (int)($cfg['library_quality'] ?? 80)));

    @ini_set('memory_limit', '512M');
    $im = @imagecreatefromstring((string)file_get_contents($tmp));
    if (!$im) throw new InvalidArgumentException('File bukan gambar yang valid.');

    // Putar sesuai EXIF (foto dari kamera/HP) supaya tidak miring setelah metadata dibuang.
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $ex = @exif_read_data($tmp);
        $deg = [3 => 180, 6 => -90, 8 => 90][(int)($ex['Orientation'] ?? 1)] ?? 0;
        if ($deg && ($r = imagerotate($im, $deg, 0))) $im = $r;
    }
    $alpha = $mime !== 'image/jpeg' && lib_has_alpha($im);
    $w = imagesx($im); $h = imagesy($im);
    $resized = false;
    if (max($w, $h) > $maxPx) {
        $s = $maxPx / max($w, $h); $nw = max(1, (int)round($w * $s)); $nh = max(1, (int)round($h * $s));
        $im = lib_resize($im, $nw, $nh, $alpha); $w = $nw; $h = $nh; $resized = true;
    } elseif (!$alpha && $mime !== 'image/jpeg') {
        // PNG/GIF tanpa transparansi: ratakan ke latar putih agar JPEG/WebP lossy tidak menghasilkan tepi aneh
        $flat = lib_blank($w, $h, false); imagealphablending($flat, true); imagecopy($flat, $im, 0, 0, 0, 0, $w, $h); $im = $flat;
    }

    [$data, $outMime, $ext] = lib_encode($im, $alpha, $quality);
    // Hasil lebih besar dari aslinya & tidak diperkecil → simpan file asli (tidak boleh "kompres" malah membengkak).
    if (!$resized && !$alpha && strlen($data) >= $orig && in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        $data = (string)file_get_contents($tmp); $outMime = $mime; $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime];
    }

    $ts = LIB_THUMB_PX / max($w, $h);
    $th = $ts < 1 ? lib_resize($im, max(1, (int)round($w * $ts)), max(1, (int)round($h * $ts)), $alpha) : $im;
    [$tdata, , $text] = lib_encode($th, $alpha, 70);
    unset($im, $th);

    return ['data' => $data, 'mime' => $outMime, 'ext' => $ext, 'w' => $w, 'h' => $h, 'orig' => $orig, 'thumb' => $tdata, 'thumb_ext' => $text];
}

// ── Penyimpanan, kuota, daftar ─────────────────────────────────────────────

function lib_usage(string $username): int {
    if (!lib_ensure()) return 0;
    $st = db()->prepare('SELECT COALESCE(SUM(bytes),0) FROM library_images WHERE username=?');
    $st->execute([$username]);
    return (int)$st->fetchColumn();
}

function lib_item_json(array $r): array {
    return ['id' => $r['id'], 'prompt' => $r['prompt'], 'source' => $r['source'], 'createdAt' => (int)$r['created_at'] * 1000,
            'bytes' => (int)$r['bytes'], 'w' => (int)$r['width'], 'h' => (int)$r['height']];
}

function lib_list(string $username): array {
    if (!lib_ensure()) throw new RuntimeException('Tabel library_images tidak bisa dibuat. Jalankan database/social.sql.');
    $st = db()->prepare('SELECT * FROM library_images WHERE username=? ORDER BY created_at DESC, id DESC');
    $st->execute([$username]);
    return array_map('lib_item_json', $st->fetchAll(PDO::FETCH_ASSOC));
}

function lib_get(string $id, string $username): ?array {
    if (!preg_match('/^[a-f0-9]{24}$/', $id) || !lib_ensure()) return null;
    $st = db()->prepare('SELECT * FROM library_images WHERE id=? AND username=?');
    $st->execute([$id, $username]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Simpan satu gambar (dikompres). Kalau client_id sudah pernah masuk untuk akun ini, kembalikan yang sudah ada (migrasi aman diulang). */
function lib_save(string $tmp, string $username, string $prompt, string $source, ?string $clientId, ?int $createdAt): array {
    if (!lib_ensure()) throw new RuntimeException('Tabel library_images tidak bisa dibuat. Jalankan database/social.sql.');
    $db = db();
    if ($clientId !== null) {
        $st = $db->prepare('SELECT * FROM library_images WHERE username=? AND client_id=?');
        $st->execute([$username, $clientId]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) return ['item' => lib_item_json($r), 'created' => false, 'used' => lib_usage($username)];
    }
    $c = lib_compress($tmp);
    $total = strlen($c['data']) + strlen($c['thumb']);
    $quota = quota_limits()['library']; $used = lib_usage($username);
    if ($used + $total > $quota) throw new InvalidArgumentException(
        'Kuota Pustaka Media penuh: terpakai ' . pool_fmt_bytes($used) . ' dari ' . pool_fmt_bytes($quota)
        . ', gambar ini butuh ' . pool_fmt_bytes($total) . '. Hapus gambar lama untuk mengosongkan ruang.');

    $dir = lib_dir(); $id = bin2hex(random_bytes(12));
    $file = $id . '.' . $c['ext']; $thumb = $id . '_t.' . $c['thumb_ext'];
    if (file_put_contents("$dir/$file", $c['data']) === false || file_put_contents("$dir/$thumb", $c['thumb']) === false) {
        @unlink("$dir/$file"); @unlink("$dir/$thumb");
        throw new RuntimeException('gagal menyimpan gambar ke server');
    }
    $now = time();
    $ts = ($createdAt !== null && $createdAt > 946684800 && $createdAt <= $now + 86400) ? $createdAt : $now;
    $source = in_array($source, LIB_SOURCES, true) ? $source : 'gen';
    try {
        $db->prepare('INSERT INTO library_images (id, username, client_id, file, thumb, mime, bytes, orig_bytes, width, height, prompt, source, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute([$id, $username, $clientId, $file, $thumb, $c['mime'], $total, $c['orig'], $c['w'], $c['h'], mb_substr($prompt, 0, 4000), $source, $ts]);
    } catch (Throwable $e) {
        @unlink("$dir/$file"); @unlink("$dir/$thumb");
        throw $e;
    }
    $r = lib_get($id, $username);
    return ['item' => lib_item_json((array)$r), 'created' => true, 'used' => $used + $total, 'saved' => ['orig' => $c['orig'], 'now' => strlen($c['data'])]];
}

function lib_delete(array $ids, string $username): int {
    if (!lib_ensure()) return 0;
    $dir = lib_dir(); $n = 0;
    foreach (array_unique($ids) as $id) {
        $r = lib_get((string)$id, $username);
        if (!$r) continue;
        db()->prepare('DELETE FROM library_images WHERE id=? AND username=?')->execute([$r['id'], $username]);
        @unlink($dir . '/' . basename((string)$r['file'])); @unlink($dir . '/' . basename((string)$r['thumb']));
        $n++;
    }
    return $n;
}

/** Hapus seluruh gambar Pustaka milik satu akun (dipanggil saat akun dihapus). */
function lib_purge_user(string $username): int {
    if (!lib_ensure()) return 0;
    $st = db()->prepare('SELECT id FROM library_images WHERE username=?');
    $st->execute([$username]);
    return lib_delete($st->fetchAll(PDO::FETCH_COLUMN), $username);
}

function lib_serve(array $r, bool $thumb): void {
    $f = lib_dir() . '/' . basename((string)($thumb ? $r['thumb'] : $r['file']));
    if (!is_file($f)) { http_response_code(404); exit; }
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    $mime = ['webp' => 'image/webp', 'jpg' => 'image/jpeg', 'png' => 'image/png'][$ext] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($f));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=31536000, immutable');   // id acak & isi tidak pernah berubah
    readfile($f);
    exit;
}
