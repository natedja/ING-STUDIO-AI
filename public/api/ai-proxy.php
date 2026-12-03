<?php
declare(strict_types=1);
// Proxy layanan AI: API key tetap di server, browser tidak perlu (dan tidak bisa) memanggil layanan langsung (CORS).
// Pemilih layanan: ?svc=did (bawaan). Saat ini hanya D-ID yang diproksikan; layanan lain (OpenAI, Google TTS, ElevenLabs, ...)
// masih dipanggil langsung dari browser — menambahkannya ke sini adalah tahap keamanan berikutnya (lihat dokumentasi).
// Alur D-ID dari browser: image -> audio -> talk -> status (polling) -> video
require __DIR__ . '/../../app/bootstrap.php';
$me = require_login(true);
if (!csrf_ok()) json_out(['error' => 'Token tidak valid, muat ulang halaman.'], 419);
$svc = (string)($_GET['svc'] ?? 'did');
if ($svc !== 'did') json_out(['error' => 'Layanan "' . substr(preg_replace('/[^A-Za-z0-9_.-]/', '', $svc), 0, 30) . '" belum diproksikan server.'], 501);

$cfg = load_api_cfg();
$key = trim((string)($cfg['a1_key_did'] ?? ''));
session_write_close(); // jangan mengunci sesi selama menunggu D-ID
if ($key === '') json_out(['error' => 'API key D-ID belum diisi. Administrator Utama: buka ⚙ API Config → D-ID.'], 400);

const DID_BASE = 'https://api.d-id.com';
$a = (string)($_GET['a'] ?? '');

/** Panggilan ke D-ID. $body: string JSON / array multipart / null. Mengembalikan [kode, array hasil]. */
function did(string $method, string $path, string $key, $body = null, bool $json = true, int $timeout = 60): array {
    $ch = curl_init(DID_BASE . $path);
    $h = ['Authorization: Basic ' . $key, 'Accept: application/json'];
    if ($json && $body !== null) $h[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) json_out(['error' => 'Tidak bisa menghubungi D-ID: ' . $err], 502);
    $j = json_decode((string)$raw, true);
    return [$code, is_array($j) ? $j : []];
}
function did_fail(int $code, array $j): never {
    $msg = $j['description'] ?? $j['message'] ?? $j['error'] ?? ('HTTP ' . $code);
    if (is_array($msg)) $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
    if ($code === 401 || $code === 403) $msg = 'API key D-ID ditolak (' . $msg . ')';
    if ($code === 402) $msg = 'Kredit D-ID habis (' . $msg . ')';
    $out = $code === 401 ? 403 : $code; // 401 dipakai browser untuk 'sesi berakhir', jangan tertukar
    json_out(['error' => 'D-ID: ' . $msg], $out >= 400 && $out < 600 ? $out : 502);
}
/** Simpan body mentah request ke file sementara, validasi tipe, lalu unggah multipart. */
function upload_raw(string $field, array $okTypes, string $path, string $key, int $maxBytes): array {
    $tmp = tempnam(sys_get_temp_dir(), 'did');
    $in = fopen('php://input', 'rb'); $out = fopen($tmp, 'wb'); $n = 0;
    while (!feof($in)) { $buf = fread($in, 65536); if ($buf === false) break; $n += strlen($buf); if ($n > $maxBytes) { fclose($in); fclose($out); @unlink($tmp); json_out(['error' => 'File terlalu besar.'], 413); } fwrite($out, $buf); }
    fclose($in); fclose($out);
    if ($n < 100) { @unlink($tmp); json_out(['error' => 'File kosong.'], 400); }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
    if (!isset($okTypes[$mime])) { @unlink($tmp); json_out(['error' => 'Tipe file tidak didukung: ' . $mime], 415); }
    $file = new CURLFile($tmp, $mime, $field . '.' . $okTypes[$mime]);
    [$code, $j] = did('POST', $path, $key, [$field => $file], false, 120);
    @unlink($tmp);
    if ($code >= 300 || empty($j['url'])) did_fail($code, $j);
    return $j;
}

if ($a === 'credits' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    [$code, $j] = did('GET', '/credits', $key);
    if ($code >= 300) did_fail($code, $j);
    json_out(['remaining' => $j['remaining'] ?? null, 'total' => $j['total'] ?? null]);
}

if ($a === 'image' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $j = upload_raw('image', ['image/jpeg' => 'jpg', 'image/png' => 'png'], '/images', $key, 10 * 1048576);
    json_out(['url' => $j['url'], 'id' => $j['id'] ?? null]);
}

if ($a === 'audio' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $j = upload_raw('audio', ['audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'video/mp4' => 'm4a', 'audio/webm' => 'webm'], '/audios', $key, 40 * 1048576);
    json_out(['url' => $j['url'], 'id' => $j['id'] ?? null, 'duration' => $j['duration'] ?? null]);
}

if ($a === 'talk' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    $src = (string)($in['source_url'] ?? ''); $aud = (string)($in['audio_url'] ?? '');
    if ($src === '' || $aud === '') json_out(['error' => 'source_url dan audio_url wajib.'], 400);
    $payload = ['source_url' => $src, 'script' => ['type' => 'audio', 'audio_url' => $aud], 'config' => ['stitch' => true, 'result_format' => 'mp4']];
    [$code, $j] = did('POST', '/talks', $key, json_encode($payload));
    if ($code >= 300 || empty($j['id'])) did_fail($code, $j);
    json_out(['id' => $j['id']]);
}

$id = (string)($_GET['id'] ?? '');
if (in_array($a, ['status', 'video'], true)) {
    if (!preg_match('/^tlk_[A-Za-z0-9_-]{5,80}$/', $id)) json_out(['error' => 'ID tidak valid.'], 400);
    [$code, $j] = did('GET', '/talks/' . $id, $key);
    if ($code >= 300) did_fail($code, $j);
    $st = (string)($j['status'] ?? '');
    if ($a === 'status') {
        $err = null;
        if ($st === 'error' || $st === 'rejected') {
            $e = $j['error'] ?? [];
            $err = is_array($e) ? ($e['description'] ?? $e['kind'] ?? json_encode($e, JSON_UNESCAPED_UNICODE)) : (string)$e;
            if ($err === '' || $err === null) $err = $st === 'rejected' ? 'Foto/audio ditolak moderasi D-ID.' : 'Gagal diproses.';
        }
        json_out(['status' => $st, 'error' => $err, 'duration' => $j['duration'] ?? null]);
    }
    $url = (string)($j['result_url'] ?? '');
    if ($st !== 'done' || !preg_match('#^https://[A-Za-z0-9.-]+\.amazonaws\.com/#', $url)) json_out(['error' => 'Video belum siap.'], 409);
    // alirkan video ke browser (hindari masalah CORS pada tautan S3)
    header('Content-Type: video/mp4'); header('Cache-Control: no-store');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_TIMEOUT => 300, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_WRITEFUNCTION => function ($c, $d) { echo $d; return strlen($d); }]);
    curl_exec($ch); curl_close($ch);
    exit;
}

json_out(['error' => 'Aksi tidak dikenal.'], 400);
