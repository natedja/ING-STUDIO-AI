<?php
// Salin menjadi config.php lalu isi. File ini TIDAK boleh berada di folder public.
// Kredensial database → config/database.php. Kredensial tiap platform sosial → config/platforms/<platform>.json
// (templatenya ada di config/samples/).
return [
    // Kunci enkripsi API key & token akun di database. Buat dengan: openssl rand -hex 32
    // JANGAN diganti setelah ada data: token akun sosial & API Config yang tersimpan tidak akan bisa dibuka lagi.
    'app_key'  => 'GANTI_DENGAN_HEX_ACAK_64_KARAKTER',
    // Alamat publik situs (tanpa garis miring di akhir). Dipakai untuk redirect OAuth & tautan media.
    'base_url' => 'https://DOMAIN-KAMU',
    // Jatah penyimpanan per pengguna/admin (MB). Bawaan: 1 GB Pustaka Media + 2 GB Media Pool = 3 GB.
    // 'quota_library_mb' => 1024,
    // 'quota_pool_mb'    => 2048,
    // Kompresi Perpustakaan Gambar di server: sisi terpanjang maks (px) dan kualitas WebP/JPEG (40-95).
    // 'library_max_px'  => 2048,
    // 'library_quality' => 80,
    // Recreate Video (unduh video dari link + render ulang di server). Semua opsional: kalau dikosongkan, program dicari di PATH.
    // 'ytdlp_bin'            => '/usr/local/bin/yt-dlp',
    // 'ffmpeg_bin'           => '/usr/bin/ffmpeg',
    // 'ffprobe_bin'          => '/usr/bin/ffprobe',
    // 'ytdlp_cookies'        => '/home/USER/cookies.txt',   // cookies Netscape untuk Instagram/TikTok yang meminta login
    // 'recreate_max_mb'      => 300,                        // ukuran maksimal video sumber
    // 'recreate_max_minutes' => 10,                         // durasi maksimal video sumber
    // Kotak masuk dari Analisaas (tombol "Send proses"). Isi dengan teks acak minimal 32 karakter (openssl rand -hex 32)
    // dan SALIN nilai yang sama ke ING_STUDIO_TOKEN di .env Analisaas. Kosong = fitur mati.
    'inbox_token' => '',
];
