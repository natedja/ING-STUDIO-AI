<?php
declare(strict_types=1);
// API Recreate Video (logika di app/libraries/recreate_lib.php). Semua aksi hanya untuk pengguna login; data tiap pengguna terpisah.
// GET  ?a=tools                      → program yang tersedia di server (exec, ffmpeg, ffprobe, ytdlp) + batas ukuran/durasi
// GET  ?a=src&id=…                   → status unduhan + info video sumber (judul, caption, hashtag, akun, musik)
// GET  ?a=job&id=…                   → status & persen render
// GET  ?a=list                       → daftar hasil render milik sendiri (sementara, 3 hari)
// GET  ?a=file&id=…&k=video|music|out|thumb[&dl=1]   → berkas (mendukung Range)
// POST ?a=fetch {url}                → mulai unduh video dari link (latar belakang)
// POST ?a=upload (form: video)       → unggah file video sendiri sebagai sumber
// POST ?a=music_upload (form: id, audio) | ?a=music_link {id, url} | ?a=music_delete {id}
// POST ?a=render (form: id, opts=JSON, overlay=PNG?, cover=JPG?)  → mulai render (latar belakang)
// POST ?a=delete {id}                → hapus satu hasil render / sumber
require __DIR__ . '/../../app/bootstrap.php';
require APP_DIR . '/libraries/recreate_lib.php';
$me = require_login(true);
$user = (string)$me['username'];
session_write_close();   // unduhan/putar video tidak boleh menahan sesi permintaan lain
$a = (string)($_GET['a'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && !csrf_ok()) json_out(['error' => 'Token tidak valid, muat ulang halaman.'], 419);

try {
    if (!$post) {
        $id = (string)($_GET['id'] ?? '');
        if ($a === 'tools') json_out(rc_tools() + ['max_mb' => (int)(rc_max_bytes() / 1048576), 'max_minutes' => (int)(rc_max_seconds() / 60), 'ttl_days' => (int)(RC_TTL / 86400), 'ttl_src_hours' => (int)(RC_TTL_SRC / 3600), 'bumper' => is_file(RC_BUMPER) && in_array('frame', styles_allowed_for($me), true)]);
        if ($a === 'src') {
            if (!rc_owned($id, $user)) json_out(['error' => 'Video sumber tidak ditemukan'], 404);
            json_out(rc_src_public((array)rc_src_refresh($id)));
        }
        if ($a === 'job') {
            if (!rc_owned($id, $user)) json_out(['error' => 'Proses tidak ditemukan'], 404);
            json_out(rc_job_public((array)rc_job_refresh($id)));
        }
        if ($a === 'list') { rc_purge(); json_out(['items' => rc_list($user), 'now' => time()]); }
        if ($a === 'file') {
            $m = rc_owned($id, $user); $d = (string)rc_path($id); $k = (string)($_GET['k'] ?? '');
            $f = null; $mime = 'application/octet-stream'; $name = null;
            if ($m && str_starts_with($id, 'src_')) {
                if ($k === 'video' && !empty($m['file'])) { $f = $d . '/' . basename((string)$m['file']); }
                if ($k === 'music') $f = rc_music_file($d);
            } elseif ($m && str_starts_with($id, 'out_')) {
                if ($k === 'out' && ($m['status'] ?? '') === 'done') { $f = "$d/out.mp4"; $name = (preg_replace('/[^A-Za-z0-9]+/', '-', (string)($m['title'] ?? '')) ?: 'recreate') . '.mp4'; }
                if ($k === 'thumb') $f = "$d/thumb.jpg";
            }
            if ($f === null || !is_file($f)) json_out(['error' => 'File tidak ditemukan'], 404);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f) ?: $mime;
            if (!preg_match('~^(video|audio|image)/~', $mime)) $mime = 'application/octet-stream';
            rc_serve($f, $mime, isset($_GET['dl']) ? ($name ?? basename($f)) : null);
        }
        json_out(['error' => 'Aksi tidak dikenal'], 400);
    }

    @set_time_limit(300);
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && !$_POST && !$_FILES && in_array($a, ['upload', 'music_upload', 'render'], true))
        json_out(['error' => 'Ukuran upload melebihi post_max_size PHP. Naikkan post_max_size dan upload_max_filesize di pengaturan PHP server.'], 413);
    if ($a === 'upload') json_out(rc_src_upload('video', $user));
    if ($a === 'music_upload') json_out(rc_music_upload((string)($_POST['id'] ?? ''), 'audio', $user));
    if ($a === 'render') {
        $opts = json_decode((string)($_POST['opts'] ?? ''), true);
        // Bumper out adalah bagian dari desain iotomagz: hanya akun yang diberi gaya itu (kunci 'frame') yang boleh memakainya.
        if (is_array($opts) && (($opts['bumper'] ?? '') !== '' || !empty($opts['logo'])) && !in_array('frame', styles_allowed_for($me), true))
            json_out(['error' => 'Logo dan bumper out iotomagz hanya untuk akun yang diberi akses gaya desain iotomagz.'], 403);
        json_out(rc_render_start((string)($_POST['id'] ?? ''), is_array($opts) ? $opts : [], $user));
    }
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in)) $in = [];
    if ($a === 'fetch') { $r = rc_src_start((string)($in['url'] ?? ''), $user); Logger::audit('recreate.fetch', ['id' => $r['id'], 'url' => $r['url']], $user); json_out($r); }
    if ($a === 'music_link') json_out(rc_music_link((string)($in['id'] ?? ''), (string)($in['url'] ?? ''), $user));
    if ($a === 'music_delete') json_out(rc_music_delete((string)($in['id'] ?? ''), $user));
    if ($a === 'delete') json_out(['deleted' => rc_delete((string)($in['id'] ?? ''), $user)]);
    json_out(['error' => 'Aksi tidak dikenal'], 400);
} catch (InvalidArgumentException $e) {
    json_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    Logger::error('recreate api: ' . $e->getMessage());
    json_out(['error' => 'Kesalahan server: ' . mb_substr($e->getMessage(), 0, 200)], 500);
}
