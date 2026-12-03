<?php
declare(strict_types=1);
// Tautan media PUBLIK bertanda tangan (HMAC) + kedaluwarsa, hanya untuk diunduh server Meta saat publish ke Instagram.
// Tanpa login (Meta tidak punya sesi). Tanpa tanda tangan yang sah / sudah lewat waktu → 403. Nama file acak 24 hex.
require __DIR__ . '/../../app/bootstrap.php';
require APP_DIR . '/social_lib.php';
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$f = (string)($_GET['f'] ?? '');
$e = (int)($_GET['e'] ?? 0);
$j = (int)($_GET['j'] ?? 0) === 1 ? 1 : 0;      // 1 = ubah PNG ke JPEG (Instagram hanya menerima JPEG)
$s = (string)($_GET['s'] ?? '');
if (!preg_match('/^[a-f0-9]{24}\.(jpg|png|mp4|mov)$/', $f) || $e < time() || !hash_equals(social_media_sig($f, $e, $j), $s)) {
    http_response_code(403); exit('Tautan tidak valid atau sudah kedaluwarsa.');
}
$path = social_media_dir() . '/' . $f;
if (!is_file($path)) { http_response_code(404); exit; }

if ($j === 1 && str_ends_with($f, '.png')) {
    if (!function_exists('imagecreatefrompng')) { http_response_code(500); exit('Ekstensi PHP GD belum aktif.'); }
    $im = @imagecreatefrompng($path);
    if (!$im) { http_response_code(500); exit; }
    $w = imagesx($im); $h = imagesy($im);
    $bg = imagecreatetruecolor($w, $h);
    imagefill($bg, 0, 0, (int)imagecolorallocate($bg, 255, 255, 255));   // transparan → putih
    imagecopy($bg, $im, 0, 0, 0, 0, $w, $h);
    header('Content-Type: image/jpeg');
    header('Cache-Control: private, max-age=600');
    imagejpeg($bg, null, 92);
    exit;
}
pool_serve($path);
