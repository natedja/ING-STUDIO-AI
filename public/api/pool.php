<?php
declare(strict_types=1);
// API Pool Media.  GET ?a=list[&type=image|carousel|video] | ?a=file&id=..[&i=..|&t=1]
//                  GET ?a=usage (pemakaian & kuota)
//                  POST ?a=save (multipart: key, caption, hashtags, media[], thumb) | ?a=caption | ?a=delete (JSON)
require __DIR__ . '/../../app/bootstrap.php';
require APP_DIR . '/social_lib.php';
require APP_DIR . '/library_lib.php';   // pemakaian Pustaka Media (gambar di server) untuk indikator header
$me = require_login(true);
$a = (string)($_GET['a'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && !csrf_ok()) json_out(['error' => 'Token tidak valid, muat ulang halaman.'], 419);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // di bawah hanya membaca sesi; jangan kunci saat streaming video

function pool_uploads(string $field): array {
    $f = $_FILES[$field] ?? null;
    if (!$f) return [];
    $out = [];
    foreach ((array)$f['error'] as $i => $e) {
        if ($e !== UPLOAD_ERR_OK) throw new InvalidArgumentException("Upload gagal (kode $e). Cek upload_max_filesize / post_max_size di PHP.");
        $out[] = ((array)$f['tmp_name'])[$i];
    }
    return $out;
}

try {
    if (!$post && $a === 'list') {
        $t = $_GET['type'] ?? null;
        json_out(['items' => pool_list(in_array($t, ['image', 'carousel', 'video'], true) ? $t : null, $me)]);
    }
    // Pemakaian penyimpanan milik pengguna yang login (untuk indikator di header): Media Pool dihitung server,
    // gambar Pustaka Media dihitung server (lib_usage), video sementara dihitung browser.
    if (!$post && $a === 'usage') json_out(pool_usage_info((string)$me['username']));
    if (!$post && $a === 'file') {
        $it = pool_item((int)($_GET['id'] ?? 0));
        $p = ($it && pool_can_access($me, $it, true)) ? pool_file((int)$it['id'], (int)($_GET['i'] ?? 0), isset($_GET['t'])) : null;
        if ($p === null) json_out(['error' => 'File tidak ditemukan'], 404);
        pool_serve($p);
        exit;
    }
    if ($post && $a === 'save') {
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && !$_POST && !$_FILES)
            json_out(['error' => 'Ukuran upload melebihi post_max_size PHP. Naikkan batasnya (PHP Settings di CloudPanel).'], 413);
        $thumb = pool_uploads('thumb');
        json_out(pool_save((string)($_POST['key'] ?? ''), (string)($_POST['caption'] ?? ''), (string)($_POST['hashtags'] ?? ''),
                           pool_uploads('media'), $thumb[0] ?? null, $me['username'], $me));
    }
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in)) $in = [];
    if ($post && $a === 'caption') {
        $id = (int)($in['id'] ?? 0);
        $it = pool_item($id);
        if (!$it || !pool_can_access($me, $it)) json_out(['error' => 'Item tidak ditemukan'], 404);
        pool_set_caption($id, (string)($in['caption'] ?? ''), (string)($in['hashtags'] ?? ''));
        json_out(['ok' => true]);
    }
    if ($post && $a === 'delete') {
        $it = pool_item((int)($in['id'] ?? 0));
        if ($it && !pool_can_access($me, $it)) json_out(['error' => 'Item tidak ditemukan'], 404);
        pool_delete((int)($in['id'] ?? 0), $me);
        json_out(['ok' => true]);
    }
    json_out(['error' => 'Aksi tidak dikenal'], 400);
} catch (InvalidArgumentException $e) {
    json_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    Logger::error('pool api: ' . $e->getMessage());
    // Administrator Utama melihat penyebab sebenarnya (mis. tabel pool_items belum dibuat / folder storage tidak bisa ditulis).
    json_out(['error' => ($me['role'] ?? '') === 'superadmin' ? 'Kesalahan server: ' . $e->getMessage() : 'Kesalahan server'], 500);
}
