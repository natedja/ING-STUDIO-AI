<?php
declare(strict_types=1);
// ING Studio — Recreate Video: unduh video dari link (yt-dlp), musik tambahan, render ulang (ffmpeg), daftar hasil sementara.
// Tanpa tabel database: tiap sumber / hasil render punya satu folder di storage/recreate/ berisi meta.json + berkasnya.
//   storage/recreate/src/<id>/   video.<ext>, video.info.json, dl.log, dl.rc, music.<ext>, music.json, meta.json
//   storage/recreate/out/<id>/   out.mp4, thumb.jpg, overlay.png, cover.jpg, prog.txt, render.log, render.rc, meta.json
// Hasil render dihapus otomatis setelah RC_TTL (3 hari); video sumber (hasil unduh/unggah) lebih cepat: RC_TTL_SRC (30 jam). Proses berat (unduh & render) berjalan di latar belakang
// (nohup); studio memantaunya dengan polling. Butuh exec() aktif, ffmpeg + ffprobe, dan yt-dlp untuk unduhan dari link.
// Kunci opsional di app/config.php: ytdlp_bin, ffmpeg_bin, ffprobe_bin, ytdlp_cookies, recreate_max_mb, recreate_max_minutes, recreate_out_max_mb.

const RC_TTL       = 3 * 86400;        // hasil render (storage/recreate/out)
const RC_TTL_SRC   = 30 * 3600;        // video sumber + musiknya (storage/recreate/src)
const RC_LOGO      = APP_DIR . '/assets/ioto-logo.png';     // logo iotomagz kanan-atas (PNG transparan 1080x1920)
const RC_LOGO_BOX  = ['x' => 688, 'y' => 84, 'w' => 392, 'h' => 190];   // letak logo di PNG itu (sama dengan IOTO_SRC.top di studio.html)
const RC_BUMPER    = APP_DIR . '/assets/ioto-bumper.mp4';   // bumper out iotomagz (1080x1920, 5 dtk, tanpa audio)
const RC_MAX_JOBS  = 2;                 // proses latar bersamaan per pengguna
const RC_STALE     = 45 * 60;           // proses tanpa hasil selama ini dianggap macet
const RC_HOSTS     = [
    'instagram' => ['instagram.com', 'instagr.am'],
    'tiktok'    => ['tiktok.com'],
    'youtube'   => ['youtube.com', 'youtu.be'],
];
const RC_VIDEO_EXT = ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'video/x-matroska' => 'mkv', 'video/x-m4v' => 'mp4'];
const RC_AUDIO_EXT = ['audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/aac' => 'aac', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav',
                      'audio/ogg' => 'ogg', 'audio/webm' => 'webm', 'video/mp4' => 'm4a', 'video/webm' => 'webm', 'audio/flac' => 'flac', 'audio/x-flac' => 'flac'];

function rc_cfg(string $k, $def = null) { $v = $GLOBALS['cfg'][$k] ?? null; return ($v === null || $v === '') ? $def : $v; }
function rc_max_bytes(): int { return max(10, (int)rc_cfg('recreate_max_mb', 300)) * 1048576; }
function rc_max_seconds(): int { return max(1, (int)rc_cfg('recreate_max_minutes', 10)) * 60; }

function rc_root(): string {
    $d = STORAGE_DIR . '/recreate';
    foreach ([$d, "$d/src", "$d/out"] as $p) if (!is_dir($p)) @mkdir($p, 0750, true);
    return $d;
}
function rc_valid_id(string $id): bool { return (bool)preg_match('/^(src|out)_[a-f0-9]{20}$/', $id); }
function rc_new_id(string $kind): string { return $kind . '_' . bin2hex(random_bytes(10)); }
function rc_path(string $id): ?string { return rc_valid_id($id) ? rc_root() . '/' . substr($id, 0, 3) . '/' . $id : null; }

function rc_meta(string $id): ?array {
    $d = rc_path($id); if ($d === null || !is_file("$d/meta.json")) return null;
    $j = json_decode((string)@file_get_contents("$d/meta.json"), true);
    return is_array($j) ? $j : null;
}
function rc_meta_save(string $id, array $m): void {
    $d = rc_path($id); if ($d === null) throw new RuntimeException('id tidak valid');
    if (!is_dir($d)) @mkdir($d, 0750, true);
    if (@file_put_contents("$d/meta.json", json_encode($m, JSON_UNESCAPED_UNICODE), LOCK_EX) === false)
        throw new RuntimeException('folder storage/recreate tidak bisa ditulis');
}
/** Meta milik $user, atau null (juga null kalau milik orang lain: tidak membocorkan keberadaan id). */
function rc_owned(string $id, string $user): ?array { $m = rc_meta($id); return ($m && ($m['user'] ?? '') === $user) ? $m : null; }

function rc_rmdir(string $d): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = "$d/$f"; is_dir($p) ? rc_rmdir($p) : @unlink($p); }
    @rmdir($d);
}

// ── Program luar ──
/** Jalur ffmpeg / ffprobe / yt-dlp: config → PATH → lokasi umum. '' kalau tidak ada. */
function rc_bin(string $name): string {
    static $memo = [];
    if (isset($memo[$name])) return $memo[$name];
    $key = ['yt-dlp' => 'ytdlp_bin', 'ffmpeg' => 'ffmpeg_bin', 'ffprobe' => 'ffprobe_bin'][$name] ?? null;
    $c = $key ? (string)rc_cfg($key, '') : '';
    if ($c !== '' && is_file($c) && is_executable($c)) return $memo[$name] = $c;
    if (function_exists('shell_exec')) {
        $w = trim((string)@shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
        if ($w !== '' && is_executable($w)) return $memo[$name] = $w;
    }
    $home = (string)(getenv('HOME') ?: '');
    foreach (['/usr/local/bin', '/usr/bin', '/bin', '/snap/bin', $home . '/.local/bin', $home . '/bin', ROOT_DIR . '/bin'] as $dir) {
        if ($dir !== '' && is_file("$dir/$name") && is_executable("$dir/$name")) return $memo[$name] = "$dir/$name";
    }
    return $memo[$name] = '';
}
function rc_tools(): array {
    $exec = function_exists('exec') && function_exists('shell_exec');
    return ['exec' => $exec, 'ffmpeg' => $exec && rc_bin('ffmpeg') !== '', 'ffprobe' => $exec && rc_bin('ffprobe') !== '', 'ytdlp' => $exec && rc_bin('yt-dlp') !== ''];
}
function rc_need(string ...$names): void {
    if (!function_exists('exec')) throw new InvalidArgumentException('exec() dimatikan di PHP server ini — Recreate Video membutuhkannya');
    foreach ($names as $n) if (rc_bin($n) === '')
        throw new InvalidArgumentException($n === 'yt-dlp'
            ? 'yt-dlp belum terpasang di server, jadi video tidak bisa diunduh dari link. Pasang yt-dlp (lihat dokumentasi), atau unggah file videonya langsung.'
            : "$n belum terpasang di server (dibutuhkan Recreate Video)");
}
/** Jalankan perintah shell di latar belakang; kode keluarnya ditulis ke $rcFile. */
function rc_bg(string $cmd, string $log, string $rcFile, string $after = ''): void {
    $sh = '( ' . $cmd . ' ) > ' . escapeshellarg($log) . ' 2>&1; rc=$?; '
        . ($after !== '' ? 'if [ $rc -eq 0 ]; then ( ' . $after . ' ) >> ' . escapeshellarg($log) . ' 2>&1; fi; ' : '')
        . 'echo $rc > ' . escapeshellarg($rcFile);
    exec('nohup sh -c ' . escapeshellarg($sh) . ' > /dev/null 2>&1 &');
}
function rc_log_error(string $log): string {
    $t = is_file($log) ? (string)@file_get_contents($log, false, null, max(0, (int)@filesize($log) - 6000)) : '';
    $lines = array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', $t) ?: [])));
    foreach (array_reverse($lines) as $l) if (stripos($l, 'ERROR') === 0 || stripos($l, 'error') !== false) return mb_substr(preg_replace('/^ERROR:\s*/i', '', $l) ?? $l, 0, 400);
    return mb_substr((string)end($lines), 0, 400) ?: 'tanpa pesan';
}
function rc_running_count(string $user): int {
    $n = 0;
    foreach (['src', 'out'] as $k) foreach (glob(rc_root() . "/$k/{$k}_*/meta.json") ?: [] as $f) {
        $m = json_decode((string)@file_get_contents($f), true);
        if (!is_array($m) || ($m['user'] ?? '') !== $user) continue;
        $d = dirname($f);
        $busy = $k === 'src'
            ? ((($m['status'] ?? '') === 'downloading' && !is_file("$d/dl.rc")) || (is_file("$d/music.json") && !is_file("$d/music.rc") && is_file("$d/music.log")))
            : (($m['status'] ?? '') === 'rendering' && !is_file("$d/render.rc"));
        if ($busy && time() - (int)($m['created'] ?? 0) < RC_STALE) $n++;
    }
    return $n;
}

// ── Link ──
/** Platform video dari sebuah link, atau null kalau bukan Instagram / TikTok / YouTube. */
function rc_platform(string $url): ?string {
    $p = parse_url(trim($url));
    if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return null;
    $h = strtolower((string)$p['host']);
    foreach (RC_HOSTS as $plat => $hosts) foreach ($hosts as $d) if ($h === $d || str_ends_with($h, '.' . $d)) return $plat;
    return null;
}
function rc_ytdlp_base(): string {
    $c = escapeshellarg(rc_bin('yt-dlp')) . ' --ignore-config --no-playlist --no-warnings --no-cache-dir --newline --socket-timeout 30 --retries 3'
       . ' --ffmpeg-location ' . escapeshellarg(dirname(rc_bin('ffmpeg')));
    $ck = (string)rc_cfg('ytdlp_cookies', '');
    if ($ck !== '' && is_file($ck)) $c .= ' --cookies ' . escapeshellarg($ck);
    return $c;
}
function rc_hashtags(string $text, array $tags = []): string {
    preg_match_all('/#[\p{L}\p{N}_]+/u', $text, $m);
    $all = $m[0];
    foreach ($tags as $t) { $t = preg_replace('/[^\p{L}\p{N}_]/u', '', (string)$t); if ($t !== '') $all[] = '#' . $t; }
    return implode(' ', array_slice(array_values(array_unique($all)), 0, 30));
}

// ── Sumber video ──
function rc_probe(string $file): array {
    $out = []; $rc = 1;
    exec(escapeshellarg(rc_bin('ffprobe')) . ' -v error -print_format json -show_format -show_streams ' . escapeshellarg($file) . ' 2>/dev/null', $out, $rc);
    $j = json_decode(implode("\n", $out), true);
    if ($rc !== 0 || !is_array($j)) throw new RuntimeException('file video tidak bisa dibaca (ffprobe)');
    $r = ['duration' => (float)($j['format']['duration'] ?? 0), 'width' => 0, 'height' => 0, 'audio' => false, 'video' => false];
    foreach ((array)($j['streams'] ?? []) as $s) {
        if (($s['codec_type'] ?? '') === 'audio') $r['audio'] = true;
        if (($s['codec_type'] ?? '') === 'video' && !$r['video'] && empty($s['disposition']['attached_pic'])) {
            $r['video'] = true; $w = (int)($s['width'] ?? 0); $h = (int)($s['height'] ?? 0);
            $rot = abs((int)($s['tags']['rotate'] ?? 0));
            foreach ((array)($s['side_data_list'] ?? []) as $sd) if (isset($sd['rotation'])) $rot = abs((int)$sd['rotation']);
            if ($rot === 90 || $rot === 270) [$w, $h] = [$h, $w];   // ffmpeg memutar otomatis saat decode
            $r['width'] = $w; $r['height'] = $h;
            if ($r['duration'] <= 0) $r['duration'] = (float)($s['duration'] ?? 0);
        }
    }
    return $r;
}
function rc_src_start(string $url, string $user): array {
    $url = trim($url);
    $plat = rc_platform($url);
    if ($plat === null) throw new InvalidArgumentException('Link harus video Instagram Reels, TikTok, atau YouTube Shorts (https://…).');
    rc_need('yt-dlp', 'ffmpeg', 'ffprobe');
    if (rc_running_count($user) >= RC_MAX_JOBS) throw new InvalidArgumentException('Masih ada ' . RC_MAX_JOBS . ' proses berjalan. Tunggu salah satunya selesai dulu.');
    $id = rc_new_id('src'); $d = rc_path($id);
    rc_meta_save($id, ['id' => $id, 'user' => $user, 'kind' => 'link', 'url' => $url, 'platform' => $plat, 'status' => 'downloading', 'created' => time()]);
    $cmd = rc_ytdlp_base() . ' --write-info-json --max-filesize ' . (int)(rc_max_bytes() / 1048576) . 'M'
         . ' --match-filter ' . escapeshellarg('duration<=?' . rc_max_seconds())
         . ' -f ' . escapeshellarg("bv*[vcodec~='^(avc|h264)']+ba/b[vcodec~='^(avc|h264)']/bv*+ba/b")   // utamakan H.264 supaya pratinjau di browser lancar
         . ' -S ' . escapeshellarg('res:1080,ext:mp4:m4a') . ' --merge-output-format mp4'
         . ' -o ' . escapeshellarg("$d/video.%(ext)s") . ' -- ' . escapeshellarg($url);
    rc_bg($cmd, "$d/dl.log", "$d/dl.rc");
    return rc_src_public(rc_meta($id) ?? []);
}
function rc_src_file(string $d): ?string {
    foreach (glob("$d/video.*") ?: [] as $f) if (!preg_match('/\.(json|part|ytdl|tmp|jpg|webp|png)$/i', $f) && !preg_match('/\.f\d+\.\w+$/', $f)) return $f;
    return null;
}
/** Isi info.json yt-dlp → judul, caption, hashtag, akun. Dipanggil berulang: info tersedia sebelum unduhan selesai. */
function rc_src_fill_info(array &$m, string $d): void {
    if (!empty($m['info']) || !is_file("$d/video.info.json")) return;
    $j = json_decode((string)@file_get_contents("$d/video.info.json"), true);
    if (!is_array($j)) return;
    $desc = trim((string)($j['description'] ?? ''));
    $title = trim((string)($j['title'] ?? ''));
    if ($title === '' || preg_match('/^(Video by|Post by|TikTok video)/i', $title)) $title = trim(mb_substr(preg_replace('/\s+/u', ' ', preg_replace('/#[\p{L}\p{N}_]+/u', '', $desc) ?? '') ?? '', 0, 120));
    $up = trim((string)($j['uploader_id'] ?? '')) ?: trim((string)($j['channel'] ?? ''));
    $m['title'] = mb_substr($title, 0, 300);
    $m['caption'] = mb_substr($desc, 0, 3000);
    $m['hashtags'] = rc_hashtags($title . ' ' . $desc, (array)($j['tags'] ?? []));
    $m['uploader'] = mb_substr(($up !== '' && $up[0] !== '@' && !str_contains($up, ' ')) ? '@' . $up : $up, 0, 80);
    $m['uploader_name'] = mb_substr(trim((string)($j['uploader'] ?? $j['channel'] ?? '')), 0, 120);
    $m['info'] = true;
}
function rc_src_refresh(string $id): ?array {
    $m = rc_meta($id); if (!$m) return null;
    $d = (string)rc_path($id); $dirty = false;
    if (($m['status'] ?? '') === 'downloading') {
        $before = $m; rc_src_fill_info($m, $d); $dirty = $m !== $before;
        if (is_file("$d/dl.rc")) {
            $rc = (int)trim((string)@file_get_contents("$d/dl.rc")); $f = rc_src_file($d);
            if ($rc === 0 && $f !== null) {
                try {
                    $p = rc_probe($f);
                    if (!$p['video'] || $p['duration'] <= 0) throw new RuntimeException('hasil unduhan bukan video');
                    $m = ['status' => 'ready', 'file' => basename($f), 'bytes' => (int)filesize($f)] + $p + $m;
                    $m['status'] = 'ready';
                } catch (Throwable $e) { $m['status'] = 'failed'; $m['error'] = $e->getMessage(); }
            } else {
                $m['status'] = 'failed';
                $err = rc_log_error("$d/dl.log");
                if ($rc === 0) $err = 'Video tidak terunduh — kemungkinan lebih besar dari ' . (int)(rc_max_bytes() / 1048576) . ' MB atau lebih panjang dari ' . (int)(rc_max_seconds() / 60) . ' menit.';
                $m['error'] = $err;
            }
            $dirty = true;
        } elseif (time() - (int)$m['created'] > RC_STALE) { $m['status'] = 'failed'; $m['error'] = 'unduhan macet (melewati batas waktu)'; $dirty = true; }
    }
    // musik dari link: selesai / gagal
    if (is_file("$d/music.json")) {
        $mu = json_decode((string)@file_get_contents("$d/music.json"), true) ?: [];
        if (($mu['status'] ?? '') === 'downloading' && is_file("$d/music.rc")) {
            $rc = (int)trim((string)@file_get_contents("$d/music.rc")); $f = null;
            foreach (glob("$d/music.*") ?: [] as $g) if (!preg_match('/\.(json|rc|log|part|ytdl)$/i', $g)) $f = $g;
            if ($rc === 0 && $f !== null) {
                $info = json_decode((string)@file_get_contents("$d/music.info.json"), true) ?: [];
                $dur = 0.0; try { $dur = rc_probe($f)['duration']; } catch (Throwable $e) {}
                $mu = ['status' => 'ready', 'file' => basename($f), 'duration' => $dur,
                       'name' => mb_substr(trim((string)($info['track'] ?? $info['title'] ?? '')) ?: 'Audio dari link', 0, 120)] + $mu;
                $mu['status'] = 'ready';
            } else { $mu['status'] = 'failed'; $mu['error'] = rc_log_error("$d/music.log"); }
            @file_put_contents("$d/music.json", json_encode($mu, JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
    }
    if ($dirty) rc_meta_save($id, $m);
    return $m;
}
function rc_dl_progress(string $d): int {
    if (!is_file("$d/dl.log")) return 0;
    $t = (string)@file_get_contents("$d/dl.log", false, null, max(0, (int)filesize("$d/dl.log") - 2000));
    if (str_contains($t, '[Merger]') || str_contains($t, '[VideoRemuxer]')) return 99;
    return preg_match_all('/\[download\]\s+([\d.]+)%/', $t, $mm) ? (int)min(98, (float)end($mm[1])) : 0;
}
function rc_music_public(string $d): ?array {
    if (!is_file("$d/music.json")) return null;
    $mu = json_decode((string)@file_get_contents("$d/music.json"), true);
    if (!is_array($mu)) return null;
    return ['status' => (string)($mu['status'] ?? ''), 'name' => (string)($mu['name'] ?? ''), 'from' => (string)($mu['from'] ?? ''),
            'duration' => round((float)($mu['duration'] ?? 0), 2), 'error' => (string)($mu['error'] ?? ''), 'v' => (int)($mu['at'] ?? 0)];
}
function rc_src_public(array $m): array {
    $d = (string)rc_path((string)($m['id'] ?? ''));
    return ['id' => (string)($m['id'] ?? ''), 'status' => (string)($m['status'] ?? ''), 'kind' => (string)($m['kind'] ?? ''),
            'url' => (string)($m['url'] ?? ''), 'platform' => (string)($m['platform'] ?? ''),
            'progress' => ($m['status'] ?? '') === 'ready' ? 100 : rc_dl_progress($d),
            'info' => !empty($m['info']), 'title' => (string)($m['title'] ?? ''), 'caption' => (string)($m['caption'] ?? ''),
            'hashtags' => (string)($m['hashtags'] ?? ''), 'uploader' => (string)($m['uploader'] ?? ''), 'uploader_name' => (string)($m['uploader_name'] ?? ''),
            'duration' => round((float)($m['duration'] ?? 0), 2), 'width' => (int)($m['width'] ?? 0), 'height' => (int)($m['height'] ?? 0),
            'audio' => !empty($m['audio']), 'bytes' => (int)($m['bytes'] ?? 0), 'error' => (string)($m['error'] ?? ''),
            'created' => (int)($m['created'] ?? 0), 'left' => max(0, (int)($m['created'] ?? 0) + RC_TTL_SRC - time()), 'music' => rc_music_public($d)];
}
function rc_upload_tmp(string $field): array {
    $f = $_FILES[$field] ?? null;
    if (!is_array($f) || is_array($f['error'] ?? null)) throw new InvalidArgumentException('tidak ada file yang diunggah');
    if ((int)$f['error'] === UPLOAD_ERR_INI_SIZE || (int)$f['error'] === UPLOAD_ERR_FORM_SIZE) throw new InvalidArgumentException('File melebihi upload_max_filesize PHP. Naikkan batasnya di pengaturan PHP server.');
    if ((int)$f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) throw new InvalidArgumentException('unggahan gagal (kode ' . (int)$f['error'] . ')');
    return [(string)$f['tmp_name'], (string)($f['name'] ?? ''), (new finfo(FILEINFO_MIME_TYPE))->file((string)$f['tmp_name']) ?: ''];
}
function rc_src_upload(string $field, string $user): array {
    rc_need('ffmpeg', 'ffprobe');
    [$tmp, $name, $mime] = rc_upload_tmp($field);
    if (!isset(RC_VIDEO_EXT[$mime])) throw new InvalidArgumentException("Format video tidak didukung ($mime). Pakai MP4, MOV, atau WebM.");
    if (filesize($tmp) > rc_max_bytes()) throw new InvalidArgumentException('Video lebih besar dari ' . (int)(rc_max_bytes() / 1048576) . ' MB.');
    $p = rc_probe($tmp);
    if (!$p['video'] || $p['duration'] <= 0) throw new InvalidArgumentException('File ini tidak berisi video yang bisa dibaca.');
    if ($p['duration'] > rc_max_seconds()) throw new InvalidArgumentException('Video lebih panjang dari ' . (int)(rc_max_seconds() / 60) . ' menit.');
    $id = rc_new_id('src'); $d = (string)rc_path($id); @mkdir($d, 0750, true);
    $fn = 'video.' . RC_VIDEO_EXT[$mime];
    if (!move_uploaded_file($tmp, "$d/$fn")) throw new RuntimeException('gagal menyimpan video');
    $title = trim(preg_replace('/[_\-]+/', ' ', pathinfo($name, PATHINFO_FILENAME)) ?? '');
    $m = ['id' => $id, 'user' => $user, 'kind' => 'upload', 'url' => '', 'platform' => 'upload', 'status' => 'ready', 'created' => time(),
          'file' => $fn, 'bytes' => (int)filesize("$d/$fn"), 'title' => mb_substr($title, 0, 300), 'caption' => '', 'hashtags' => '',
          'uploader' => '', 'uploader_name' => '', 'info' => true] + $p;
    rc_meta_save($id, $m);
    return rc_src_public($m);
}

// ── Musik ──
function rc_music_clear(string $d): void { foreach (glob("$d/music.*") ?: [] as $f) @unlink($f); }
function rc_music_upload(string $srcId, string $field, string $user): array {
    if (!rc_owned($srcId, $user)) throw new InvalidArgumentException('video sumber tidak ditemukan');
    rc_need('ffprobe');
    [$tmp, $name, $mime] = rc_upload_tmp($field);
    if (!isset(RC_AUDIO_EXT[$mime])) throw new InvalidArgumentException("Format audio tidak didukung ($mime). Pakai MP3, M4A, WAV, atau OGG.");
    if (filesize($tmp) > 60 * 1048576) throw new InvalidArgumentException('File audio lebih besar dari 60 MB.');
    $p = rc_probe($tmp);
    if (!$p['audio']) throw new InvalidArgumentException('File ini tidak berisi audio.');
    $d = (string)rc_path($srcId); rc_music_clear($d);
    $fn = 'music.' . RC_AUDIO_EXT[$mime];
    if (!move_uploaded_file($tmp, "$d/$fn")) throw new RuntimeException('gagal menyimpan audio');
    @file_put_contents("$d/music.json", json_encode(['status' => 'ready', 'from' => 'upload', 'file' => $fn, 'duration' => $p['duration'],
        'name' => mb_substr(pathinfo($name, PATHINFO_FILENAME) ?: 'Audio unggahan', 0, 120), 'at' => time()], JSON_UNESCAPED_UNICODE), LOCK_EX);
    return rc_src_public((array)rc_meta($srcId));
}
function rc_music_link(string $srcId, string $url, string $user): array {
    if (!rc_owned($srcId, $user)) throw new InvalidArgumentException('video sumber tidak ditemukan');
    $url = trim($url);
    if (rc_platform($url) === null) throw new InvalidArgumentException('Link audio harus video Instagram, TikTok, atau YouTube (https://…).');
    rc_need('yt-dlp', 'ffmpeg', 'ffprobe');
    if (rc_running_count($user) >= RC_MAX_JOBS) throw new InvalidArgumentException('Masih ada ' . RC_MAX_JOBS . ' proses berjalan. Tunggu salah satunya selesai dulu.');
    $d = (string)rc_path($srcId); rc_music_clear($d);
    @file_put_contents("$d/music.json", json_encode(['status' => 'downloading', 'from' => 'link', 'url' => $url, 'name' => '', 'at' => time()], JSON_UNESCAPED_UNICODE), LOCK_EX);
    $cmd = rc_ytdlp_base() . ' --write-info-json --max-filesize 100M --match-filter ' . escapeshellarg('duration<=?' . rc_max_seconds())
         . ' -f ' . escapeshellarg('ba/b') . ' -x --audio-format m4a -o ' . escapeshellarg("$d/music.%(ext)s") . ' -- ' . escapeshellarg($url);
    rc_bg($cmd, "$d/music.log", "$d/music.rc");
    return rc_src_public((array)rc_meta($srcId));
}
function rc_music_delete(string $srcId, string $user): array {
    if (!rc_owned($srcId, $user)) throw new InvalidArgumentException('video sumber tidak ditemukan');
    rc_music_clear((string)rc_path($srcId));
    return rc_src_public((array)rc_meta($srcId));
}
function rc_music_file(string $d): ?string {
    $mu = is_file("$d/music.json") ? json_decode((string)@file_get_contents("$d/music.json"), true) : null;
    if (!is_array($mu) || ($mu['status'] ?? '') !== 'ready') return null;
    $f = $d . '/' . basename((string)($mu['file'] ?? ''));
    return is_file($f) ? $f : null;
}

// ── Render ──
/**
 * Susun perintah ffmpeg. Fungsi murni (tanpa efek samping) supaya mudah diuji.
 * $o: ffmpeg, src, duration, audio(bool), W, H, mode('cover'|'overlay'), cover(path|null), cover_sec, overlay(path|null),
 *     rect{x,y,w,h}, win{x,y,w,h}, blur(bool), fit('crop'|'blur'), music(path|null), music_start, orig_vol(0..2), music_vol(0..2), out, prog,
 *     logo(path|null): logo kanan-atas di atas video utama saja (bukan di cover maupun bumper),
 *     cut_end (detik akhir video sumber yang dibuang, mis. bumper out lama), bumper(path|null) + bumper_dur (klip penutup, tampil sendirian tanpa overlay)
 */
function rc_ffmpeg_cmd(array $o): string {
    $e = 'escapeshellarg';
    $even = fn($n): int => max(2, (int)(round(((float)$n) / 2) * 2));
    $W = $even($o['W']); $H = $even($o['H']);
    $cut = max(0.0, (float)($o['cut_end'] ?? 0));
    $T = max(0.2, (float)$o['duration'] - $cut);
    // potong akhir video sumber (gambar + suara) langsung di input, jadi semua filter di bawah hanya melihat bagian yang dipakai
    $in = [($cut > 0 ? '-t ' . sprintf('%.3f', $T) . ' ' : '') . '-i ' . $e($o['src'])]; $n = 1; $f = [];
    $blurR = fn(int $w, int $h): int => max(2, min(24, intdiv(min($w, $h), 6)));

    if ($o['mode'] === 'overlay' && !empty($o['overlay'])) {
        $r = $o['rect'];
        $rw = min(8000, $even($r['w'])); $rh = min(8000, $even($r['h'])); $rx = (int)round($r['x']); $ry = (int)round($r['y']);
        $f[] = "color=c=black:s={$W}x{$H}:r=30[base]";
        if (!empty($o['blur'])) {
            $w = $o['win'];
            $wx = max(0, min($W - 2, (int)round($w['x']))); $wy = max(0, min($H - 2, (int)round($w['y'])));
            $ww = $even(min($W - $wx, max(2, $w['w']))); $wh = $even(min($H - $wy, max(2, $w['h'])));
            $br = $blurR($ww, $wh);
            $f[] = '[0:v]fps=30,split=2[s1][s2]';
            $f[] = "[s1]scale={$ww}:{$wh}:force_original_aspect_ratio=increase,crop={$ww}:{$wh},boxblur={$br}:2[bgv]";
            $f[] = "[s2]scale={$rw}:{$rh}[fg]";
            $f[] = "[base][bgv]overlay={$wx}:{$wy}:shortest=1[b1]";
            $f[] = "[b1][fg]overlay={$rx}:{$ry}[b2]";
        } else {
            $f[] = "[0:v]fps=30,scale={$rw}:{$rh}[fg]";
            $f[] = "[base][fg]overlay={$rx}:{$ry}:shortest=1[b2]";
        }
        $in[] = '-i ' . $e($o['overlay']);
        $f[] = "[b2][{$n}:v]overlay=0:0,setsar=1,format=yuv420p[vm]"; $n++;
    } elseif (($o['fit'] ?? 'crop') === 'blur') {
        $br = $blurR($W, $H);
        $f[] = '[0:v]fps=30,split=2[s1][s2]';
        $f[] = "[s1]scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},boxblur={$br}:2[bgv]";
        $f[] = "[s2]scale={$W}:{$H}:force_original_aspect_ratio=decrease[fg]";
        $f[] = '[bgv][fg]overlay=(W-w)/2:(H-h)/2,setsar=1,format=yuv420p[vm]';
    } else {
        $f[] = "[0:v]fps=30,scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},setsar=1,format=yuv420p[vm]";
    }

    if (!empty($o['logo'])) {                            // logo iotomagz: menempel di sudut kanan-atas sepanjang video utama
        $b = RC_LOGO_BOX; $s = min($W / 1080, $H / 1080);
        $lw = $even($b['w'] * $s); $lh = $even($b['h'] * $s); $ly = (int)round($b['y'] * $s);
        $in[] = '-i ' . $e($o['logo']);
        $f[] = "[{$n}:v]crop={$b['w']}:{$b['h']}:{$b['x']}:{$b['y']},scale={$lw}:{$lh}[lg]"; $n++;
        $f[] = "[vm][lg]overlay=W-w:{$ly},format=yuv420p[vml]";
        $vmain = 'vml';
    } else $vmain = 'vm';
    $D = 0.0; $vout = $vmain;
    if ($o['mode'] === 'cover' && !empty($o['cover']) && (float)$o['cover_sec'] > 0) {   // cover_sec 0 = tanpa delay (tanpa cover di awal)
        $D = max(0.5, min(10.0, (float)$o['cover_sec']));
        $in[] = '-loop 1 -framerate 30 -t ' . sprintf('%.3f', $D) . ' -i ' . $e($o['cover']);
        $f[] = "[{$n}:v]fps=30,scale={$W}:{$H},setsar=1,format=yuv420p[vc]"; $n++;
        $f[] = "[vc][{$vmain}]concat=n=2:v=1:a=0[vout]"; $vout = 'vout';
    }
    $B = 0.0;
    if (!empty($o['bumper'])) {                          // bumper out: disambung setelah video, tanpa judul/frame di atasnya
        $B = max(0.5, min(30.0, (float)($o['bumper_dur'] ?? 5)));
        $in[] = '-t ' . sprintf('%.3f', $B) . ' -i ' . $e($o['bumper']);
        $f[] = "[{$n}:v]fps=30,scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},setsar=1,format=yuv420p[vb]"; $n++;
        $f[] = "[{$vout}][vb]concat=n=2:v=1:a=0[vend]"; $vout = 'vend';
    }
    $total = $T + $D + $B; $tt = sprintf('%.3f', $total);

    $fmt = 'aformat=sample_fmts=fltp:sample_rates=44100:channel_layouts=stereo';
    $ov = max(0.0, min(2.0, (float)($o['orig_vol'] ?? 1))); $mv = max(0.0, min(2.0, (float)($o['music_vol'] ?? 1)));
    $hasO = !empty($o['audio']) && $ov > 0; $hasM = !empty($o['music']) && $mv > 0;
    if ($hasM) {
        $in[] = '-stream_loop -1 -ss ' . sprintf('%.3f', max(0.0, (float)($o['music_start'] ?? 0))) . ' -i ' . $e($o['music']);
        $mi = $n; $n++;
    }
    if ($hasO) {
        $ms = (int)round($D * 1000);
        $f[] = "[0:a]{$fmt},volume=" . sprintf('%.2f', $ov) . ($ms > 0 ? ",adelay={$ms}|{$ms}" : '') . (($hasM || $B > 0) ? ",apad,atrim=0:{$tt}" : '') . '[a0]';
    }
    if ($hasM) $f[] = "[{$mi}:a]{$fmt},volume=" . sprintf('%.2f', $mv) . ",atrim=0:{$tt},asetpts=PTS-STARTPTS[a1]";
    if ($hasO && $hasM) { $f[] = '[a0][a1]amix=inputs=2:duration=longest:dropout_transition=0,volume=2[aout]'; $amap = '[aout]'; }
    elseif ($hasO) $amap = '[a0]';
    elseif ($hasM) $amap = '[a1]';
    else { $in[] = '-f lavfi -t ' . $tt . ' -i anullsrc=r=44100:cl=stereo'; $amap = $n . ':a'; $n++; }

    // Batas ukuran hasil (default 90 MB, di bawah batas upload 100 MB Cloudflare): bitrate video dibatasi menurut durasi total.
    // Kualitas tetap CRF 24; maxrate hanya menahan lonjakan, jadi video pendek tidak menjadi lebih buruk.
    $abr = 128;
    $maxMb = max(10.0, (float)($o['max_mb'] ?? rc_cfg('recreate_out_max_mb', 90)));
    $vmax = (int)max(800, min(4000, floor(($maxMb * 8388) / max(1.0, (float)$total) - $abr - 40)));
    return $e($o['ffmpeg']) . ' -y -hide_banner -loglevel error -nostats ' . implode(' ', $in)
         . ' -filter_complex ' . $e(implode(';', $f)) . ' -map ' . $e("[$vout]") . ' -map ' . $e($amap)
         . ' -c:v libx264 -preset veryfast -crf 24 -maxrate ' . $vmax . 'k -bufsize ' . (2 * $vmax) . 'k -pix_fmt yuv420p -r 30 -c:a aac -b:a ' . $abr . 'k -ar 44100 -movflags +faststart'
         . ' -t ' . $tt . ' -progress ' . $e($o['prog']) . ' ' . $e($o['out']);
}
function rc_num($v, float $min, float $max, float $def): float { return is_numeric($v) ? max($min, min($max, (float)$v)) : $def; }
function rc_box($v): array {
    $v = is_array($v) ? $v : [];
    return ['x' => rc_num($v['x'] ?? 0, -20000, 20000, 0), 'y' => rc_num($v['y'] ?? 0, -20000, 20000, 0),
            'w' => rc_num($v['w'] ?? 0, 2, 20000, 1080), 'h' => rc_num($v['h'] ?? 0, 2, 20000, 1920)];
}
/** Simpan gambar unggahan (overlay PNG / cover JPG) setelah memastikan benar-benar gambar dengan ukuran wajar. */
function rc_take_image(string $field, string $dest, array $mimes): bool {
    if (empty($_FILES[$field]) || (int)($_FILES[$field]['error'] ?? 4) === UPLOAD_ERR_NO_FILE) return false;
    [$tmp, , $mime] = rc_upload_tmp($field);
    if (!in_array($mime, $mimes, true)) throw new InvalidArgumentException("gambar $field tidak valid ($mime)");
    $sz = @getimagesize($tmp);
    if (!$sz || $sz[0] < 16 || $sz[1] < 16 || $sz[0] > 4096 || $sz[1] > 4096 || filesize($tmp) > 25 * 1048576) throw new InvalidArgumentException("gambar $field tidak valid");
    if (!move_uploaded_file($tmp, $dest)) throw new RuntimeException('gagal menyimpan gambar');
    return true;
}
function rc_render_start(string $srcId, array $in, string $user): array {
    $src = rc_owned($srcId, $user);
    if (!$src) throw new InvalidArgumentException('video sumber tidak ditemukan (mungkin sudah terhapus otomatis setelah ' . (int)(RC_TTL_SRC / 3600) . ' jam). Proses ulang videonya di Langkah 1.');
    $src = rc_src_refresh($srcId) ?? $src;
    if (($src['status'] ?? '') !== 'ready') throw new InvalidArgumentException('video sumber belum siap');
    rc_need('ffmpeg', 'ffprobe');
    if (rc_running_count($user) >= RC_MAX_JOBS) throw new InvalidArgumentException('Masih ada ' . RC_MAX_JOBS . ' proses berjalan. Tunggu salah satunya selesai dulu.');
    $sd = (string)rc_path($srcId); $file = $sd . '/' . basename((string)$src['file']);
    if (!is_file($file)) throw new InvalidArgumentException('file video sumber hilang');

    $mode = ($in['mode'] ?? '') === 'overlay' ? 'overlay' : 'cover';
    $W = (int)rc_num($in['W'] ?? 1080, 320, 1920, 1080); $H = (int)rc_num($in['H'] ?? 1920, 320, 1920, 1920);
    $id = rc_new_id('out'); $d = (string)rc_path($id); @mkdir($d, 0750, true);
    try {
        $hasOv = rc_take_image('overlay', "$d/overlay.png", ['image/png']);
        $hasCv = rc_take_image('cover', "$d/cover.jpg", ['image/jpeg', 'image/png']);
        if ($mode === 'overlay' && !$hasOv) throw new InvalidArgumentException('gambar overlay judul tidak terkirim');
        $music = !empty($in['use_music']) ? rc_music_file($sd) : null;
        $title = mb_substr(trim(preg_replace('/\s+/u', ' ', str_replace('*', '', (string)($in['title'] ?? ''))) ?? ''), 0, 140);
        // Bumper out iotomagz: 'add' = disambung di akhir; 'replace' = buang N detik terakhir video sumber (bumper out lamanya) lalu sambung.
        $bm = in_array($in['bumper'] ?? '', ['add', 'replace'], true) ? (string)$in['bumper'] : '';
        if ($bm !== '' && !is_file(RC_BUMPER)) throw new InvalidArgumentException('file bumper out tidak ada di server (app/assets/ioto-bumper.mp4)');
        $bdur = 0.0; if ($bm !== '') { try { $bdur = (float)rc_probe(RC_BUMPER)['duration']; } catch (Throwable $e) {} if ($bdur <= 0) $bdur = 5.0; }
        // Logo iotomagz di atas video utama (mode cover; di mode overlay logonya sudah ada di gambar overlay).
        $logo = !empty($in['logo']) && $mode === 'cover';
        if ($logo && !is_file(RC_LOGO)) throw new InvalidArgumentException('file logo tidak ada di server (app/assets/ioto-logo.png)');
        $cut = $bm === 'replace' ? rc_num($in['cut_end'] ?? 0, 0, max(0.0, (float)$src['duration'] - 1.0), 0) : 0.0;
        $opts = ['ffmpeg' => rc_bin('ffmpeg'), 'src' => $file, 'cut_end' => $cut, 'logo' => $logo ? RC_LOGO : null, 'bumper' => $bm !== '' ? RC_BUMPER : null, 'bumper_dur' => $bdur, 'duration' => (float)$src['duration'], 'audio' => !empty($src['audio']),
                 'W' => $W, 'H' => $H, 'mode' => $mode, 'cover' => $hasCv ? "$d/cover.jpg" : null, 'cover_sec' => rc_num($in['cover_sec'] ?? 2.5, 0, 10, 2.5),
                 'overlay' => $hasOv ? "$d/overlay.png" : null, 'rect' => rc_box($in['rect'] ?? null), 'win' => rc_box($in['win'] ?? null),
                 'blur' => !empty($in['blur']), 'fit' => ($in['fit'] ?? '') === 'blur' ? 'blur' : 'crop',
                 'music' => $music, 'music_start' => rc_num($in['music_start'] ?? 0, 0, 3600, 0),
                 'orig_vol' => rc_num($in['orig_vol'] ?? 100, 0, 200, 100) / 100, 'music_vol' => rc_num($in['music_vol'] ?? 80, 0, 200, 80) / 100,
                 'out' => "$d/out.mp4", 'prog' => "$d/prog.txt"];
        $total = max(0.2, (float)$src['duration'] - $cut) + (($mode === 'cover' && $hasCv) ? (float)$opts['cover_sec'] : 0.0) + $bdur;
        rc_meta_save($id, ['id' => $id, 'user' => $user, 'src' => $srcId, 'status' => 'rendering', 'created' => time(), 'total' => $total,
                           'title' => $title !== '' ? $title : ((string)($src['title'] ?? '') ?: 'Video tanpa judul'), 'mode' => $mode, 'music' => $music !== null,
                           'source_url' => (string)($src['url'] ?? ''), 'platform' => (string)($src['platform'] ?? ''), 'uploader' => (string)($src['uploader'] ?? '')]);
        $thumb = escapeshellarg(rc_bin('ffmpeg')) . ' -y -hide_banner -loglevel error -ss ' . sprintf('%.2f', min(1.0, $total / 2))
               . ' -i ' . escapeshellarg("$d/out.mp4") . ' -frames:v 1 -vf scale=360:-2 ' . escapeshellarg("$d/thumb.jpg");
        rc_bg(rc_ffmpeg_cmd($opts), "$d/render.log", "$d/render.rc", $thumb);
    } catch (Throwable $e) { rc_rmdir($d); throw $e; }
    return rc_job_public((array)rc_meta($id));
}
function rc_job_refresh(string $id): ?array {
    $m = rc_meta($id); if (!$m) return null;
    if (($m['status'] ?? '') !== 'rendering') return $m;
    $d = (string)rc_path($id);
    if (is_file("$d/render.rc")) {
        $rc = (int)trim((string)@file_get_contents("$d/render.rc"));
        if ($rc === 0 && is_file("$d/out.mp4") && filesize("$d/out.mp4") > 1000) {
            $m['status'] = 'done'; $m['bytes'] = (int)filesize("$d/out.mp4"); $m['done_at'] = time();
            foreach (['overlay.png', 'cover.jpg', 'prog.txt'] as $f) @unlink("$d/$f");
        } else { $m['status'] = 'failed'; $m['error'] = rc_log_error("$d/render.log"); @unlink("$d/out.mp4"); }
        rc_meta_save($id, $m);
    } elseif (time() - (int)$m['created'] > RC_STALE) { $m['status'] = 'failed'; $m['error'] = 'render macet (melewati batas waktu)'; rc_meta_save($id, $m); }
    return $m;
}
function rc_job_public(array $m): array {
    $d = (string)rc_path((string)($m['id'] ?? '')); $pct = 0;
    if (($m['status'] ?? '') === 'done') $pct = 100;
    elseif (($m['status'] ?? '') === 'rendering' && is_file("$d/prog.txt")) {
        $t = (string)@file_get_contents("$d/prog.txt", false, null, max(0, (int)filesize("$d/prog.txt") - 1500));
        if (preg_match_all('/out_time_(?:us|ms)=(\d+)/', $t, $mm) && (float)($m['total'] ?? 0) > 0)
            $pct = (int)max(1, min(99, round(((float)end($mm[1]) / 1e6) / (float)$m['total'] * 100)));
    }
    $exp = (int)($m['created'] ?? 0) + RC_TTL;
    return ['id' => (string)($m['id'] ?? ''), 'status' => (string)($m['status'] ?? ''), 'progress' => $pct, 'title' => (string)($m['title'] ?? ''),
            'bytes' => (int)($m['bytes'] ?? 0), 'duration' => round((float)($m['total'] ?? 0), 1), 'created' => (int)($m['created'] ?? 0),
            'expires' => $exp, 'left' => max(0, $exp - time()), 'error' => (string)($m['error'] ?? ''), 'mode' => (string)($m['mode'] ?? ''),
            'music' => !empty($m['music']), 'platform' => (string)($m['platform'] ?? ''), 'uploader' => (string)($m['uploader'] ?? ''),
            'thumb' => is_file("$d/thumb.jpg")];
}
function rc_list(string $user): array {
    $out = [];
    foreach (glob(rc_root() . '/out/out_*', GLOB_ONLYDIR) ?: [] as $d) {
        $id = basename($d); $m = rc_job_refresh($id);
        if (!$m || ($m['user'] ?? '') !== $user) continue;
        $out[] = rc_job_public($m);
    }
    usort($out, fn($a, $b) => $b['created'] <=> $a['created']);
    return $out;
}
function rc_delete(string $id, string $user): bool {
    if (!rc_owned($id, $user)) return false;
    rc_rmdir((string)rc_path($id));
    return true;
}
/** Hapus video sumber yang lebih tua dari 30 jam dan hasil render yang lebih tua dari 3 hari (semua pengguna). Dipanggil cron dan saat daftar dibuka. */
function rc_purge(): int {
    $n = 0; $now = time();
    foreach (['src', 'out'] as $k) foreach (glob(rc_root() . "/$k/{$k}_*", GLOB_ONLYDIR) ?: [] as $d) {
        $m = json_decode((string)@file_get_contents("$d/meta.json"), true);
        $at = is_array($m) ? (int)($m['created'] ?? 0) : (int)@filemtime($d);
        if ($at > 0 && $now - $at > ($k === 'src' ? RC_TTL_SRC : RC_TTL)) { rc_rmdir($d); $n++; }
    }
    return $n;
}
/** Kirim file dengan dukungan Range (dibutuhkan <video> untuk geser waktu). */
function rc_serve(string $path, string $mime, ?string $download = null): never {
    $size = (int)filesize($path); $start = 0; $end = $size - 1;
    header('Content-Type: ' . $mime); header('Accept-Ranges: bytes'); header('Cache-Control: private, max-age=600'); header('X-Content-Type-Options: nosniff');
    if ($download !== null) header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $download) . '"');
    if (preg_match('/bytes=(\d*)-(\d*)/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $start = max(0, $size - (int)$m[2]);
        else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
        if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206); header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Length: ' . ($end - $start + 1));
    while (ob_get_level() > 0) ob_end_clean();
    $fh = fopen($path, 'rb'); if (!$fh) exit;
    fseek($fh, $start); $left = $end - $start + 1;
    while ($left > 0 && !feof($fh)) { $buf = (string)fread($fh, (int)min(262144, $left)); if ($buf === '') break; echo $buf; $left -= strlen($buf); flush(); }
    fclose($fh); exit;
}
