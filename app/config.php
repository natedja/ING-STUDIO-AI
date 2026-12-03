<?php
// Salin menjadi config.php lalu isi. File ini TIDAK boleh berada di folder public.
// Kredensial database → config/database.php. Kredensial tiap platform sosial → config/platforms/<platform>.json
// (templatenya ada di config/samples/).
return [
    // Kunci enkripsi API key & token akun di database. Buat dengan: openssl rand -hex 32
    // JANGAN diganti setelah ada data: token akun sosial & API Config yang tersimpan tidak akan bisa dibuka lagi.
    'app_key'  => 'e7f087ecf58be078709826244fc22408e93bf71c01272423844a8da38705ff5e',
    // Alamat publik situs (tanpa garis miring di akhir). Dipakai untuk redirect OAuth & tautan media.
    'base_url' => 'https://ai.iotomagz.com',
    // Jatah penyimpanan per pengguna/admin (MB). Bawaan: 1 GB Pustaka Media + 2 GB Media Pool = 3 GB.
    // 'quota_library_mb' => 1024,
    // 'quota_pool_mb'    => 2048,
    // Kotak masuk dari Analisaas (tombol "Send proses"). Isi dengan teks acak minimal 32 karakter (openssl rand -hex 32)
    // dan SALIN nilai yang sama ke ING_STUDIO_TOKEN di .env Analisaas. Kosong = fitur mati.
    'inbox_token' => 'e72b4e56b0adab48a2ecc7e6c8fca03b9e23f857d5a79a8fee40e4f6a5340c75',
];
