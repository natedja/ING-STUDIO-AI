<?php
declare(strict_types=1);
// API Perpustakaan Gambar (tersimpan di server, terkompres, per akun).
//   GET  ?a=list                       → {items[], used, quota}
//   GET  ?a=file&id=..[&t=1]           → gambar (t=1: thumbnail)
//   POST ?a=save   (multipart: image, prompt, source, client_id?, created_at?) → {item, created, used, quota}
//   POST ?a=delete (JSON: {ids[]})     → {deleted, used, quota}
require __DIR__ . '/../../app/bootstrap.php';
require APP_DIR . '/social_lib.php';     // quota_limits(), pool_fmt_bytes()
require APP_DIR . '/library_lib.php';
$me = require_login(true);
$user = (string)$me['username'];
$a = (string)($_GET['a'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && !csrf_ok()) json_out(['error' => 'Token tidak valid, muat ulang halaman.'], 419);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // jangan mengunci sesi saat mengirim banyak gambar

try {
    if (!$post && $a === 'file') {
        $r = lib_get((string)($_GET['id'] ?? ''), $user);      // hanya pemilik; akun lain → 404
        if (!$r) json_out(['error' => 'Gambar tidak ditemukan'], 404);
        lib_serve($r, isset($_GET['t']));
    }
    if (!$post && $a === 'list') {
        json_out(['items' => lib_list($user), 'used' => lib_usage($user), 'quota' => quota_limits()['library']]);
    }
    if ($post && $a === 'save') {
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && !$_POST && !$_FILES)
            json_out(['error' => 'Ukuran upload melebihi post_max_size PHP. Naikkan batasnya (PHP Settings di CloudPanel).'], 413);
        $f = $_FILES['image'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK)
            throw new InvalidArgumentException('Upload gagal (kode ' . ($f['error'] ?? '-') . '). Cek upload_max_filesize / post_max_size di PHP.');
        $cid = (string)($_POST['client_id'] ?? '');
        $cid = preg_match('/^[A-Za-z0-9_-]{1,40}$/', $cid) ? $cid : null;
        $res = lib_save((string)$f['tmp_name'], $user, (string)($_POST['prompt'] ?? ''), (string)($_POST['source'] ?? 'gen'),
                        $cid, isset($_POST['created_at']) ? (int)((int)$_POST['created_at'] / 1000) : null);
        $res['quota'] = quota_limits()['library'];
        json_out($res);
    }
    if ($post && $a === 'delete') {
        $in = json_decode(file_get_contents('php://input') ?: '', true);
        $ids = is_array($in) && is_array($in['ids'] ?? null) ? array_slice(array_map('strval', $in['ids']), 0, 500) : [];
        json_out(['deleted' => lib_delete($ids, $user), 'used' => lib_usage($user), 'quota' => quota_limits()['library']]);
    }
    json_out(['error' => 'Aksi tidak dikenal'], 400);
} catch (InvalidArgumentException $e) {
    json_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    Logger::error('library.php: ' . $e->getMessage(), ['at' => basename($e->getFile()) . ':' . $e->getLine()]);
    json_out(['error' => 'Kesalahan server: ' . $e->getMessage()], 500);
}
