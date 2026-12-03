<?php
declare(strict_types=1);
// Kotak masuk ringkasan dari aplikasi lain (Analisaas → tombol "Send proses").
// Dipanggil SERVER ke SERVER, bukan dari browser: tanpa sesi login, dijaga header X-Inbox-Token
// (harus sama dengan 'inbox_token' di app/config.php). Kosong / < 32 karakter = fitur mati.
//   GET  ?a=ping     → {ok:true}                      (uji koneksi dari Analisaas)
//   POST ?a=receive  → {ok:true, id, url}             (JSON: title, summary, provinces[], category, sentiment, score, sources[])
require __DIR__ . '/../../app/bootstrap.php';

$token = trim((string)($GLOBALS['cfg']['inbox_token'] ?? ''));
if (strlen($token) < 32) json_out(['error' => 'Fitur kotak masuk belum diaktifkan (isi inbox_token di app/config.php, minimal 32 karakter).'], 503);

$sent = (string)($_SERVER['HTTP_X_INBOX_TOKEN'] ?? '');
if (!hash_equals($token, $sent)) {
    Logger::warning('inbox: token ditolak', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '-']);
    usleep(500000);
    json_out(['error' => 'Token ditolak.'], 401);
}

$a = (string)($_GET['a'] ?? '');
$m = $_SERVER['REQUEST_METHOD'];

if ($a === 'ping' && $m === 'GET') json_out(['ok' => true]);

if ($a === 'receive' && $m === 'POST') {
    $raw = (string)file_get_contents('php://input', false, null, 0, Inbox::MAX_BODY + 1);
    if (strlen($raw) > Inbox::MAX_BODY) json_out(['error' => 'Kiriman terlalu besar.'], 413);
    $in = json_decode($raw, true);
    if (!is_array($in)) json_out(['error' => 'Isi kiriman bukan JSON yang valid.'], 400);
    $clean = Inbox::clean($in);
    if (is_string($clean)) json_out(['error' => $clean], 422);
    try { $id = Inbox::store($clean); }
    catch (Throwable $e) { Logger::error('inbox: gagal menyimpan: ' . $e->getMessage()); json_out(['error' => 'Gagal menyimpan kiriman di server ING Studio.'], 500); }
    Logger::audit('inbox.terima', ['id' => substr($id, 0, 8), 'issue' => $clean['issue_id'], 'judul' => mb_substr($clean['title'], 0, 60)], 'analisaas');

    $base = rtrim((string)($GLOBALS['cfg']['base_url'] ?? ''), '/');
    if ($base === '' || str_contains($base, 'DOMAIN-KAMU')) $base = (Security::isHttps() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    json_out(['ok' => true, 'id' => $id, 'url' => $base . '/index.php?inbox=' . $id]);
}

json_out(['error' => 'Permintaan tidak dikenal.'], 404);
