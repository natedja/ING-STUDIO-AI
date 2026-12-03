<?php
declare(strict_types=1);
// Pengambil halaman artikel & foto dari server (tanpa CORS, tanpa layanan pihak ketiga).
// ?a=page&url=...  -> HTML mentah halaman (teks)
// ?a=img&url=...   -> byte gambar (Content-Type image/*)
// ?a=social&url=... -> JSON isi postingan sosial media (Instagram, Facebook, TikTok, Threads, X, YouTube, Reddit, Bluesky, dll)
// Hanya untuk pengguna yang login. Alamat jaringan internal/privat diblokir (anti-SSRF).
require __DIR__ . '/../../app/bootstrap.php';
require APP_DIR . '/libraries/SocialReader.php';
$me = require_login(true);
session_write_close();

const FETCH_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

function ip_public(string $ip): bool {
    return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}
/** Host harus resolve ke IP publik saja. */
function host_ok(string $host): bool {
    if ($host === '' || preg_match('/^(localhost|.*\.local|.*\.internal)$/i', $host)) return false;
    if (filter_var($host, FILTER_VALIDATE_IP)) return ip_public($host);
    $ips = [];
    foreach (@dns_get_record($host, DNS_A) ?: [] as $r) if (!empty($r['ip'])) $ips[] = $r['ip'];
    foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
    if (!$ips) { $g = @gethostbyname($host); if ($g !== $host) $ips[] = $g; }
    if (!$ips) return false;
    foreach ($ips as $ip) if (!ip_public($ip)) return false;
    return true;
}
/** GET dengan redirect manual (maks 5x), tiap lompatan diperiksa. Mengembalikan [kode, body, content-type, url akhir]. */
/** $opt: ua (User-Agent), headers (baris header tambahan, menggantikan Accept bawaan), soft (true = gagal → [0,'','',url], bukan menghentikan skrip). */
function http_get(string $url, int $maxBytes, int $timeout = 25, array $opt = []): array {
    $soft = !empty($opt['soft']);
    $fail = function (string $msg, int $code) use ($soft, &$url): array { if ($soft) return [0, '', '', $url]; json_out(['error' => $msg], $code); };
    for ($hop = 0; $hop < 6; $hop++) {
        $p = parse_url($url);
        if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) return $fail('Link tidak valid.', 400);
        if (!host_ok($p['host'])) return $fail('Alamat tidak diizinkan.', 400);
        $body = ''; $hdrs = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => (string)($opt['ua'] ?? FETCH_UA), CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => array_merge($opt['headers'] ?? ['Accept: text/html,application/xhtml+xml,image/avif,image/webp,image/*,*/*;q=0.8'], ['Accept-Language: id,en;q=0.8', 'Referer: ' . ($p['scheme'] . '://' . $p['host'] . '/')]),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdrs) { $t = explode(':', $h, 2); if (count($t) === 2) $hdrs[strtolower(trim($t[0]))] = trim($t[1]); return strlen($h); },
            CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$body, $maxBytes) { $body .= $d; return strlen($body) > $maxBytes ? 0 : strlen($d); },
        ]);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ip = (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        $err = curl_error($ch);
        curl_close($ch);
        if ($ip !== '' && !ip_public($ip)) return $fail('Alamat tidak diizinkan.', 400);
        if ($code >= 300 && $code < 400 && !empty($hdrs['location'])) {
            $loc = $hdrs['location'];
            if (!preg_match('~^https?://~i', $loc)) {
                $base = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
                $loc = $loc[0] === '/' ? $base . $loc : $base . rtrim(dirname($p['path'] ?? '/'), '/') . '/' . $loc;
            }
            $url = $loc; continue;
        }
        if ($ok === false && $code === 0) return $fail('Tidak bisa menghubungi situs: ' . $err, 502);
        return [$code, $body, strtolower($hdrs['content-type'] ?? ''), $url];
    }
    return $fail('Terlalu banyak pengalihan.', 502);
}

$a = (string)($_GET['a'] ?? '');
$url = trim((string)($_GET['url'] ?? ''));
if ($url === '') json_out(['error' => 'Parameter url wajib.'], 400);

if ($a === 'social') {
    // Baca isi postingan sosial media. Hasil: {ok, platform, author, handle, text, title, images[], is_video, note, ...}
    @set_time_limit(75);
    $plat = SocialReader::platformOf($url);
    if ($plat === null) json_out(['error' => 'Link ini bukan postingan sosial media yang dikenali.', 'not_social' => true], 422);
    try {
        $reader = new SocialReader($GLOBALS['cfg'] ?? [], fn(string $u, int $max = 1048576, array $o = []) => http_get($u, $max, 12, $o + ['soft' => true]));
        json_out(['ok' => true] + $reader->read($url));
    } catch (RuntimeException $e) {
        json_out(['error' => $e->getMessage(), 'platform' => $plat], 422);
    }
}
if ($a === 'page') {
    [$code, $body, $ct] = http_get($url, 3 * 1048576);
    if ($code >= 400 || $body === '') json_out(['error' => 'Situs menolak / tidak bisa dibaca (HTTP ' . $code . ')'], 502);
    header('Content-Type: text/html; charset=utf-8');
    if (!preg_match('~charset\s*=\s*utf-?8~i', $ct) && !mb_check_encoding($body, 'UTF-8')) $body = mb_convert_encoding($body, 'UTF-8', 'ISO-8859-1');
    echo $body; exit;
}
if ($a === 'img') {
    [$code, $body, $ct] = http_get($url, 15 * 1048576, 40);
    if ($code >= 400 || strlen($body) < 200) json_out(['error' => 'Gambar tidak bisa diambil (HTTP ' . $code . ')'], 502);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true)) json_out(['error' => 'Bukan file gambar.'], 415);
    header('Content-Type: ' . $mime); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
    echo $body; exit;
}
json_out(['error' => 'Aksi tidak dikenal.'], 400);
