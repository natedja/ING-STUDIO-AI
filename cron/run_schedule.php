<?php
// Dijalankan cron tiap menit (user situs), mis. di CloudPanel > Site > Cron Jobs:
//   * * * * *   php /home/<user-situs>/htdocs/<domain>/cron/run_schedule.php >> /home/<user-situs>/social_cron.log 2>&1
// Kalau cron belum dipasang, jadwal tidak akan pernah terkirim. Studio menunjukkan "cron terakhir jalan kapan"
// (denyut ditulis ke storage/social_cron.json oleh setiap kali pengiriman dijalankan) dan punya tombol
// "Kirim yang tertunda sekarang" sebagai pengganti sementara.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../app/bootstrap.php';
require APP_DIR . '/social_lib.php';

$r = social_run_due();
echo date('c'), " checked={$r['checked']} sent={$r['sent']} failed={$r['failed']} requeued={$r['requeued']}\n";

// Tiap 10 menit: hapus video sumber Recreate Video yang lewat 6 jam & hasil render yang lewat 3 hari (storage/recreate/).
if ((int)date('i') % 10 === 0) {
    try { require_once APP_DIR . '/libraries/recreate_lib.php'; echo date('c'), ' recreate purged=', rc_purge(), "\n"; }
    catch (Throwable $e) { echo date('c'), ' recreate purge error: ', $e->getMessage(), "\n"; }
}

// Sekali per jam: perpanjang token Threads yang tinggal < 7 hari (token berlaku 60 hari).
if ((int)date('i') === 0) {
    try { $t = threads_refresh_due(); echo date('c'), " threads checked={$t['checked']} renewed={$t['renewed']} failed={$t['failed']}\n"; }
    catch (Throwable $e) { echo date('c'), " threads refresh error: ", $e->getMessage(), "\n"; }   // mis. database/threads.sql belum dijalankan
}
