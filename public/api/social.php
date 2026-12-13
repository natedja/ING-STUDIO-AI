<?php
declare(strict_types=1);
// API akun, antrean & pengiriman (lintas platform).  GET ?a=accounts | ?a=list
// GET ?a=shares&id=N (kandidat + penerima akses)  POST ?a=share {id, usernames[]} (atur siapa yang boleh memakai akun)
// POST (JSON) ?a=create | ?a=cancel | ?a=disconnect | ?a=send_now | ?a=retry | ?a=run_due   (kirim tanpa menunggu cron)
// POST (JSON) ?a=delete {id} (hapus satu histori) | ?a=clear_history {status: all|sent|failed|cancelled} (hapus massal histori)
// Aksi khusus platform ada di api/social/<platform>.php — pemilih halaman & diagnostik Meta: api/social/facebook.php?a=pages|pages_save|pages_cancel|pages_refresh|diag
require __DIR__ . '/../../app/bootstrap.php';
require APP_DIR . '/social_lib.php';
$me = require_login(true);
$a = (string)($_GET['a'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && !csrf_ok()) json_out(['error' => 'Token tidak valid, muat ulang halaman.'], 419);
$db = db();

try {
    if (!$post && $a === 'accounts') {
        $c = social_cfg();
        // Daftar akun TIDAK boleh ikut gagal/kosong hanya karena kolom tambahan (api, token_exp) belum ada atau
        // file belum sepaket: coba versi lengkap dulu, kalau error pakai kolom dasar (akun & token tetap utuh di database).
        // Isolasi: pengguna/admin hanya melihat akun yang ia hubungkan sendiri; Administrator Utama melihat semuanya.
        [$scope, $sp] = social_scope($me, 'a');
        $rows = null;
        try {
            $cols = (function_exists('social_ensure_cols') && social_ensure_cols()) ? ', a.api, a.token_exp' : '';
            $q = $db->prepare("SELECT a.id, a.platform, a.name, a.connected_by, a.created_at$cols FROM social_accounts a WHERE $scope ORDER BY a.platform, a.name");
            $q->execute($sp);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            Logger::error('social accounts (lengkap): ' . $e->getMessage());
        }
        if ($rows === null) {
            $q = $db->prepare("SELECT a.id, a.platform, a.name, a.connected_by, a.created_at FROM social_accounts a WHERE $scope ORDER BY a.platform, a.name");
            $q->execute($sp);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        }
        // Info berbagi: pemilik/Administrator Utama melihat siapa saja yang diberi akses (can_share + shared_with);
        // user yang diberi akses melihat akunnya bertanda shared (dibagikan oleh pemiliknya).
        $mine = (string)$me['username'];
        $sh = [];
        if (social_ensure_access()) foreach ($db->query('SELECT account_id, username FROM social_account_access ORDER BY username')->fetchAll(PDO::FETCH_ASSOC) as $r) $sh[(int)$r['account_id']][] = $r['username'];
        foreach ($rows as &$r) {
            $own = social_is_super($me) || (string)$r['connected_by'] === $mine;
            $r['can_share'] = $own;
            $r['shared'] = !$own;                                   // akun ini milik orang lain, dipakai lewat akses yang diberikan
            if ($own) $r['shared_with'] = $sh[(int)$r['id']] ?? [];
        }
        unset($r);
        json_out([
            'accounts' => $rows,
            'ig_login' => ($c['ig_app_id'] ?? '') !== '' && ($c['ig_app_secret'] ?? '') !== '',   // true → Instagram dihubungkan langsung (tanpa Facebook Page)
            'threads_login' => ($c['threads_app_id'] ?? '') !== '' && ($c['threads_app_secret'] ?? '') !== '',   // true → tombol Hubungkan Threads aktif
            'x_login' => ($c['x_client_id'] ?? '') !== '' && ($c['x_client_secret'] ?? '') !== '',   // true → tombol Hubungkan X aktif
            'youtube_login' => ($c['yt_client_id'] ?? '') !== '' && ($c['yt_client_secret'] ?? '') !== '',   // true → tombol Hubungkan YouTube aktif
            'tiktok_login' => ($c['tiktok_client_key'] ?? '') !== '' && ($c['tiktok_client_secret'] ?? '') !== '',   // true → tombol Hubungkan TikTok aktif
        ]);
    }
    if (!$post && $a === 'list') {
        // Tanpa cron, jadwal tetap terkirim: kirim yang sudah waktunya saat halaman antrean dibuka.
        // Pakai &auto=0 untuk melewatinya (dipakai saat pengujian / pemuatan berulang).
        $auto = (($_GET['auto'] ?? '1') === '0') ? ['skipped' => true, 'reason' => 'dimatikan lewat parameter'] : social_autotick();
        json_out(social_queue($db, 100, $me) + ['auto' => $auto]);
    }
    // Kandidat penerima akses untuk satu atau beberapa akun (?id=N atau ?ids=1,2,3). Hanya pemilik akun / Administrator Utama.
    // shared_with = username yang sudah punya akses ke SEMUA akun yang dipilih (irisan).
    if (!$post && $a === 'shares') {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? $_GET['id'] ?? ''))))));
        if (!$ids) json_out(['error' => 'Pilih minimal satu akun'], 400);
        $owners = []; $common = null;
        foreach ($ids as $id) {
            if (!social_can_share($me, $id)) json_out(['error' => 'Akun tidak ditemukan'], 404);
            $o = $db->prepare('SELECT connected_by FROM social_accounts WHERE id=?'); $o->execute([$id]);
            $owners[] = (string)$o->fetchColumn();
            $sw = social_shared_with($id);
            $common = $common === null ? $sw : array_values(array_intersect($common, $sw));
        }
        $owners = array_values(array_unique($owners));
        $cand = $db->query("SELECT username, role FROM users WHERE active=1 AND role <> 'superadmin' ORDER BY FIELD(role,'admin','user'), username")->fetchAll(PDO::FETCH_ASSOC);
        // Kalau hanya satu pemilik, dia tidak ditawarkan sebagai penerima (sudah punya akses penuh).
        if (count($owners) === 1) $cand = array_values(array_filter($cand, fn($u) => $u['username'] !== $owners[0]));
        json_out(['owner' => $owners[0], 'owners' => $owners, 'users' => $cand, 'shared_with' => $common ?? []]);
    }
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in)) $in = [];
    // Atur penerima akses untuk satu/beberapa akun. mode 'replace' (bawaan) = daftar akun menjadi persis yang dicentang;
    // 'add' = hanya menambahkan yang dicentang tanpa menghapus akses yang sudah ada (untuk bagikan massal).
    // Username yang tidak valid / pemilik sendiri / superadmin dibuang. Kalau ada akun yang bukan hak $me, seluruh permintaan ditolak.
    if ($post && $a === 'share') {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [$in['id'] ?? 0])))));
        $mode = ($in['mode'] ?? 'replace') === 'add' ? 'add' : 'replace';
        if (!$ids) json_out(['error' => 'Pilih minimal satu akun'], 400);
        foreach ($ids as $id) if (!social_can_share($me, $id)) json_out(['error' => 'Akun tidak ditemukan'], 404);
        $want = array_values(array_unique(array_filter(array_map(fn($u) => strtolower(trim((string)$u)), (array)($in['usernames'] ?? [])))));
        $valid = [];
        if ($want) {
            $ph = implode(',', array_fill(0, count($want), '?'));
            $q = $db->prepare("SELECT username FROM users WHERE active=1 AND role <> 'superadmin' AND username IN ($ph)");
            $q->execute($want);
            $valid = $q->fetchAll(PDO::FETCH_COLUMN);
        }
        $cancelled = 0; $result = [];
        foreach ($ids as $id) {
            $o = $db->prepare('SELECT connected_by, name FROM social_accounts WHERE id=?'); $o->execute([$id]);
            $acc = $o->fetch(PDO::FETCH_ASSOC);
            $for = array_values(array_filter($valid, fn($u) => $u !== (string)$acc['connected_by']));
            $before = social_shared_with($id);
            $final = $mode === 'add' ? array_values(array_unique(array_merge($before, $for))) : $for;
            social_set_shares($id, $final, (string)$me['username']);
            // Yang dicabut: jadwal MENUNGGU buatan mereka ke akun ini dibatalkan supaya tidak terkirim lewat akses yang sudah hilang.
            $n = 0;
            foreach (array_diff($before, $final) as $u) {
                $c = $db->prepare("UPDATE scheduled_posts SET status='cancelled' WHERE account_id=? AND created_by=? AND status='pending'");
                $c->execute([$id, $u]); $n += $c->rowCount();
            }
            $cancelled += $n; $result[$id] = $final;
            Logger::audit('social.share', ['account_id' => $id, 'account' => $acc['name'], 'mode' => $mode, 'shared_with' => $final, 'cancelled_pending' => $n], $me['username']);
        }
        json_out(['ok' => true, 'accounts' => count($ids), 'shared' => $result, 'cancelled' => $cancelled]);
    }
    if ($post && $a === 'create') {
        $ids = social_schedule(
            array_map('intval', (array)($in['pool_ids'] ?? [])), array_map('intval', (array)($in['account_ids'] ?? [])),
            (int)($in['start'] ?? 0), (int)($in['interval'] ?? 0), $me['username'], (array)($in['x_captions'] ?? []), $me,
            ['tiktok_music' => !empty($in['tiktok_music'])]);
        json_out(['ids' => $ids]);
    }
    // Aksi atas satu jadwal: hanya boleh kalau jadwal itu menunjuk ke akun milik sendiri (Administrator Utama: semua).
    if ($post && in_array($a, ['cancel', 'send_now', 'retry', 'delete'], true) && !social_can_use_post($me, (int)($in['id'] ?? 0)))
        json_out(['error' => 'Jadwal tidak ditemukan'], 404);
    if ($post && $a === 'cancel') {
        $st = $db->prepare("UPDATE scheduled_posts SET status='cancelled' WHERE id=? AND status='pending'");
        $st->execute([(int)($in['id'] ?? 0)]);
        json_out(['cancelled' => $st->rowCount() === 1]);
    }
    // Hapus satu histori jadwal. Hanya yang sudah selesai (terkirim / gagal / dibatalkan); jadwal MENUNGGU harus dibatalkan dulu.
    if ($post && $a === 'delete') {
        $id = (int)($in['id'] ?? 0);
        $st = $db->prepare("DELETE FROM scheduled_posts WHERE id=? AND status IN ('sent','failed','cancelled')");
        $st->execute([$id]);
        if ($st->rowCount() !== 1) json_out(['error' => 'Hanya histori (terkirim / gagal / dibatalkan) yang bisa dihapus. Batalkan dulu jadwal yang masih menunggu.'], 400);
        Logger::audit('social.hapus_histori', ['id' => $id], $me['username']);
        json_out(['deleted' => true]);
    }
    // Hapus massal histori: status 'all' = terkirim + gagal + dibatalkan. Hanya jadwal ke akun yang boleh dipakai $me
    // (Administrator Utama: semua). Jadwal yang masih menunggu / sedang diproses TIDAK pernah ikut terhapus.
    if ($post && $a === 'clear_history') {
        $status = (string)($in['status'] ?? 'all');
        $sts = $status === 'all' ? ['sent', 'failed', 'cancelled'] : (in_array($status, ['sent', 'failed', 'cancelled'], true) ? [$status] : null);
        if ($sts === null) json_out(['error' => 'Status tidak valid'], 400);
        [$w, $p] = social_scope($me, 'a');
        $ph = implode(',', array_fill(0, count($sts), '?'));
        $st = $db->prepare("DELETE FROM scheduled_posts WHERE status IN ($ph) AND account_id IN (SELECT a.id FROM social_accounts a WHERE $w)");
        $st->execute(array_merge($sts, $p));
        Logger::audit('social.hapus_histori_massal', ['status' => $status, 'jumlah' => $st->rowCount()], $me['username']);
        json_out(['deleted' => $st->rowCount()]);
    }
    // Kirim satu jadwal SEKARANG, tidak menunggu cron. Mengembalikan hasil sebenarnya termasuk pesan error Meta.
    if ($post && $a === 'send_now') {
        json_out(social_publish_post((int)($in['id'] ?? 0)));
    }
    // Coba lagi jadwal yang gagal: kembalikan ke 'pending' lalu kirim sekarang.
    if ($post && $a === 'retry') {
        $id = (int)($in['id'] ?? 0);
        $st = $db->prepare("UPDATE scheduled_posts SET status='pending', error=NULL WHERE id=? AND status IN ('failed','cancelled')");
        $st->execute([$id]);
        if ($st->rowCount() !== 1) json_out(['error' => 'Jadwal ini tidak dalam keadaan gagal/dibatalkan.'], 400);
        json_out(social_publish_post($id));
    }
    // Kirim semua yang sudah waktunya sekarang (pengganti sementara kalau cron belum dipasang).
    if ($post && $a === 'run_due') {
        $r = social_run_due((int)($in['limit'] ?? 20));
        json_out($r + ['queue' => social_queue($db, 100, $me), 'ok' => true]);
    }
    if ($post && $a === 'disconnect') {
        if ($me['role'] !== 'superadmin') json_out(['error' => 'Hanya Administrator Utama.'], 403);
        $id = (int)($in['id'] ?? 0);
        $db->prepare("UPDATE scheduled_posts SET status='cancelled' WHERE account_id=? AND status='pending'")->execute([$id]);
        $db->prepare('DELETE FROM social_accounts WHERE id=?')->execute([$id]);
        if (social_ensure_access()) $db->prepare('DELETE FROM social_account_access WHERE account_id=?')->execute([$id]);
        Logger::audit('social.disconnect', ['account_id' => $id], $me['username']);
        json_out(['ok' => true]);
    }
    json_out(['error' => 'Aksi tidak dikenal'], 400);
} catch (InvalidArgumentException $e) {
    json_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    Logger::error('social api: ' . $e->getMessage());
    json_out(['error' => 'Kesalahan server'], 500);
}
