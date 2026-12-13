<?php
declare(strict_types=1);
// ING Studio — pintu masuk generik endpoint per platform (public/api/social/<platform>.php).
//   GET  ?a=status      status platform: kredensial terisi? jumlah akun & jadwal menunggu (tanpa rahasia)
//   GET  ?a=accounts    akun terhubung milik platform ini
//   POST ?a=publish     kirim SATU jadwal sekarang ({"id":N}); ditolak kalau jadwal itu milik platform lain
//   *    ?a=webhook     dipanggil server platform (tanpa login): verifikasi + tanda tangan, hanya MENCATAT ke log
// Platform bertanda live=false baru kerangka: publish belum didukung server (saat ini semua platform sudah live).

const SOCIAL_PLATFORMS = [
    'facebook'  => ['label' => 'Facebook',     'db' => 'facebook',  'live' => true,
                    'ids' => ['meta_app_id'], 'secrets' => ['meta_app_secret'], 'verify' => 'fb_webhook_token',
                    'hook' => 'social_facebook_pages_api'],
    'instagram' => ['label' => 'Instagram',    'db' => 'instagram', 'live' => true,
                    'ids' => ['ig_app_id', 'meta_app_id'], 'secrets' => ['ig_app_secret', 'meta_app_secret'], 'verify' => 'ig_webhook_token'],
    'threads'   => ['label' => 'Threads',      'db' => 'threads',   'live' => true,
                    'ids' => ['threads_app_id'], 'secrets' => ['threads_app_secret'], 'verify' => 'threads_webhook_token'],
    'twitter'   => ['label' => 'X (Twitter)',  'db' => 'x',         'live' => true,
                    'ids' => ['x_api_key', 'x_client_id'], 'secrets' => [], 'verify' => ''],
    'tiktok'    => ['label' => 'TikTok',       'db' => 'tiktok',    'live' => true,
                    'ids' => ['tiktok_client_key'], 'secrets' => [], 'verify' => ''],
    'youtube'   => ['label' => 'YouTube',      'db' => 'youtube',   'live' => true,
                    'ids' => ['yt_client_id'], 'secrets' => [], 'verify' => ''],
];

function social_platform_endpoint(string $key): never
{
    $def = SOCIAL_PLATFORMS[$key] ?? null;
    if (!$def) json_out(['error' => 'Platform tidak dikenal'], 404);
    $a = (string)($_GET['a'] ?? 'status');

    if ($a === 'webhook') social_webhook($key, $def);

    $me   = require_login(true);
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    if ($post && !csrf_ok()) json_out(['error' => 'Token tidak valid, muat ulang halaman.'], 419);

    $c = social_cfg();
    $configured = false;
    foreach ($def['ids'] as $k) if (trim((string)($c[$k] ?? '')) !== '') { $configured = true; break; }

    if (empty($def['live'])) {
        if (!$post && $a === 'status') json_out(['platform' => $key, 'label' => $def['label'], 'live' => false, 'configured' => $configured,
                                                 'message' => $def['label'] . ' belum didukung server (publish belum tersedia).']);
        json_out(['error' => $def['label'] . ' belum didukung server (publish belum tersedia).'], 501);
    }

    $db = db();
    try {
        if (!$post && $a === 'status') {
            [$scope, $sp] = social_scope($me, 'a');   // hitungan hanya untuk akun milik sendiri (Administrator Utama: semua)
            $n = $db->prepare("SELECT COUNT(*) FROM social_accounts a WHERE a.platform = ? AND $scope");
            $n->execute(array_merge([$def['db']], $sp));
            $p = $db->prepare("SELECT COUNT(*) FROM scheduled_posts p JOIN social_accounts a ON a.id = p.account_id WHERE a.platform = ? AND p.status = 'pending' AND $scope");
            $p->execute(array_merge([$def['db']], $sp));
            json_out(['platform' => $key, 'label' => $def['label'], 'live' => true, 'configured' => $configured,
                      'accounts' => (int)$n->fetchColumn(), 'pending' => (int)$p->fetchColumn(),
                      'webhook' => trim((string)($c[$def['verify']] ?? '')) !== '']);
        }
        if (!$post && $a === 'accounts') {
            [$scope, $sp] = social_scope($me, 'a');
            $st = $db->prepare("SELECT a.id, a.name, a.connected_by, a.created_at FROM social_accounts a WHERE a.platform = ? AND $scope ORDER BY a.name");
            $st->execute(array_merge([$def['db']], $sp));
            json_out(['accounts' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        }
        $in = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($in)) $in = [];
        if ($post && $a === 'publish') {
            $id = (int)($in['id'] ?? 0);
            if (!social_can_use_post($me, $id)) json_out(['error' => 'Jadwal tidak ditemukan'], 404);
            $st = $db->prepare('SELECT a.platform FROM scheduled_posts p JOIN social_accounts a ON a.id = p.account_id WHERE p.id = ?');
            $st->execute([$id]);
            $plat = $st->fetchColumn();
            if ($plat === false) json_out(['error' => 'Jadwal tidak ditemukan'], 404);
            if ((string)$plat !== $def['db']) json_out(['error' => 'Jadwal ini untuk ' . $plat . ', bukan ' . $def['label'] . '.'], 400);
            json_out(social_publish_post($id));
        }
        if (!empty($def['hook']) && function_exists($def['hook'])) ($def['hook'])($a, $post, $in, $me, $db);
        json_out(['error' => 'Aksi tidak dikenal'], 400);
    } catch (InvalidArgumentException $e) {
        json_out(['error' => $e->getMessage()], 400);
    } catch (Throwable $e) {
        Logger::error("social/$key api: " . $e->getMessage());
        json_out(['error' => 'Kesalahan server'], 500);
    }
}

// Webhook Meta (Facebook / Instagram / Threads). Tidak mengubah data apa pun — hanya memverifikasi dan mencatat ke log.
// Aktif hanya kalau webhook_verify_token diisi di config/platforms/<platform>.json. Daftarkan URL-nya di dashboard Meta:
//   https://DOMAIN/api/social/<platform>.php?a=webhook
function social_webhook(string $key, array $def): never
{
    if (session_status() === PHP_SESSION_ACTIVE) session_abort();   // pemanggilnya server platform, bukan browser: jangan buat sesi
    header_remove('Set-Cookie');
    header('Content-Type: text/plain; charset=utf-8');
    if (empty($def['live']) || $def['verify'] === '') { http_response_code(404); exit; }
    $c = social_cfg();
    $token = trim((string)($c[$def['verify']] ?? ''));
    if ($token === '') { http_response_code(503); exit('Webhook belum dikonfigurasi (webhook_verify_token kosong).'); }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        // PHP mengubah titik pada nama parameter menjadi garis bawah: hub.mode → hub_mode
        $mode = (string)($_GET['hub_mode'] ?? ''); $vt = (string)($_GET['hub_verify_token'] ?? ''); $ch = (string)($_GET['hub_challenge'] ?? '');
        if ($mode === 'subscribe' && $vt !== '' && hash_equals($token, $vt)) { echo preg_replace('/[^A-Za-z0-9_-]/', '', $ch); exit; }
        Logger::warning("webhook $key: verifikasi ditolak");
        http_response_code(403); exit('Verifikasi gagal.');
    }
    if ($method === 'POST') {
        $body = (string)file_get_contents('php://input', false, null, 0, 1048577);
        if (strlen($body) > 1048576) { http_response_code(413); exit; }
        $sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
        $ok = false;
        foreach ($def['secrets'] as $sk) {
            $sec = (string)($c[$sk] ?? '');
            if ($sec !== '' && hash_equals('sha256=' . hash_hmac('sha256', $body, $sec), $sig)) { $ok = true; break; }
        }
        if (!$ok) { Logger::warning("webhook $key: tanda tangan tidak valid"); http_response_code(403); exit('Tanda tangan tidak valid.'); }
        $j = json_decode($body, true);
        Logger::info("webhook $key diterima", ['object' => is_array($j) ? (string)($j['object'] ?? '') : '', 'bytes' => strlen($body)]);
        echo 'EVENT_RECEIVED'; exit;
    }
    http_response_code(405); exit;
}
