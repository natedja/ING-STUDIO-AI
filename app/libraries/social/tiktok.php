<?php
declare(strict_types=1);
// ING Studio — TikTok: Login Kit (OAuth v2), refresh token, publish Direct Post (video + foto/carousel) lewat PULL_FROM_URL.
// Dimuat oleh app/social_lib.php. Fungsi bersifat global (tanpa namespace) agar kompatibel dengan endpoint lama.

const SOCIAL_TIKTOK_AUTH   = 'https://www.tiktok.com/v2/auth/authorize/';
const SOCIAL_TIKTOK_API    = 'https://open.tiktokapis.com/v2';
const SOCIAL_TIKTOK_SCOPES = 'user.info.basic,video.publish';

function tiktok_enabled(): bool { $c = social_cfg(); return ($c['tiktok_client_key'] ?? '') !== '' && ($c['tiktok_client_secret'] ?? '') !== ''; }

// redirect_uri TikTok: harus PERSIS sama dengan yang didaftarkan di TikTok Developer Portal (Login Kit → Redirect URI).
// Bisa ditimpa lewat "redirect_uri" di config/platforms/tiktok.json.
function tiktok_redirect_uri(): string {
    $c = social_cfg(); $u = trim((string)($c['tiktok_redirect_uri'] ?? ''));
    return $u !== '' ? $u : rtrim((string)$c['base_url'], '/') . '/api/oauth.php';
}

// Satu pintu HTTP ke TikTok. Endpoint token mengembalikan {"error":"..."}; endpoint lain {"error":{"code":"ok"|...}}.
function tiktok_http(string $method, string $url, array $headers = [], ?string $body = null): array {
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    if ($raw === false) throw new RuntimeException('koneksi gagal: ' . curl_error($ch));
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) throw new RuntimeException("TikTok HTTP $code: " . substr((string)$raw, 0, 200));
    $err = $j['error'] ?? null;
    if (is_string($err) && $err !== '')
        throw new RuntimeException("TikTok HTTP $code: $err" . (is_string($j['error_description'] ?? null) ? ' — ' . $j['error_description'] : ''));
    if (is_array($err) && (string)($err['code'] ?? 'ok') !== 'ok')
        throw new RuntimeException("TikTok HTTP $code: " . (string)$err['code'] . (is_string($err['message'] ?? null) && $err['message'] !== '' ? ' — ' . $err['message'] : ''));
    if ($code >= 400) throw new RuntimeException("TikTok HTTP $code: " . substr((string)$raw, 0, 200));
    return $j;
}

function tiktok_token_request(array $form): array {
    $c = social_cfg();
    return tiktok_http('POST', SOCIAL_TIKTOK_API . '/oauth/token/', ['Content-Type: application/x-www-form-urlencoded', 'Cache-Control: no-cache'],
        http_build_query($form + ['client_key' => $c['tiktok_client_key'], 'client_secret' => $c['tiktok_client_secret']]));
}

function tiktok_creator_info(string $tok): array {
    return (array)(tiktok_http('POST', SOCIAL_TIKTOK_API . '/post/publish/creator_info/query/',
        ['Authorization: Bearer ' . $tok, 'Content-Type: application/json; charset=UTF-8'], '{}')['data'] ?? []);
}

// code → access token (24 jam) + refresh token → nama akun. Mengembalikan ['id','username','token','exp'];
// 'token' = JSON {"a":access,"r":refresh} yang dienkripsi oleh social_upsert_account (satu kolom token_enc).
function tiktok_login_exchange(string $code): array {
    if (!tiktok_enabled()) throw new RuntimeException('client_key / client_secret belum diisi di config/platforms/tiktok.json');
    try {
        $t = tiktok_token_request(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => tiktok_redirect_uri()]);
    } catch (RuntimeException $e) {
        throw new RuntimeException('[langkah 1: tukar code] ' . $e->getMessage() . ' [redirect_uri yang dikirim server: ' . tiktok_redirect_uri() . ']');
    }
    $a = (string)($t['access_token'] ?? ''); $r = (string)($t['refresh_token'] ?? ''); $oid = (string)($t['open_id'] ?? '');
    if ($a === '' || $r === '' || $oid === '') throw new RuntimeException('[langkah 1: tukar code] TikTok tidak mengembalikan access_token / refresh_token / open_id');
    if (!in_array('video.publish', explode(',', (string)($t['scope'] ?? '')), true))
        throw new RuntimeException('[langkah 1: tukar code] izin video.publish tidak diberikan — ulangi dan setujui semua izin, dan pastikan Content Posting API (Direct Post) aktif di app TikTok');
    try {
        $ci = tiktok_creator_info($a);
    } catch (RuntimeException $e) { throw new RuntimeException('[langkah 2: baca info kreator] ' . $e->getMessage()); }
    $u = (string)($ci['creator_username'] ?? ''); $n = (string)($ci['creator_nickname'] ?? '');
    return ['id' => $oid, 'username' => $u !== '' ? $u : ($n !== '' ? $n : $oid), 'token' => json_encode(['a' => $a, 'r' => $r]),
            'exp' => time() + (int)($t['expires_in'] ?? 86400)];
}

// Perpanjang token TikTok. Simpan pasangan baru segera (refresh token bisa berganti). Mengembalikan [access, exp].
function tiktok_refresh_account(int $accId, string $refresh): array {
    if ($refresh === '') throw new RuntimeException('refresh token TikTok tidak ada — hubungkan ulang akun TikTok di Akun Sosial');
    try {
        $t = tiktok_token_request(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
    } catch (RuntimeException $e) { throw new RuntimeException('gagal memperpanjang token TikTok (' . $e->getMessage() . ') — hubungkan ulang akun TikTok di Akun Sosial'); }
    $a = (string)($t['access_token'] ?? '');
    if ($a === '') throw new RuntimeException('TikTok tidak mengembalikan access_token baru');
    $exp = time() + (int)($t['expires_in'] ?? 86400);
    db()->prepare('UPDATE social_accounts SET token_enc=?, token_exp=? WHERE id=?')
        ->execute([enc(json_encode(['a' => $a, 'r' => (string)($t['refresh_token'] ?? $refresh)])), $exp, $accId]);
    return [$a, $exp];
}

// Access token yang masih berlaku (diperpanjang kalau sisa < 5 menit). $stored = hasil dec(token_enc).
function tiktok_token_for(int $accId, string $stored, int $exp): string {
    $t = json_decode($stored, true);
    if (!is_array($t) || (string)($t['a'] ?? '') === '') throw new RuntimeException('token TikTok tidak valid — hubungkan ulang akun TikTok di Akun Sosial');
    if ($exp - time() > 300) return (string)$t['a'];
    return tiktok_refresh_account($accId, (string)($t['r'] ?? ''))[0];
}

// TikTok menolak video dengan frame rate variabel / di luar 23–60 fps (frame_rate_check_failed), dan video hasil render studio
// (MediaRecorder Chrome) berframe rate variabel. Buat salinan sementara 30 fps tetap (H.264 + AAC) lewat ffmpeg; nama file
// cocok dengan pola api/media.php. Pemanggil menghapus salinannya setelah selesai.
function tiktok_cfr_copy(string $file): string {
    $bin = trim((string)@shell_exec('command -v ffmpeg 2>/dev/null'));
    if ($bin === '') throw new RuntimeException('ffmpeg belum terpasang di server (atau exec() dimatikan di PHP) — dibutuhkan untuk menormalkan frame rate video TikTok');
    $dir = social_media_dir(); $fn = bin2hex(random_bytes(12)) . '.mp4';
    exec(escapeshellarg($bin) . ' -y -v error -i ' . escapeshellarg("$dir/$file") . ' -vf fps=30 -c:v libx264 -preset veryfast -pix_fmt yuv420p -c:a aac -movflags +faststart '
         . escapeshellarg("$dir/$fn") . ' 2>&1', $out, $rc);
    if ($rc !== 0 || !is_file("$dir/$fn")) { @unlink("$dir/$fn"); throw new RuntimeException('ffmpeg gagal menormalkan video: ' . substr(implode(' ', $out), 0, 300)); }
    return $fn;
}

// Direct Post. Video → 1 file. Gambar / carousel → semua gambar (PNG diubah ke JPEG oleh api/media.php; TikTok hanya menerima JPEG/WebP).
// TikTok mengunduh media dari URL (harus domain/prefix yang sudah diverifikasi di portal), lalu ditunggu sampai PUBLISH_COMPLETE.
// Musik: kalau jadwalnya ditandai tt_music, post FOTO dikirim dengan auto_add_music=true — TikTok memasang musik rekomendasinya
// (lagu tidak bisa dipilih lewat API; pemilik akun bisa menggantinya di aplikasi TikTok). Hanya berlaku untuk DIRECT_POST foto, bukan video.
// Privasi: PUBLIC_TO_EVERYONE kalau ditawarkan TikTok; app yang belum lolos audit hanya ditawari SELF_ONLY (post jadi privat).
function tiktok_publish(string $tok, string $text, array $item): string {
    $dir = social_media_dir();
    $files = json_decode((string)$item['media'], true) ?: [];
    if (!$files) throw new RuntimeException('item pool tanpa media');
    foreach ($files as $f) if (!is_file("$dir/$f")) throw new RuntimeException('file media hilang');
    $h = ['Authorization: Bearer ' . $tok, 'Content-Type: application/json; charset=UTF-8'];

    $opts = (array)(tiktok_creator_info($tok)['privacy_level_options'] ?? []);
    $privacy = in_array('PUBLIC_TO_EVERYONE', $opts, true) ? 'PUBLIC_TO_EVERYONE' : (in_array('SELF_ONLY', $opts, true) ? 'SELF_ONLY' : (string)($opts[0] ?? ''));
    if ($privacy === '') throw new RuntimeException('TikTok tidak mengembalikan pilihan privasi untuk akun ini');
    $flags = ['privacy_level' => $privacy, 'brand_content_toggle' => false, 'brand_organic_toggle' => false];

    $tmp = null;
    if ($item['type'] === 'video') { $tmp = tiktok_cfr_copy($files[0]); $files[0] = $tmp; }
    try {
    if ($item['type'] === 'video') {
        $body = ['post_info' => ['title' => mb_substr($text, 0, 2200)] + $flags,
                 'source_info' => ['source' => 'PULL_FROM_URL', 'video_url' => social_media_url($files[0])]];
        $r = tiktok_http('POST', SOCIAL_TIKTOK_API . '/post/publish/video/init/', $h, json_encode($body, JSON_UNESCAPED_UNICODE));
    } else {
        $body = ['post_info' => ['title' => mb_substr(preg_replace('/\s+/u', ' ', trim($text)) ?? '', 0, 90), 'description' => mb_substr($text, 0, 4000)] + $flags
                                + (!empty($item['tt_music']) ? ['auto_add_music' => true] : []),
                 'source_info' => ['source' => 'PULL_FROM_URL', 'photo_cover_index' => 0,
                                   'photo_images' => array_map(fn(string $f): string => social_media_url($f, str_ends_with($f, '.png')), $files)],
                 'post_mode' => 'DIRECT_POST', 'media_type' => 'PHOTO'];
        $r = tiktok_http('POST', SOCIAL_TIKTOK_API . '/post/publish/content/init/', $h, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    $pid = (string)($r['data']['publish_id'] ?? '');
    if ($pid === '') throw new RuntimeException('TikTok tidak mengembalikan publish_id');

    $deadline = time() + ($item['type'] === 'video' ? 300 : 120);
    do {
        sleep(5);
        $s = (array)(tiktok_http('POST', SOCIAL_TIKTOK_API . '/post/publish/status/fetch/', $h, json_encode(['publish_id' => $pid]))['data'] ?? []);
        $st = (string)($s['status'] ?? '');
        if ($st === 'PUBLISH_COMPLETE') return $pid;
        if ($st === 'FAILED') throw new RuntimeException('TikTok gagal memproses media (' . (string)($s['fail_reason'] ?? 'tanpa alasan') . ')');
    } while (time() < $deadline);
    throw new RuntimeException("TikTok belum selesai memproses (publish_id $pid) — cek dulu di aplikasi TikTok sebelum menjadwalkan ulang, supaya tidak dobel");
    } finally { if ($tmp !== null) @unlink("$dir/$tmp"); }
}
