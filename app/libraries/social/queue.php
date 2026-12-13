<?php
declare(strict_types=1);
// ING Studio — Antrean jadwal: buat jadwal, kirim (satu / semua yang jatuh tempo), denyut cron, autotick tanpa cron, baca antrean.
// Dimuat oleh app/social_lib.php. Fungsi bersifat global (tanpa namespace) agar kompatibel dengan endpoint lama.

// Item ke-i dijadwalkan di $start + i*$intervalMin menit ke semua akun tujuan. Semua-atau-tidak-sama-sekali.
// Akun X: pakai $xCaptions[poolId] (manual, harus ≤280) kalau ada; kalau tidak, otomatis dimuat ke 280.
// $actor (hasil require_login) dipakai membatasi akun: pengguna hanya boleh menjadwalkan ke akun yang ia hubungkan sendiri.
// $opts['tiktok_music'] = true → baris TikTok untuk item foto/carousel ditandai tt_music (musik otomatis TikTok). Video & platform lain diabaikan.
function social_schedule(array $poolIds, array $accountIds, int $start, int $intervalMin, string $by, array $xCaptions = [], ?array $actor = null, array $opts = []): array {
    if (!$poolIds) throw new InvalidArgumentException('pilih minimal satu item');
    if (!$accountIds) throw new InvalidArgumentException('pilih minimal satu akun');
    if ($start < time() - 60) throw new InvalidArgumentException('waktu jadwal sudah lewat');
    if ($intervalMin < 0 || $intervalMin > 10080) throw new InvalidArgumentException('jeda tidak valid');

    $db = db();
    $wantMusic = !empty($opts['tiktok_music']);
    $accs = [];
    foreach ($accountIds as $aid) {
        $st = $db->prepare('SELECT id, platform FROM social_accounts WHERE id=?');
        $st->execute([(int)$aid]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a || ($actor !== null && !social_can_use_account($actor, (int)$a['id']))) throw new InvalidArgumentException("akun $aid tidak ditemukan");
        $accs[] = $a;
    }
    $rows = [];
    foreach (array_values($poolIds) as $i => $pid) {
        $it = pool_item((int)$pid);
        if (!$it || ($actor !== null && !pool_can_access($actor, $it))) throw new InvalidArgumentException("item pool $pid tidak ditemukan");
        foreach ($accs as $a) {
            if ($a['platform'] === 'x') {
                $m = trim((string)($xCaptions[$pid] ?? ''));
                if ($m !== '' && ($n = social_x_len($m)) > SOCIAL_X_MAX) throw new InvalidArgumentException("caption X untuk item $pid melebihi " . SOCIAL_X_MAX . " karakter ($n)");
                $cap = $m !== '' ? $m : social_fit_x((string)$it['caption'], (string)$it['hashtags']);
            } else {
                $cap = $a['platform'] === 'threads'
                    ? social_fit_threads((string)$it['caption'], (string)$it['hashtags'])
                    : social_compose((string)$it['caption'], (string)$it['hashtags']);
                if ($a['platform'] === 'instagram') {
                    if (($n = mb_strlen($cap)) > SOCIAL_IG_MAX) throw new InvalidArgumentException("caption Instagram untuk item $pid melebihi " . SOCIAL_IG_MAX . " karakter ($n)");
                    if (($n = (int)preg_match_all('/#[\p{L}\p{N}_]+/u', $cap)) > SOCIAL_IG_TAGS) throw new InvalidArgumentException("item $pid punya $n hashtag; Instagram membatasi " . SOCIAL_IG_TAGS);
                }
            }
            if ($a['platform'] === 'youtube' && (string)$it['type'] !== 'video') throw new InvalidArgumentException("item $pid bukan video — YouTube hanya menerima video");
            $music = $wantMusic && $a['platform'] === 'tiktok' && (string)$it['type'] !== 'video';
            $rows[] = [(int)$pid, (int)$a['id'], $cap, $start + $i * $intervalMin * 60, $music ? 1 : 0];
        }
    }
    // Kolom tt_music hanya dipakai kalau memang ada baris yang memintanya, supaya penjadwalan biasa tidak bergantung pada ALTER TABLE.
    $useMusic = (bool)array_sum(array_column($rows, 4));
    if ($useMusic && !social_ensure_post_cols())
        throw new InvalidArgumentException('musik otomatis TikTok belum bisa disimpan: kolom tt_music belum ada. Jalankan "ALTER TABLE scheduled_posts ADD COLUMN tt_music TINYINT(1) NOT NULL DEFAULT 0" (database/social.sql), atau jadwalkan tanpa centang musik');
    $ids = [];
    $db->beginTransaction();
    try {
        $ins = $db->prepare($useMusic
            ? "INSERT INTO scheduled_posts (pool_id, account_id, caption, scheduled_at, status, created_by, created_at, tt_music) VALUES (?,?,?,?, 'pending', ?, ?, ?)"
            : "INSERT INTO scheduled_posts (pool_id, account_id, caption, scheduled_at, status, created_by, created_at) VALUES (?,?,?,?, 'pending', ?, ?)");
        foreach ($rows as $r) {
            $ins->execute($useMusic ? [$r[0], $r[1], $r[2], $r[3], $by, time(), $r[4]] : [$r[0], $r[1], $r[2], $r[3], $by, time()]);
            $ids[] = (int)$db->lastInsertId();
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    return $ids;
}

// Kirim SATU baris jadwal sekarang. Dipakai cron (onlyDue=true) maupun tombol "Kirim sekarang" di studio.
// Klaim atomik (pending → processing) supaya dua pemanggil tidak memposting dua kali.
// Kembalian: ['ok'=>true,'id','result_id'] | ['ok'=>false,'id','error'] | ['skipped'=>true,'id','reason']
function social_publish_post(int $id, bool $onlyDue = false): array {
    $db = db();
    $hasApi = social_ensure_cols();
    $hasMusic = social_ensure_post_cols();
    $st = $db->prepare("SELECT p.id, p.caption, p.status, p.scheduled_at, p.account_id, a.platform, a.external_id, a.name AS account,
                               a.token_enc, i.type, i.media" . ($hasApi ? ', a.api, a.token_exp' : '') . ($hasMusic ? ', p.tt_music' : '') . "
        FROM scheduled_posts p
        JOIN social_accounts a ON a.id = p.account_id
        JOIN pool_items i ON i.id = p.pool_id
        WHERE p.id = ?");
    $st->execute([$id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) return ['skipped' => true, 'id' => $id, 'reason' => 'jadwal tidak ditemukan'];
    if ($onlyDue && ((string)$p['status'] !== 'pending' || (int)$p['scheduled_at'] > time()))
        return ['skipped' => true, 'id' => $id, 'reason' => 'belum waktunya'];

    $claim = $db->prepare("UPDATE scheduled_posts SET status='processing' WHERE id=? AND status='pending'");
    $claim->execute([$id]);
    if ($claim->rowCount() !== 1)
        return ['skipped' => true, 'id' => $id, 'reason' => 'statusnya "' . $p['status'] . '", bukan menunggu (mungkin sudah terkirim)'];

    try {
        if (!in_array($p['platform'], ['facebook', 'instagram', 'threads', 'x', 'tiktok', 'youtube'], true))
            throw new RuntimeException('pengiriman ke ' . $p['platform'] . ' belum didukung server');
        $tok = dec((string)$p['token_enc']);
        if ($tok === null) throw new RuntimeException('token tidak bisa didekripsi (app_key berubah? putuskan lalu hubungkan ulang akunnya)');
        if (trim((string)$tok) === '')
            throw new RuntimeException('halaman ini tersimpan tanpa access_token — app belum diberi izin pada halaman itu. Pakai + Tambah Page / lihat Diagnostik Meta.');
        $igBase = null;
        if ($p['platform'] === 'instagram' && $hasApi && (string)($p['api'] ?? 'fb') === 'igl') {
            $igBase = (string)social_cfg()['ig_graph_base'];          // akun Login Instagram → graph.instagram.com
            $exp = (int)($p['token_exp'] ?? 0);
            if ($exp > 0 && $exp <= time())
                throw new RuntimeException('token Instagram sudah kedaluwarsa — klik + Tambah Akun di Akun Sosial untuk login ulang');
            if ($exp > 0 && $exp - time() < 7 * 86400) {              // hampir habis → perpanjang dulu (gagal pun lanjut)
                try { [$tok] = ig_refresh_account((int)$p['account_id'], (string)$tok); } catch (Throwable $e) { Logger::error('ig refresh: ' . $e->getMessage()); }
            }
        }
        if ($p['platform'] === 'x') {
            $rid = x_publish(x_token_for((int)$p['account_id'], (string)$tok, (int)($p['token_exp'] ?? 0)), (string)$p['caption'], $p);
        } elseif ($p['platform'] === 'youtube') {
            $rid = yt_publish(yt_token_for((int)$p['account_id'], (string)$tok, (int)($p['token_exp'] ?? 0)), (string)$p['caption'], $p);
        } elseif ($p['platform'] === 'tiktok') {
            $rid = tiktok_publish(tiktok_token_for((int)$p['account_id'], (string)$tok, (int)($p['token_exp'] ?? 0)), (string)$p['caption'], $p);
        } elseif ($p['platform'] === 'threads') {
            $exp = (int)($p['token_exp'] ?? 0);
            if ($exp > 0 && $exp <= time())
                throw new RuntimeException('token Threads sudah kedaluwarsa — klik + Tambah Akun di Akun Sosial untuk login ulang');
            if ($exp > 0 && $exp - time() < 7 * 86400) {              // hampir habis → perpanjang dulu (gagal pun lanjut)
                try { [$tok] = threads_refresh_account((int)$p['account_id'], (string)$tok); } catch (Throwable $e) { Logger::error('threads refresh: ' . $e->getMessage()); }
            }
            $rid = threads_publish((string)$p['external_id'], (string)$tok, (string)$p['caption'], $p);
        } elseif ($p['platform'] === 'instagram') {
            $rid = ig_publish((string)$p['external_id'], (string)$tok, (string)$p['caption'], $p, $igBase);
        } else {
            $rid = fb_publish((string)$p['external_id'], (string)$tok, (string)$p['caption'], $p);
        }
        $db->prepare("UPDATE scheduled_posts SET status='sent', result_id=?, error=NULL WHERE id=?")->execute([$rid, $id]);
        return ['ok' => true, 'id' => $id, 'result_id' => $rid, 'account' => (string)$p['account'], 'platform' => (string)$p['platform']];
    } catch (Throwable $e) {
        $msg = substr($e->getMessage(), 0, 500);
        $db->prepare("UPDATE scheduled_posts SET status='failed', error=? WHERE id=?")->execute([$msg, $id]);
        return ['ok' => false, 'id' => $id, 'error' => $msg, 'account' => (string)$p['account'], 'platform' => (string)$p['platform']];
    }
}

// Baris yang nyangkut di 'processing' (cron mati / server restart saat mengirim) dikembalikan ke 'pending'.
// Tidak ada kolom waktu klaim, jadi acuannya scheduled_at: yang jadwalnya sudah lewat > $minutes menit.
function social_requeue_stale(int $minutes = 15): int {
    $st = db()->prepare("UPDATE scheduled_posts SET status='pending', error=NULL
        WHERE status='processing' AND scheduled_at < ?");
    $st->execute([time() - $minutes * 60]);
    return $st->rowCount();
}

// Kirim semua yang sudah waktunya (dipakai cron & tombol "Kirim yang tertunda").
function social_run_due(int $limit = 20): array {
    $db  = db();
    $out = ['sent' => 0, 'failed' => 0, 'requeued' => 0, 'checked' => 0];
    $out['requeued'] = social_requeue_stale();
    try { $out['ig_refreshed'] = social_refresh_ig_tokens(); } catch (Throwable $e) { Logger::error('social_refresh_ig_tokens: ' . $e->getMessage()); }
    try { $out['threads_refreshed'] = social_refresh_threads_tokens(); } catch (Throwable $e) { Logger::error('social_refresh_threads_tokens: ' . $e->getMessage()); }

    $st = $db->prepare("SELECT id FROM scheduled_posts WHERE status='pending' AND scheduled_at <= ? ORDER BY scheduled_at LIMIT " . (int)$limit);
    $st->execute([time()]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $out['checked']++;
        $r = social_publish_post((int)$id, true);
        if (!empty($r['ok']))            $out['sent']++;
        elseif (isset($r['ok']) && $r['ok'] === false) $out['failed']++;
    }
    social_cron_status(['at' => time(), 'sent' => $out['sent'], 'failed' => $out['failed'], 'requeued' => $out['requeued']]);
    return $out;
}

// Denyut cron: ditulis tiap kali pengiriman dijalankan (cron CLI maupun tombol manual) supaya studio bisa
// menunjukkan "cron terakhir jalan kapan" — penyebab paling umum "jadwal sudah dibuat tapi tidak terkirim".
// Folder storage dibuat kalau belum ada; kalau tetap tidak bisa ditulis, itu dilaporkan apa adanya
// ('writable' => false) supaya studio TIDAK salah bilang "cron belum pernah jalan".
function social_state_dir(): string {
    $d = dirname(APP_DIR) . '/storage';
    if (!is_dir($d)) @mkdir($d, 0750, true);
    return $d;
}

function social_cron_status(?array $set = null): array {
    $dir = social_state_dir();
    $f   = $dir . '/social_cron.json';
    $writable = is_dir($dir) && is_writable($dir);
    if ($set !== null) {
        $all = social_cron_status();
        $all['runs'] = array_slice(array_merge(
            [['at' => (int)$set['at'], 'sent' => (int)$set['sent'], 'failed' => (int)$set['failed']]], $all['runs'] ?? []), 0, 10);
        $all['at'] = (int)$set['at']; $all['sent'] = (int)$set['sent']; $all['failed'] = (int)$set['failed'];
        $all['requeued'] = (int)($set['requeued'] ?? 0);
        $all['writable'] = $writable && (@file_put_contents($f, json_encode($all), LOCK_EX) !== false);
        return $all;
    }
    $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    $base = is_array($j) ? $j + ['at' => 0, 'runs' => []] : ['at' => 0, 'sent' => 0, 'failed' => 0, 'requeued' => 0, 'runs' => []];
    $base['writable'] = $writable;
    return $base;
}

// Dipanggil saat halaman antrean dibuka. Dibatasi dua lapis supaya tidak boros:
//   1) hanya kalau denyut terakhir lebih tua dari $minGap detik;
//   2) kunci file (flock) supaya dua permintaan bersamaan tidak mengirim barang yang sama.
// Ini yang membuat jadwal tetap terkirim walau cron belum dipasang di server.
function social_autotick(int $minGap = 45, int $limit = 5): array {
    $c = social_cron_status();
    if ((int)$c['at'] > 0 && time() - (int)$c['at'] < $minGap) return ['skipped' => true, 'reason' => 'baru saja jalan'];
    $fh = @fopen(social_state_dir() . '/social_cron.lock', 'c');
    if (!$fh) return ['skipped' => true, 'reason' => 'kunci tidak bisa dibuat'];
    if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return ['skipped' => true, 'reason' => 'sedang jalan di proses lain']; }
    try {
        $c = social_cron_status();   // cek ulang di dalam kunci: proses lain mungkin baru selesai
        if ((int)$c['at'] > 0 && time() - (int)$c['at'] < $minGap) return ['skipped' => true, 'reason' => 'baru saja jalan'];
        return social_run_due($limit) + ['auto' => true];
    } finally { flock($fh, LOCK_UN); fclose($fh); }
}

function social_queue(PDO $db, int $limit = 100, ?array $me = null): array {
    [$scope, $sp] = $me === null ? ['1=1', []] : social_scope($me, 'a');
    $hasMusic = social_ensure_post_cols();
    $q = $db->prepare("SELECT p.id, p.pool_id, p.caption, p.scheduled_at, p.status, p.error, p.result_id,
                               p.created_by, p.created_at, p.account_id," . ($hasMusic ? ' p.tt_music,' : '') . "
                               a.platform, a.name AS account, i.type, i.hashtags
        FROM scheduled_posts p
        JOIN social_accounts a ON a.id = p.account_id
        JOIN pool_items i ON i.id = p.pool_id
        WHERE $scope
        ORDER BY (p.status IN ('pending','processing')) DESC,
                 CASE WHEN p.status IN ('pending','processing') THEN p.scheduled_at ELSE -p.scheduled_at END ASC
        LIMIT " . (int)$limit);
    $q->execute($sp);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'pool_id' => (int)$r['pool_id'], 'account_id' => (int)$r['account_id'],
            'platform' => (string)$r['platform'], 'account' => (string)$r['account'],
            'type' => (string)$r['type'], 'caption' => (string)$r['caption'], 'hashtags' => (string)$r['hashtags'],
            'scheduled_at' => (int)$r['scheduled_at'], 'status' => (string)$r['status'],
            'error' => (string)($r['error'] ?? ''), 'result_id' => (string)($r['result_id'] ?? ''),
            'created_by' => (string)$r['created_by'], 'created_at' => (int)$r['created_at'],
            'music' => !empty($r['tt_music']),                       // true → post foto/carousel TikTok dengan musik otomatis
            'thumb' => (string)($r['type'] === 'video' ? '' : '1'),   // sisi klien pakai api/pool.php?a=file&id=..&t=1
        ];
    }
    $sum = ['pending' => 0, 'processing' => 0, 'sent' => 0, 'failed' => 0, 'cancelled' => 0, 'total' => 0];
    $sq = $db->prepare("SELECT p.status, COUNT(*) AS n FROM scheduled_posts p JOIN social_accounts a ON a.id = p.account_id WHERE $scope GROUP BY p.status");
    $sq->execute($sp);
    foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = (string)$r['status'];
        if (isset($sum[$s])) $sum[$s] = (int)$r['n'];
        $sum['total'] += (int)$r['n'];
    }
    $next = $db->prepare("SELECT MIN(p.scheduled_at) FROM scheduled_posts p JOIN social_accounts a ON a.id = p.account_id WHERE p.status='pending' AND $scope");
    $next->execute($sp);
    return ['posts' => $out, 'summary' => $sum, 'next_at' => (int)($next->fetchColumn() ?: 0),
            'cron' => social_cron_status(), 'now' => time()];
}
