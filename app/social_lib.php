<?php
declare(strict_types=1);
// Pemuat modul sosial media. Dulu satu berkas 1000+ baris; sekarang dipecah per tanggung jawab di app/libraries/social/.
// Semua fungsi tetap global dan bernama sama, jadi endpoint/cron lama cukup `require APP_DIR . '/social_lib.php'`.
//   core       konfigurasi, HTTP ke API platform, akun terhubung, tautan media bertanda tangan, penyusun caption
//   facebook   OAuth Page, pemilih halaman, diagnostik Meta, publish Facebook
//   instagram  Login Instagram, perpanjangan token, publish Instagram
//   threads    Login Threads, perpanjangan token, publish Threads
//   twitter    caption X 280, Login X, upload media, publish X
//   tiktok     Login TikTok, perpanjangan token, publish Direct Post (video + foto)
//   youtube    Login Google, perpanjangan token, upload video (resumable) ke channel YouTube
//   pool       Pool Media
//   queue      antrean jadwal, pengiriman, denyut cron, autotick
//   endpoint   pintu masuk generik untuk public/api/social/<platform>.php (status, publish, webhook)
// Menambah platform baru: lihat bagian "Panduan pengembangan" di dokumentasi.
$__social = APP_DIR . '/libraries/social/';
foreach (['core', 'facebook', 'instagram', 'threads', 'twitter', 'tiktok', 'youtube', 'pool', 'queue', 'endpoint'] as $__m) require_once $__social . $__m . '.php';
unset($__social, $__m);
