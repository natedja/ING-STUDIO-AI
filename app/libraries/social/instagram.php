<?php
declare(strict_types=1);
// ING Studio — Instagram: Login Instagram (tanpa Facebook Page), perpanjangan token, publish.
// Dimuat oleh app/social_lib.php. Fungsi bersifat global (tanpa namespace) agar kompatibel dengan endpoint lama.

const SOCIAL_IG_MAX   = 2200;   // batas caption Instagram

const SOCIAL_IG_TAGS  = 30;     // batas hashtag per post Instagram

// Tukar code → token pendek → token panjang (60 hari) → profil akun. Akun harus Professional (Business/Creator).
// Mengembalikan ['id','username','token','exp']. Melempar RuntimeException kode 1001 kalau akunnya bukan Professional.
// redirect_uri Login Instagram: HARUS identik (karakter per karakter) di dialog, penukaran code, dan daftar "OAuth redirect URIs" di Meta.
// Tanpa query string (Instagram lebih ketat dari Facebook). Bisa ditimpa lewat "redirect_uri" di config/platforms/instagram.json.
function ig_redirect_uri(): string {
    $c = social_cfg();
    $u = trim((string)($c['ig_redirect_uri'] ?? ''));
    return $u !== '' ? $u : rtrim((string)$c['base_url'], '/') . '/api/oauth.php';
}

function ig_login_exchange(string $code): array {
    $c = social_cfg();
    if (($c['ig_app_id'] ?? '') === '' || ($c['ig_app_secret'] ?? '') === '') throw new RuntimeException('app_id / app_secret belum diisi di config/platforms/instagram.json');
    $code = preg_replace('/#_$/', '', trim($code));
    try {
        $short = social_http('POST', $c['ig_token_url'], [
            'client_id' => $c['ig_app_id'], 'client_secret' => $c['ig_app_secret'], 'grant_type' => 'authorization_code',
            'redirect_uri' => ig_redirect_uri(), 'code' => $code]);
    } catch (RuntimeException $e) {   // sertakan URI yang dikirim supaya mudah dibandingkan dengan yang terdaftar di Meta
        throw new RuntimeException($e->getMessage() . ' [redirect_uri yang dikirim server: ' . ig_redirect_uri() . ']');
    }
    if (isset($short['data'][0]) && is_array($short['data'][0])) $short = $short['data'][0];     // beberapa versi API membungkus hasilnya
    $stTok = (string)($short['access_token'] ?? '');
    if ($stTok === '') throw new RuntimeException('[langkah 1: tukar code] Instagram tidak mengembalikan access_token');
    // Tiap langkah diberi label supaya pesan error menyebut langkah mana yang ditolak Instagram.
    // Profil dibaca LEBIH DULU memakai token pendek: jenis akun (Professional atau bukan) ketahuan sebelum tukar token panjang.
    $prof = null; $perr = [];
    $uid0 = (string)($short['user_id'] ?? '');
    $nodes = [$c['ig_graph_base'] . '/me', 'https://graph.instagram.com/me'];
    if ($uid0 !== '') $nodes[] = $c['ig_graph_base'] . '/' . rawurlencode($uid0);        // baca lewat id akun langsung
    foreach ($nodes as $node) {
        foreach (['user_id,username,name,account_type', 'user_id,username', 'id,username'] as $fields) {   // cadangan kalau ada field yang ditolak
            try { $prof = social_http('GET', $node, ['fields' => $fields, 'access_token' => $stTok]); break 2; }
            catch (RuntimeException $e) { $perr[substr($e->getMessage(), 0, 120)] = ($perr[substr($e->getMessage(), 0, 120)] ?? 0) + 1; }
        }
    }
    if ($prof === null) {
        $det = implode(' | ', array_map(fn($m, $n) => "$m (×$n)", array_keys($perr), $perr));
        throw new RuntimeException('[langkah 2: baca profil] Instagram menolak membaca akun ini walau login & izin berhasil. Biasanya karena akunnya '
            . 'belum Professional (Business/Creator), atau belum jadi Instagram Tester di app (mode Development) / undangan tester belum diterima. '
            . 'Detail: ' . $det . ' (user_id=' . ($uid0 !== '' ? $uid0 : '?') . ', izin=' . json_encode($short['permissions'] ?? '?') . ')');
    }
    $type = strtoupper((string)($prof['account_type'] ?? ''));
    if ($type !== '' && !in_array($type, ['BUSINESS', 'MEDIA_CREATOR'], true))
        throw new RuntimeException('akun Instagram bukan Professional (' . $type . ')', 1001);
    $long = null; $lerr = [];
    foreach (['https://graph.instagram.com/access_token', $c['ig_graph_base'] . '/access_token'] as $u) {   // coba tanpa & dengan versi API
        try { $long = social_http('GET', $u, ['grant_type' => 'ig_exchange_token', 'client_secret' => $c['ig_app_secret'], 'access_token' => $stTok]); break; }
        catch (RuntimeException $e) { $lerr[] = $e->getMessage(); }
    }
    if ($long === null) throw new RuntimeException('[langkah 3: token panjang] ' . implode(' | ', array_unique($lerr))
        . ' (akun: @' . (string)($prof['username'] ?? '?') . ', tipe=' . ($type !== '' ? $type : 'tidak dilaporkan')
        . ', user_id=' . (string)($short['user_id'] ?? '?') . ', izin=' . json_encode($short['permissions'] ?? '?') . ')');
    $tok = (string)($long['access_token'] ?? $stTok);
    $exp = time() + (int)($long['expires_in'] ?? 5184000);
    $id = (string)($prof['user_id'] ?? $short['user_id'] ?? $prof['id'] ?? '');
    if ($id === '') throw new RuntimeException('Instagram tidak mengembalikan id akun');
    $uname = (string)($prof['username'] ?? '');
    return ['id' => $id, 'username' => $uname !== '' ? $uname : $id, 'token' => $tok, 'exp' => $exp];
}

// Perpanjang token Login Instagram (berlaku 60 hari; boleh diperpanjang setelah ≥ 24 jam dan sebelum kedaluwarsa).
function ig_refresh_account(int $accId, string $token): array {
    $r = social_http('GET', 'https://graph.instagram.com/refresh_access_token', ['grant_type' => 'ig_refresh_token', 'access_token' => $token]);
    $new = (string)($r['access_token'] ?? '');
    if ($new === '') throw new RuntimeException('Instagram tidak mengembalikan token baru');
    $exp = time() + (int)($r['expires_in'] ?? 5184000);
    db()->prepare('UPDATE social_accounts SET token_enc=?, token_exp=? WHERE id=?')->execute([enc($new), $exp, $accId]);
    return [$new, $exp];
}

// Dipanggil cron: perpanjang semua token Login Instagram yang tinggal < $withinDays hari. Mengembalikan jumlah yang diperpanjang.
function social_refresh_ig_tokens(int $withinDays = 15): int {
    if (!social_ensure_cols()) return 0;
    $st = db()->prepare("SELECT id, token_enc FROM social_accounts WHERE api='igl' AND token_exp IS NOT NULL AND token_exp > ? AND token_exp < ?");
    $st->execute([time(), time() + $withinDays * 86400]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        try {
            $t = dec((string)$r['token_enc']);
            if ($t !== null && trim((string)$t) !== '') { ig_refresh_account((int)$r['id'], (string)$t); $n++; }
        } catch (Throwable $e) { Logger::error('ig refresh #' . $r['id'] . ': ' . $e->getMessage()); }
    }
    return $n;
}

// Tunggu container selesai diproses Instagram (wajib untuk video; gambar biasanya langsung FINISHED).
function ig_wait(string $creationId, string $token, int $timeoutSec = 240, ?string $base = null): void {
    $g = $base ?? social_cfg()['graph_base']; $deadline = time() + $timeoutSec;
    do {
        $r = social_http('GET', "$g/$creationId", ['fields' => 'status_code,status', 'access_token' => $token]);
        $sc = (string)($r['status_code'] ?? '');
        if ($sc === 'FINISHED') return;
        if ($sc === 'ERROR' || $sc === 'EXPIRED') throw new RuntimeException('Instagram gagal memproses media (' . $sc . ((string)($r['status'] ?? '') !== '' ? ': ' . $r['status'] : '') . ')');
        sleep(4);
    } while (time() < $deadline);
    throw new RuntimeException('Instagram belum selesai memproses media (waktu habis); coba jadwalkan ulang');
}

// Video → Reels. 1 gambar → foto. Carousel (2–10 gambar) → tiap gambar jadi item, lalu satu container CAROUSEL. Mengembalikan id media.
// $base: null = Graph Facebook (token Page); isi ig_graph_base untuk akun Login Instagram.
function ig_publish(string $igId, string $token, string $caption, array $item, ?string $base = null): string {
    $g = $base ?? social_cfg()['graph_base']; $dir = social_media_dir();
    $files = json_decode((string)$item['media'], true) ?: [];
    if (!$files) throw new RuntimeException('item pool tanpa media');
    foreach ($files as $f) if (!is_file("$dir/$f")) throw new RuntimeException('file media hilang');
    $isPng = fn(string $f): bool => str_ends_with($f, '.png');

    if ($item['type'] === 'video') {
        $c = social_http('POST', "$g/$igId/media", ['media_type' => 'REELS', 'video_url' => social_media_url($files[0]), 'caption' => $caption, 'access_token' => $token]);
    } elseif (count($files) === 1) {
        $c = social_http('POST', "$g/$igId/media", ['image_url' => social_media_url($files[0], $isPng($files[0])), 'caption' => $caption, 'access_token' => $token]);
    } else {
        $kids = [];
        foreach ($files as $f) {
            $k = social_http('POST', "$g/$igId/media", ['image_url' => social_media_url($f, $isPng($f)), 'is_carousel_item' => 'true', 'access_token' => $token]);
            $kids[] = (string)$k['id'];
        }
        foreach ($kids as $k) ig_wait($k, $token, 60, $base);
        $c = social_http('POST', "$g/$igId/media", ['media_type' => 'CAROUSEL', 'children' => implode(',', $kids), 'caption' => $caption, 'access_token' => $token]);
    }
    $cid = (string)($c['id'] ?? '');
    if ($cid === '') throw new RuntimeException('Instagram tidak mengembalikan id container');
    ig_wait($cid, $token, $item['type'] === 'video' ? 240 : 60, $base);
    $r = social_http('POST', "$g/$igId/media_publish", ['creation_id' => $cid, 'access_token' => $token]);
    return (string)($r['id'] ?? '');
}
