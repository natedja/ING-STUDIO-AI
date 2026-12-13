<?php
declare(strict_types=1);
// ING Studio — YouTube: Login Google (OAuth 2.0), refresh token, upload video (resumable) lewat YouTube Data API v3.
// Dimuat oleh app/social_lib.php. Fungsi bersifat global (tanpa namespace) agar kompatibel dengan endpoint lama.
// Hanya VIDEO yang bisa diunggah ke YouTube (foto/carousel ditolak saat menjadwalkan). Satu akun = satu channel YouTube.

const SOCIAL_YT_AUTH   = 'https://accounts.google.com/o/oauth2/v2/auth';
const SOCIAL_YT_TOKEN  = 'https://oauth2.googleapis.com/token';
const SOCIAL_YT_API    = 'https://www.googleapis.com/youtube/v3';
const SOCIAL_YT_UPLOAD = 'https://www.googleapis.com/upload/youtube/v3/videos';
const SOCIAL_YT_SCOPES = 'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly';
const SOCIAL_YT_CHUNK  = 8 * 1024 * 1024;   // kelipatan 256 KB (syarat Google untuk upload bertahap)
const SOCIAL_YT_TITLE  = 100;               // batas judul YouTube (karakter)
const SOCIAL_YT_DESC   = 5000;              // batas deskripsi YouTube (byte)

function yt_enabled(): bool { $c = social_cfg(); return ($c['yt_client_id'] ?? '') !== '' && ($c['yt_client_secret'] ?? '') !== ''; }

// redirect_uri Google: harus PERSIS sama dengan yang didaftarkan di Google Cloud Console (Credentials → OAuth client → Authorized redirect URIs).
// Bisa ditimpa lewat "redirect_uri" di config/platforms/youtube.json.
function yt_redirect_uri(): string {
    $c = social_cfg(); $u = trim((string)($c['yt_redirect_uri'] ?? ''));
    return $u !== '' ? $u : rtrim((string)$c['base_url'], '/') . '/api/oauth.php';
}

// Satu pintu HTTP ke Google. Mengembalikan ['code','headers'(huruf kecil),'body'(string),'json'(array|null)]. Tidak melempar untuk kode HTTP — pemanggil memutuskan.
function yt_curl(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 300): array {
    $resp = [];
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$resp): int {
            $p = strpos($line, ':');
            if ($p !== false) $resp[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            return strlen($line);
        }]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    if ($raw === false) throw new RuntimeException('koneksi gagal: ' . curl_error($ch));
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $j = json_decode((string)$raw, true);
    return ['code' => $code, 'headers' => $resp, 'body' => (string)$raw, 'json' => is_array($j) ? $j : null];
}

function yt_error_text(array $r): string {
    $j = $r['json'];
    $m = '';
    if (is_array($j)) {
        if (isset($j['error']['message']) && is_string($j['error']['message'])) $m = $j['error']['message'];
        elseif (isset($j['error_description']) && is_string($j['error_description'])) $m = $j['error_description'];
        elseif (isset($j['error']) && is_string($j['error'])) $m = $j['error'];
        $reason = (string)($j['error']['errors'][0]['reason'] ?? '');
        if ($reason === 'quotaExceeded' || $reason === 'dailyLimitExceeded') $m .= ' [kuota harian YouTube API habis — satu upload memakai 1.600 unit dari 10.000 unit/hari; coba lagi besok atau ajukan tambahan kuota di Google Cloud]';
        elseif ($reason === 'uploadLimitExceeded') $m .= ' [batas upload harian channel tercapai]';
        elseif ($reason === 'youtubeSignupRequired') $m .= ' [akun Google ini belum punya channel YouTube]';
    }
    return 'YouTube HTTP ' . $r['code'] . ': ' . ($m !== '' ? $m : substr($r['body'], 0, 200));
}

function yt_json(string $method, string $url, array $headers = [], ?string $body = null): array {
    $r = yt_curl($method, $url, $headers, $body, 60);
    if ($r['code'] >= 400 || $r['json'] === null) throw new RuntimeException(yt_error_text($r));
    return $r['json'];
}

function yt_token_request(array $form): array {
    $c = social_cfg();
    return yt_json('POST', SOCIAL_YT_TOKEN, ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query($form + ['client_id' => $c['yt_client_id'], 'client_secret' => $c['yt_client_secret']]));
}

// code → access token (1 jam) + refresh token → channel. Mengembalikan ['id','username','token','exp'];
// 'token' = JSON {"a":access,"r":refresh} yang dienkripsi oleh social_upsert_account (satu kolom token_enc).
function yt_login_exchange(string $code): array {
    if (!yt_enabled()) throw new RuntimeException('client_id / client_secret belum diisi di config/platforms/youtube.json');
    try {
        $t = yt_token_request(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => yt_redirect_uri()]);
    } catch (RuntimeException $e) {
        throw new RuntimeException('[langkah 1: tukar code] ' . $e->getMessage() . ' [redirect_uri yang dikirim server: ' . yt_redirect_uri() . ']');
    }
    $a = (string)($t['access_token'] ?? ''); $r = (string)($t['refresh_token'] ?? '');
    if ($a === '') throw new RuntimeException('[langkah 1: tukar code] Google tidak mengembalikan access_token');
    if ($r === '') throw new RuntimeException('[langkah 1: tukar code] Google tidak mengembalikan refresh_token — cabut akses app ini di myaccount.google.com/permissions lalu hubungkan ulang');
    if (strpos((string)($t['scope'] ?? ''), 'youtube.upload') === false)
        throw new RuntimeException('[langkah 1: tukar code] izin upload YouTube tidak diberikan — ulangi dan centang semua izin');
    try {
        $me = yt_json('GET', SOCIAL_YT_API . '/channels?' . http_build_query(['part' => 'snippet', 'mine' => 'true']), ['Authorization: Bearer ' . $a]);
    } catch (RuntimeException $e) { throw new RuntimeException('[langkah 2: baca channel] ' . $e->getMessage()); }
    $ch = $me['items'][0] ?? null;
    if (!is_array($ch) || (string)($ch['id'] ?? '') === '')
        throw new RuntimeException('[langkah 2: baca channel] akun Google ini belum punya channel YouTube — buat channel dulu di youtube.com lalu hubungkan ulang');
    $name = (string)($ch['snippet']['title'] ?? ''); $custom = (string)($ch['snippet']['customUrl'] ?? '');
    return ['id' => (string)$ch['id'], 'username' => $name !== '' ? $name : ($custom !== '' ? $custom : (string)$ch['id']),
            'token' => json_encode(['a' => $a, 'r' => $r]), 'exp' => time() + (int)($t['expires_in'] ?? 3600)];
}

// Perpanjang access token (Google tidak mengganti refresh token). Mengembalikan [access, exp].
function yt_refresh_account(int $accId, string $refresh): array {
    if ($refresh === '') throw new RuntimeException('refresh token YouTube tidak ada — hubungkan ulang akun YouTube di Akun Sosial');
    try {
        $t = yt_token_request(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
    } catch (RuntimeException $e) { throw new RuntimeException('gagal memperpanjang token YouTube (' . $e->getMessage() . ') — hubungkan ulang akun YouTube di Akun Sosial'); }
    $a = (string)($t['access_token'] ?? '');
    if ($a === '') throw new RuntimeException('Google tidak mengembalikan access_token baru');
    $exp = time() + (int)($t['expires_in'] ?? 3600);
    db()->prepare('UPDATE social_accounts SET token_enc=?, token_exp=? WHERE id=?')
        ->execute([enc(json_encode(['a' => $a, 'r' => (string)($t['refresh_token'] ?? $refresh)])), $exp, $accId]);
    return [$a, $exp];
}

// Access token yang masih berlaku (diperpanjang kalau sisa < 5 menit). $stored = hasil dec(token_enc).
function yt_token_for(int $accId, string $stored, int $exp): string {
    $t = json_decode($stored, true);
    if (!is_array($t) || (string)($t['a'] ?? '') === '') throw new RuntimeException('token YouTube tidak valid — hubungkan ulang akun YouTube di Akun Sosial');
    if ($exp - time() > 300) return (string)$t['a'];
    return yt_refresh_account($accId, (string)($t['r'] ?? ''))[0];
}

// Judul = baris pertama caption tanpa hashtag (maks 100 karakter, tanpa < >). Deskripsi = seluruh teks + #Shorts (matikan dengan "shorts": "0").
function yt_title_desc(string $text): array {
    $first = '';
    foreach (preg_split('/\R/u', trim($text)) ?: [] as $ln) {
        $ln = trim((string)preg_replace('/\s*#[\p{L}\p{N}_]+/u', '', $ln));
        if ($ln !== '') { $first = $ln; break; }
    }
    $title = trim(str_replace(['<', '>'], '', $first));
    if (mb_strlen($title) > SOCIAL_YT_TITLE) $title = rtrim(mb_substr($title, 0, SOCIAL_YT_TITLE - 1)) . '…';
    if ($title === '') $title = 'Video';
    $desc = trim(str_replace(['<', '>'], '', $text));
    $c = social_cfg();
    if (((string)($c['yt_shorts'] ?? '1')) !== '0' && stripos($desc, '#shorts') === false) $desc .= ($desc === '' ? '' : "\n\n") . '#Shorts';
    while (strlen($desc) > SOCIAL_YT_DESC) $desc = mb_substr($desc, 0, mb_strlen($desc) - 20);
    return [$title, $desc];
}

// Upload video (resumable, per potongan 8 MB; potongan yang gagal dicoba lagi dari posisi yang sudah diterima Google).
// Privasi dari config/platforms/youtube.json → "privacy" (public | unlisted | private; bawaan public). App Google yang belum
// diverifikasi (audit) membuat semua video yang diunggah lewat API dikunci PRIVAT oleh YouTube — itu aturan Google, bukan error.
// Mengembalikan id video.
function yt_publish(string $tok, string $text, array $item): string {
    if ((string)$item['type'] !== 'video') throw new RuntimeException('YouTube hanya menerima video — item ini foto/carousel');
    $dir = social_media_dir();
    $files = json_decode((string)$item['media'], true) ?: [];
    if (!$files) throw new RuntimeException('item pool tanpa media');
    $path = "$dir/{$files[0]}";
    if (!is_file($path)) throw new RuntimeException('file media hilang');
    $size = (int)filesize($path);
    if ($size <= 0) throw new RuntimeException('file video kosong');
    @set_time_limit(0); @ignore_user_abort(true);

    $c = social_cfg();
    $priv = strtolower(trim((string)($c['yt_privacy'] ?? 'public')));
    if (!in_array($priv, ['public', 'unlisted', 'private'], true)) $priv = 'public';
    [$title, $desc] = yt_title_desc($text);
    $mime = pool_mime($path); if (strpos($mime, 'video/') !== 0) $mime = 'video/mp4';
    $meta = ['snippet' => ['title' => $title, 'description' => $desc, 'categoryId' => '22'],
             'status'  => ['privacyStatus' => $priv, 'selfDeclaredMadeForKids' => false, 'embeddable' => true]];

    $init = yt_curl('POST', SOCIAL_YT_UPLOAD . '?' . http_build_query(['uploadType' => 'resumable', 'part' => 'snippet,status']), [
        'Authorization: Bearer ' . $tok, 'Content-Type: application/json; charset=UTF-8',
        'X-Upload-Content-Length: ' . $size, 'X-Upload-Content-Type: ' . $mime], json_encode($meta, JSON_UNESCAPED_UNICODE), 60);
    $loc = (string)($init['headers']['location'] ?? '');
    if ($init['code'] >= 400 || $loc === '') throw new RuntimeException($init['code'] >= 400 ? yt_error_text($init) : 'YouTube tidak mengembalikan alamat upload');

    $fp = fopen($path, 'rb');
    if (!$fp) throw new RuntimeException('file video tidak bisa dibuka');
    try {
        $pos = 0; $fails = 0;
        while ($pos < $size) {
            fseek($fp, $pos);
            $chunk = (string)fread($fp, SOCIAL_YT_CHUNK);
            $end = $pos + strlen($chunk) - 1;
            try {
                $r = yt_curl('PUT', $loc, ['Authorization: Bearer ' . $tok, 'Content-Type: ' . $mime,
                    'Content-Length: ' . strlen($chunk), "Content-Range: bytes $pos-$end/$size"], $chunk);
            } catch (RuntimeException $e) { $r = ['code' => 0, 'headers' => [], 'body' => $e->getMessage(), 'json' => null]; }
            if ($r['code'] === 200 || $r['code'] === 201) {
                $id = (string)($r['json']['id'] ?? '');
                if ($id === '') throw new RuntimeException('YouTube tidak mengembalikan id video');
                return $id;
            }
            if ($r['code'] === 308) {                       // potongan diterima; lanjut dari byte yang dikonfirmasi Google
                $fails = 0;
                $pos = preg_match('/bytes=0-(\d+)/', (string)($r['headers']['range'] ?? ''), $m) ? (int)$m[1] + 1 : $pos;
                continue;
            }
            if (($r['code'] === 0 || $r['code'] >= 500) && ++$fails <= 4) {   // gangguan sementara: tanya posisi terakhir, lalu ulangi
                sleep(2 * $fails);
                try {
                    $q = yt_curl('PUT', $loc, ['Authorization: Bearer ' . $tok, 'Content-Length: 0', "Content-Range: bytes */$size"], '', 60);
                    if ($q['code'] === 200 || $q['code'] === 201) { $id = (string)($q['json']['id'] ?? ''); if ($id !== '') return $id; }
                    $pos = ($q['code'] === 308 && preg_match('/bytes=0-(\d+)/', (string)($q['headers']['range'] ?? ''), $m)) ? (int)$m[1] + 1 : ($q['code'] === 308 ? 0 : $pos);
                } catch (RuntimeException $e) { /* coba lagi di putaran berikutnya */ }
                continue;
            }
            throw new RuntimeException($r['code'] === 0 ? 'YouTube: ' . $r['body'] : yt_error_text($r));
        }
        throw new RuntimeException('YouTube belum mengonfirmasi video — cek dulu di YouTube Studio sebelum menjadwalkan ulang, supaya tidak dobel');
    } finally { fclose($fp); }
}
