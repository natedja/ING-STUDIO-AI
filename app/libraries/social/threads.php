<?php
declare(strict_types=1);
// ING Studio — Threads: Login Threads, perpanjangan token, publish.
// Dimuat oleh app/social_lib.php. Fungsi bersifat global (tanpa namespace) agar kompatibel dengan endpoint lama.

const SOCIAL_THREADS_MAX = 500;   // batas karakter teks Threads

function threads_enabled(): bool { $c = social_cfg(); return ($c['threads_app_id'] ?? '') !== '' && ($c['threads_app_secret'] ?? '') !== ''; }

// redirect_uri Threads: tanpa query string, harus PERSIS sama dengan yang didaftarkan di Meta (use case Threads API → Settings →
// Redirect callback URLs). Bisa ditimpa lewat "redirect_uri" di config/platforms/threads.json.
function threads_redirect_uri(): string {
    $c = social_cfg(); $u = trim((string)($c['threads_redirect_uri'] ?? ''));
    return $u !== '' ? $u : rtrim((string)$c['base_url'], '/') . '/api/oauth.php';
}

// code → token pendek (1 jam) → token panjang (60 hari) → profil. Mengembalikan ['id','username','token','exp'].
// Tiap langkah diberi label supaya pesan error menyebut langkah mana yang ditolak Threads.
function threads_login_exchange(string $code): array {
    $c = social_cfg();
    if (!threads_enabled()) throw new RuntimeException('app_id / app_secret belum diisi di config/platforms/threads.json');
    $code = preg_replace('/#_$/', '', trim($code));
    $ru = threads_redirect_uri();
    try {
        $short = social_http('POST', $c['threads_token_url'], [
            'client_id' => $c['threads_app_id'], 'client_secret' => $c['threads_app_secret'], 'grant_type' => 'authorization_code',
            'redirect_uri' => $ru, 'code' => $code]);
    } catch (RuntimeException $e) {
        throw new RuntimeException('[langkah 1: tukar code] ' . $e->getMessage() . ' [redirect_uri yang dikirim server: ' . $ru . ']');
    }
    $stTok = (string)($short['access_token'] ?? '');
    if ($stTok === '') throw new RuntimeException('[langkah 1: tukar code] Threads tidak mengembalikan access_token');
    try {
        $long = social_http('GET', 'https://graph.threads.net/access_token', [
            'grant_type' => 'th_exchange_token', 'client_secret' => $c['threads_app_secret'], 'access_token' => $stTok]);
    } catch (RuntimeException $e) { throw new RuntimeException('[langkah 2: token panjang] ' . $e->getMessage()); }
    $tok = (string)($long['access_token'] ?? $stTok);
    $exp = time() + (int)($long['expires_in'] ?? 5184000);
    try {
        $prof = social_http('GET', $c['threads_graph_base'] . '/me', ['fields' => 'id,username,name', 'access_token' => $tok]);
    } catch (RuntimeException $e) {
        throw new RuntimeException('[langkah 3: baca profil] ' . $e->getMessage() . ' (user_id=' . (string)($short['user_id'] ?? '?') . ')');
    }
    $id = (string)($prof['id'] ?? $short['user_id'] ?? '');
    if ($id === '') throw new RuntimeException('[langkah 3: baca profil] Threads tidak mengembalikan id akun');
    $uname = (string)($prof['username'] ?? '');
    return ['id' => $id, 'username' => $uname !== '' ? $uname : $id, 'token' => $tok, 'exp' => $exp];
}

// Perpanjang token Threads (60 hari; boleh setelah ≥ 24 jam dan sebelum kedaluwarsa).
function threads_refresh_account(int $accId, string $token): array {
    $r = social_http('GET', 'https://graph.threads.net/refresh_access_token', ['grant_type' => 'th_refresh_token', 'access_token' => $token]);
    $new = (string)($r['access_token'] ?? '');
    if ($new === '') throw new RuntimeException('Threads tidak mengembalikan token baru');
    $exp = time() + (int)($r['expires_in'] ?? 5184000);
    db()->prepare('UPDATE social_accounts SET token_enc=?, token_exp=? WHERE id=?')->execute([enc($new), $exp, $accId]);
    return [$new, $exp];
}

function social_refresh_threads_tokens(int $withinDays = 15): int {
    if (!social_ensure_cols()) return 0;
    $st = db()->prepare("SELECT id, token_enc FROM social_accounts WHERE api='thr' AND token_exp IS NOT NULL AND token_exp > ? AND token_exp < ?");
    $st->execute([time(), time() + $withinDays * 86400]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        try {
            $t = dec((string)$r['token_enc']);
            if ($t !== null && trim((string)$t) !== '') { threads_refresh_account((int)$r['id'], (string)$t); $n++; }
        } catch (Throwable $e) { Logger::error('threads refresh #' . $r['id'] . ': ' . $e->getMessage()); }
    }
    return $n;
}

// Teks Threads maksimal 500 karakter: utuh kalau muat; kalau tidak buang hashtag; kalau masih tidak muat potong di batas kata + "…".
function social_fit_threads(string $caption, string $hashtags): string {
    $full = social_compose($caption, $hashtags);
    if (mb_strlen($full) <= SOCIAL_THREADS_MAX) return $full;
    $c = trim($caption);
    if (mb_strlen($c) <= SOCIAL_THREADS_MAX) return $c;
    $out = '';
    foreach (preg_split('/(\s+)/u', $c, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
        if (mb_strlen($out . $part . '…') > SOCIAL_THREADS_MAX) break;
        $out .= $part;
    }
    $out = rtrim($out);
    return ($out === '' ? mb_substr($c, 0, SOCIAL_THREADS_MAX - 1) : $out) . '…';
}

function threads_wait(string $cid, string $token, int $timeoutSec = 120): void {
    $g = social_cfg()['threads_graph_base']; $deadline = time() + $timeoutSec;
    do {
        $r = social_http('GET', "$g/$cid", ['fields' => 'status,error_message', 'access_token' => $token]);
        $s = (string)($r['status'] ?? '');
        if ($s === 'FINISHED' || $s === 'PUBLISHED') return;
        if ($s === 'ERROR' || $s === 'EXPIRED') throw new RuntimeException('Threads gagal memproses media (' . $s . ((string)($r['error_message'] ?? '') !== '' ? ': ' . $r['error_message'] : '') . ')');
        sleep(3);
    } while (time() < $deadline);
    throw new RuntimeException('Threads belum selesai memproses media (waktu habis); coba jadwalkan ulang');
}

// Video → VIDEO. 1 gambar → IMAGE. 2+ gambar → CAROUSEL (tiap gambar jadi item dulu). Selalu 2 langkah: buat container → threads_publish.
function threads_publish(string $userId, string $token, string $text, array $item): string {
    $g = social_cfg()['threads_graph_base']; $dir = social_media_dir();
    $files = json_decode((string)$item['media'], true) ?: [];
    if (!$files) throw new RuntimeException('item pool tanpa media');
    foreach ($files as $f) if (!is_file("$dir/$f")) throw new RuntimeException('file media hilang');
    $isPng = fn(string $f): bool => str_ends_with($f, '.png');

    if ($item['type'] === 'video') {
        $c = social_http('POST', "$g/$userId/threads", ['media_type' => 'VIDEO', 'video_url' => social_media_url($files[0]), 'text' => $text, 'access_token' => $token]);
    } elseif (count($files) === 1) {
        $c = social_http('POST', "$g/$userId/threads", ['media_type' => 'IMAGE', 'image_url' => social_media_url($files[0], $isPng($files[0])), 'text' => $text, 'access_token' => $token]);
    } else {
        $kids = [];
        foreach (array_slice($files, 0, 20) as $f) {
            $k = social_http('POST', "$g/$userId/threads", ['media_type' => 'IMAGE', 'image_url' => social_media_url($f, $isPng($f)), 'is_carousel_item' => 'true', 'access_token' => $token]);
            $kids[] = (string)$k['id'];
        }
        foreach ($kids as $k) threads_wait($k, $token, 60);
        $c = social_http('POST', "$g/$userId/threads", ['media_type' => 'CAROUSEL', 'children' => implode(',', $kids), 'text' => $text, 'access_token' => $token]);
    }
    $cid = (string)($c['id'] ?? '');
    if ($cid === '') throw new RuntimeException('Threads tidak mengembalikan id container');
    threads_wait($cid, $token, $item['type'] === 'video' ? 240 : 60);
    $r = social_http('POST', "$g/$userId/threads_publish", ['creation_id' => $cid, 'access_token' => $token]);
    return (string)($r['id'] ?? '');
}
