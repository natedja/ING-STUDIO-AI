<?php
declare(strict_types=1);
// ING Studio — X (Twitter): caption 280 karakter, Login X (OAuth 2.0 PKCE), refresh token, upload media, publish (teks + gambar / video).
// Dimuat oleh app/social_lib.php. Fungsi bersifat global (tanpa namespace) agar kompatibel dengan endpoint lama.

const SOCIAL_X_MAX    = 280;
const SOCIAL_X_AUTH   = 'https://x.com/i/oauth2/authorize';
const SOCIAL_X_API    = 'https://api.x.com/2';
const SOCIAL_X_SCOPES = 'tweet.read tweet.write users.read media.write offline.access';
const SOCIAL_X_IMAGES = 4;                 // batas X: 4 gambar per post
const SOCIAL_X_CHUNK  = 4 * 1024 * 1024;   // ukuran potongan upload (batas X 5 MB)

// Panjang menurut X: emoji dihitung 2. Teks bukan UTF-8 valid dihitung per byte (konservatif).
function social_x_len(string $s): int {
    if (preg_match('//u', $s) !== 1) return strlen($s);
    return (int)preg_match_all('/./su', $s) + (int)preg_match_all('/\p{Extended_Pictographic}/u', $s);
}

// Muat ke 280: utuh kalau muat; kalau tidak, buang hashtag; kalau masih tidak muat, potong di batas kata + "…".
function social_fit_x(string $caption, string $hashtags): string {
    $full = social_compose($caption, $hashtags);
    if (social_x_len($full) <= SOCIAL_X_MAX) return $full;
    $c = trim($caption);
    if (social_x_len($c) <= SOCIAL_X_MAX) return $c;
    $out = '';
    foreach (preg_split('/(\s+)/u', $c, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
        if (social_x_len($out . $part . '…') > SOCIAL_X_MAX) break;
        $out .= $part;
    }
    $out = rtrim($out);
    return ($out === '' ? implode('', array_slice(preg_split('//u', $c, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, SOCIAL_X_MAX - 10)) : $out) . '…';
}

function x_enabled(): bool { $c = social_cfg(); return ($c['x_client_id'] ?? '') !== '' && ($c['x_client_secret'] ?? '') !== ''; }

// redirect_uri X: harus PERSIS sama dengan yang didaftarkan di X Developer Portal (User authentication settings → Callback URI).
// Bisa ditimpa lewat "redirect_uri" di config/platforms/twitter.json.
function x_redirect_uri(): string {
    $c = social_cfg(); $u = trim((string)($c['x_redirect_uri'] ?? ''));
    return $u !== '' ? $u : rtrim((string)$c['base_url'], '/') . '/api/oauth.php';
}

// Satu pintu HTTP ke X. $body: string (JSON / form) atau array (multipart). Header disusun pemanggil. Respons kosong → [].
function x_http(string $method, string $url, array $headers = [], string|array|null $body = null): array {
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => 300, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    if ($raw === false) throw new RuntimeException('koneksi gagal: ' . curl_error($ch));
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $j = json_decode((string)$raw, true);
    if ($code >= 400) {
        $m = null;
        if (is_array($j)) {
            foreach (['detail', 'error_description', 'title', 'error'] as $k) if (isset($j[$k]) && is_string($j[$k])) { $m = $j[$k]; break; }
            if (isset($j['errors'][0]['message']) && is_string($j['errors'][0]['message'])) $m = $j['errors'][0]['message'];
        }
        throw new RuntimeException("X HTTP $code: " . ($m ?? substr((string)$raw, 0, 200)));
    }
    return is_array($j) ? $j : [];
}

function x_b64url(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }

// PKCE: [verifier, challenge(S256)].
function x_pkce(): array {
    $v = x_b64url(random_bytes(48));
    return [$v, x_b64url(hash('sha256', $v, true))];
}

function x_token_request(array $form): array {
    $c = social_cfg();
    return x_http('POST', SOCIAL_X_API . '/oauth2/token', [
        'Authorization: Basic ' . base64_encode($c['x_client_id'] . ':' . $c['x_client_secret']),
        'Content-Type: application/x-www-form-urlencoded'], http_build_query($form));
}

// code → access token (2 jam) + refresh token → profil. Mengembalikan ['id','username','token','exp'];
// 'token' = JSON {"a":access,"r":refresh} yang dienkripsi oleh social_upsert_account (satu kolom token_enc).
function x_login_exchange(string $code, string $verifier): array {
    if (!x_enabled()) throw new RuntimeException('client_id / client_secret belum diisi di config/platforms/twitter.json');
    if ($verifier === '') throw new RuntimeException('sesi PKCE hilang — ulangi dari studio');
    try {
        $t = x_token_request(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => x_redirect_uri(),
                              'code_verifier' => $verifier, 'client_id' => social_cfg()['x_client_id']]);
    } catch (RuntimeException $e) {
        throw new RuntimeException('[langkah 1: tukar code] ' . $e->getMessage() . ' [redirect_uri yang dikirim server: ' . x_redirect_uri() . ']');
    }
    $a = (string)($t['access_token'] ?? ''); $r = (string)($t['refresh_token'] ?? '');
    if ($a === '') throw new RuntimeException('[langkah 1: tukar code] X tidak mengembalikan access_token');
    if ($r === '') throw new RuntimeException('[langkah 1: tukar code] X tidak mengembalikan refresh_token — pastikan scope offline.access aktif');
    try {
        $me = x_http('GET', SOCIAL_X_API . '/users/me', ['Authorization: Bearer ' . $a]);
    } catch (RuntimeException $e) { throw new RuntimeException('[langkah 2: baca profil] ' . $e->getMessage()); }
    $id = (string)($me['data']['id'] ?? ''); $u = (string)($me['data']['username'] ?? '');
    if ($id === '') throw new RuntimeException('[langkah 2: baca profil] X tidak mengembalikan id akun');
    return ['id' => $id, 'username' => $u !== '' ? $u : $id, 'token' => json_encode(['a' => $a, 'r' => $r]),
            'exp' => time() + (int)($t['expires_in'] ?? 7200)];
}

// Refresh token X berganti setiap dipakai → simpan pasangan baru segera. Mengembalikan [access, exp].
function x_refresh_account(int $accId, string $refresh): array {
    if ($refresh === '') throw new RuntimeException('refresh token X tidak ada — hubungkan ulang akun X di Akun Sosial');
    try {
        $t = x_token_request(['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => social_cfg()['x_client_id']]);
    } catch (RuntimeException $e) { throw new RuntimeException('gagal memperpanjang token X (' . $e->getMessage() . ') — hubungkan ulang akun X di Akun Sosial'); }
    $a = (string)($t['access_token'] ?? '');
    if ($a === '') throw new RuntimeException('X tidak mengembalikan access_token baru');
    $exp = time() + (int)($t['expires_in'] ?? 7200);
    db()->prepare('UPDATE social_accounts SET token_enc=?, token_exp=? WHERE id=?')
        ->execute([enc(json_encode(['a' => $a, 'r' => (string)($t['refresh_token'] ?? $refresh)])), $exp, $accId]);
    return [$a, $exp];
}

// Access token yang masih berlaku (diperpanjang kalau sisa < 5 menit). $stored = hasil dec(token_enc).
function x_token_for(int $accId, string $stored, int $exp): string {
    $t = json_decode($stored, true);
    if (!is_array($t) || (string)($t['a'] ?? '') === '') throw new RuntimeException('token X tidak valid — hubungkan ulang akun X di Akun Sosial');
    if ($exp - time() > 300) return (string)$t['a'];
    return x_refresh_account($accId, (string)($t['r'] ?? ''))[0];
}

// Upload satu file (gambar / video) lewat alur chunked v2: initialize → append → finalize → (tunggu proses). Mengembalikan media id.
function x_upload(string $tok, string $path, string $category): string {
    $mime = pool_mime($path); $auth = 'Authorization: Bearer ' . $tok; $base = SOCIAL_X_API . '/media/upload';
    $i = x_http('POST', "$base/initialize", [$auth, 'Content-Type: application/json'],
                json_encode(['media_type' => $mime, 'total_bytes' => (int)filesize($path), 'media_category' => $category]));
    $id = (string)($i['data']['id'] ?? '');
    if ($id === '') throw new RuntimeException('X tidak mengembalikan media id');
    $fp = fopen($path, 'rb');
    try {
        for ($seg = 0; ($chunk = (string)fread($fp, SOCIAL_X_CHUNK)) !== ''; $seg++)
            x_http('POST', "$base/$id/append", [$auth], ['segment_index' => $seg, 'media' => new CURLStringFile($chunk, 'chunk', $mime)]);
    } finally { fclose($fp); }
    $f = x_http('POST', "$base/$id/finalize", [$auth], '');
    $pi = $f['data']['processing_info'] ?? null; $deadline = time() + 240;
    while (is_array($pi)) {
        $s = (string)($pi['state'] ?? '');
        if ($s === 'succeeded') break;
        if ($s === 'failed') throw new RuntimeException('X gagal memproses media' . (isset($pi['error']['message']) ? ': ' . $pi['error']['message'] : ''));
        if (time() > $deadline) throw new RuntimeException('X belum selesai memproses media (waktu habis); coba jadwalkan ulang');
        sleep(max(1, min(10, (int)($pi['check_after_secs'] ?? 3))));
        $pi = x_http('GET', $base . '?' . http_build_query(['command' => 'STATUS', 'media_id' => $id]), [$auth])['data']['processing_info'] ?? null;
    }
    return $id;
}

// Video → 1 file. Gambar / carousel → maks 4 gambar pertama (batas X). Lalu satu post teks + media.
function x_publish(string $tok, string $text, array $item): string {
    $dir = social_media_dir();
    $files = json_decode((string)$item['media'], true) ?: [];
    if (!$files) throw new RuntimeException('item pool tanpa media');
    if ($item['type'] !== 'video') $files = array_slice($files, 0, SOCIAL_X_IMAGES);
    $ids = [];
    foreach ($files as $f) {
        if (!is_file("$dir/$f")) throw new RuntimeException('file media hilang');
        $ids[] = x_upload($tok, "$dir/$f", $item['type'] === 'video' ? 'tweet_video' : 'tweet_image');
    }
    $r = x_http('POST', SOCIAL_X_API . '/tweets', ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'],
                json_encode(['text' => $text, 'media' => ['media_ids' => $ids]], JSON_UNESCAPED_UNICODE));
    $pid = (string)($r['data']['id'] ?? '');
    if ($pid === '') throw new RuntimeException('X tidak mengembalikan id post');
    return $pid;
}
