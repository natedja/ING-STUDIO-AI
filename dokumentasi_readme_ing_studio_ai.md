# ING Studio Ai — Deploy PHP di CloudPanel

Saat dibuka, pengunjung **hanya melihat halaman login**. Tidak ada layar buat akun. Akun administrator dibuat langsung di database; akun lain dibuat administrator dari **⚙ Pengaturan → Akun & Security** setelah login.

## Pengaturan & akun sosial
- Tombol **⚙ Pengaturan** (kanan atas dan di bawah sidebar) membuka **halaman Pengaturan** (bukan popup lagi, sama seperti halaman Akun Sosial; tombol **← Kembali ke Studio** mengembalikan ke langkah terakhir tanpa kehilangan pekerjaan). Isinya dipisah per kelompok kategori (tab di kolom kiri): **Akun & Security** (profil, ganti password, kelola akun), **Tema & Subtitle**, **Gambar**, **Suara**, dan **Avatar**. Tab AI + tombol *Test Koneksi* hanya terlihat untuk Administrator Utama; tab *Akun & Security* bisa dibuka semua level.
- **🔗 Akun Sosial** — halaman khusus di sidebar untuk *menghubungkan* akun dan melihat *daftarnya*:
  - **Rel platform di kiri**: `All platform` + Facebook, Instagram, TikTok, Threads, X dengan ikon resmi dan jumlah akun. Klik salah satu untuk memfilter kartu provider *dan* daftar akun.
  - **Hubungkan Akun**: tombol **+ Hubungkan** membuka login Meta; **+ Tambah Page** (muncul kalau sudah ada akun terhubung) untuk mengambil daftar halaman lagi dan menambah halaman lain. Semua lima platform sudah punya login langsung dan publish.
  - **Pilih halaman**: setelah login Meta berhasil, studio **tidak** menyimpan semua halaman. Muncul panel pilih berisi seluruh halaman yang bisa diakses akun itu — halaman yang belum terhubung sudah tercentang dan bertanda *baru*, yang sudah pernah terhubung bertanda *sudah terhubung*. Hanya yang dicentang yang disimpan.
  - **Akun Terhubung**: daftar akun lengkap dengan platform, pemilik, tanggal, dan tombol **Putuskan** (membatalkan jadwal pending akun itu), plus antrean post terjadwal (dengan tautan ke halaman Jadwal Posting).
- Setelah OAuth Meta selesai (`?social=pilih-facebook` / `pilih-instagram`), studio otomatis membuka halaman Akun Sosial dan menampilkan panel pilih halaman.
- Daftar halaman hasil OAuth disimpan sementara di **sesi server** (beserta token Page, tidak pernah dikirim ke browser) dan kedaluwarsa setelah 1 jam. Endpoint: `api/social/facebook.php?a=pages` (baca), `?a=pages_save` (simpan pilihan), `?a=pages_refresh` (baca ulang dari Meta tanpa login lagi), `?a=pages_cancel` (batalkan), `?a=diag` (diagnostik Meta).

## Pembatas akses akun sosial & kuota penyimpanan

### Akun sosial terisolasi per pemilik
Akun sosial hanya terlihat dan bisa dipakai oleh orang yang menghubungkannya (kolom `social_accounts.connected_by`). Admin/User lain **tidak** melihatnya di Akun Sosial, di pilihan tujuan jadwal, maupun di antrean Jadwal Posting; **Administrator Utama** melihat semuanya.
- Diterapkan di server (bukan hanya disembunyikan di tampilan): `api/social.php` (`accounts`, `list`, `create`, `cancel`, `send_now`, `retry`) dan `api/social/<platform>.php` (`status`, `accounts`, `publish`). Mencoba memakai akun/jadwal orang lain menghasilkan "tidak ditemukan".
- Akun yang sudah dihubungkan orang lain **tidak bisa diambil alih**: menghubungkan akun yang sama oleh admin lain ditolak/dilewati (pesan "sudah dihubungkan oleh pengguna lain"). Kalau Administrator Utama menyambung ulang (mis. memperbarui token), pemilik aslinya tetap.
- Akun yang sudah ada sebelum fitur ini tetap milik orang yang dulu menghubungkannya (nilai `connected_by` lama). Akun lama milik Administrator Utama otomatis hanya terlihat olehnya.
- Pengiriman otomatis (cron / autotick) tetap mengirim semua jadwal jatuh tempo untuk semua pemilik.
- Helper: `social_scope()`, `social_can_use_account()`, `social_can_use_post()` di `app/libraries/social/core.php`.

### Membagikan akun ke user/admin lain
Di **Akun Sosial → Akun Terhubung**, setiap akun milik sendiri punya tombol **🔗 Bagikan** (Administrator Utama punya tombol itu di semua akun). Klik, centang user/admin yang boleh **memakai** akun itu, lalu **Simpan akses**.
- Penerima melihat akun itu (bertanda **Dibagikan**, "dibagikan oleh …") di Akun Sosial, di pilihan tujuan Jadwalkan, dan antreannya di Jadwal Posting. Mereka bisa menjadwalkan, mengirim sekarang, membatalkan, dan mencoba ulang.
- Penerima **tidak** bisa: membagikan ulang, memutuskan akun, atau mengambil alih akun (menghubungkan akun yang sama ditolak). Hanya pemilik dan Administrator Utama yang mengatur akses.
- **Mencabut** akses (hapus centang) langsung menghilangkan akun itu dari penerima dan **membatalkan jadwal menunggu** buatan mereka ke akun tersebut.
- Memutuskan akun atau menghapus pengguna ikut membersihkan daftar akses. Tersimpan di tabel `social_account_access` (dibuat otomatis; definisinya juga ada di `database/social.sql`). Setiap perubahan tercatat di audit (`social.share`).
- Endpoint: `GET api/social.php?a=shares&id=N` dan `POST api/social.php?a=share` `{id, usernames[]}`.

### Bagikan banyak akun sekaligus
Di Akun Terhubung, centang beberapa akun (atau **Pilih semua**) lalu klik **🔗 Bagikan terpilih**. Pilih mode **Tambahkan** (beri akses ke yang dicentang, akses lama tetap) atau **Ganti** (akses akun-akun itu jadi persis yang dicentang). Endpoint `POST api/social.php?a=share` menerima `{ids[], usernames[], mode: add|replace}`; kalau satu saja akun bukan hak pemanggil, seluruh permintaan ditolak.

### Isolasi Perpustakaan Gambar & Media Pool
- **Media Pool** (server): tiap user/admin hanya melihat, mengubah, menghapus, dan menjadwalkan item buatannya sendiri. **Administrator Utama** melihat semuanya. Pengecualian hanya-lihat: thumbnail item yang dipakai jadwal pada akun yang boleh dipakai (mis. akun yang dibagikan) tetap tampil di antrean. Helper `pool_can_access()`.
- **Perpustakaan Gambar** (server): tersimpan di `storage/library/` dan tercatat per akun di tabel `library_images`, jadi isinya **sama di semua browser dan perangkat** untuk akun yang sama dan tidak tercampur antar akun (akun lain mendapat 404). Gambar dikompres saat disimpan (lihat bawah). Menghapus akun ikut menghapus gambarnya (`lib_purge_user()`).

### Percantik gambar AI + Latar AI thumbnail
- **Percantik gambar** (`enhOpen()` → `aiEditImage()` di `app/studio.html`): gambar dikecilkan ke maks. 1536 px (JPEG) lalu dikirim bersama instruksi ke provider gambar aktif. OpenAI: `POST /v1/images/edits` (multipart: `model`, `image`, `prompt`, `output_format`). OpenRouter: `chat/completions` dengan isi `[text, image_url]` (model harus menerima gambar sebagai masukan). Pollinations: ditolak dengan pesan. Preset ada di `ENH_PRESETS`; kalimat penjaga isi gambar di `ENH_BASE`. Gambar unggahan yang dipercantik menyimpan aslinya di `genImages[i].orig`.
- **Latar AI thumbnail** (`thumbAiGen()`): prompt dari tema (`selThemeObj` / bahan Recreate Video) atau deskripsi pengguna, memakai `genOneImage()` yang sama dengan Langkah 2. Hasil disimpan di `THUMB.over` (bukan di `genImages`), dipakai pratinjau, cover Generated Video, dan cover Recreate Video. Memilih gambar lain / menggeser frame video / pindah menu menghapusnya.
- **Izin fitur per akun**: `FEATURE_CATALOG` + `feature_allowed()` di `app/libraries/DesignStyles.php`, tersimpan di `settings.feature_perms`, dikirim ke studio sebagai `window.ING_FEAT`, diatur lewat `api/styles.php` (`{username, feature, on}`). Catatan: API key AI masih dipakai dari browser, jadi izin ini menyembunyikan dan menolak fitur di studio, bukan memblokir di server.

### Gaya desain: Kaca Blur + izin per akun
- Gaya baru **◈ Kaca Blur** (panel kaca buram + garis aksen) tersedia di judul slide dan thumbnail (`st==='glass'` di `drawThumbCore`).
- **Batas akses gaya (seperti Akun Sosial)**: Pengaturan → tab **🎨 Gaya Desain**. Administrator Utama memegang semua gaya; Admin yang belum diatur memakai semua gaya (bisa dibatasi Administrator Utama); **User yang belum diatur hanya mendapat "Gaya bawaan User"** (awal: Kartu Putih, Neon, Breaking, Outline, Stiker, Kaca Blur; diubah Administrator Utama di tab yang sama, tersimpan di `settings.style_default_user`). Gaya lain baru muncul di studio User setelah diberikan lewat **Akses per akun** → **🎨 Atur gaya** (tombol yang sama ada di Akun & Keamanan). **↺ Kembali ke bawaan** menghapus daftar khusus akun. Admin hanya mengatur User dan hanya bisa memberi/mencabut gaya yang ia miliki; gaya lain milik User itu tidak ikut berubah. User melihat daftar gayanya sendiri (baca saja). Minimal satu gaya. Daftar per akun di `settings.style_perms`; katalog di `app/libraries/DesignStyles.php`; endpoint `api/styles.php` (`{username, styles}`, `{username, reset:true}`, `{default_user}`).
- Menambah gaya baru nanti: satu baris di katalog + tombol + cabang gambar di `drawThumbCore`. Gaya baru default tidak tercentang untuk akun yang sudah punya daftar dan tidak masuk gaya bawaan User.
- Catatan: gambar dirender di browser, jadi pembatasan ini bekerja di studio (disembunyikan dan ditolak), bukan penjagaan di server.

### Gaya desain: Frame Kota WOW
Gaya **🏙 Frame Kota WOW** memakai overlay di `public/frames/kota/<kota>-post.webp` (1080×1350, carousel/post) dan `<kota>-video.webp` (1080×1920, thumbnail/intro video): foto memenuhi kanvas, kotak judul berwarna + lencana kota ditempel di bawah, dan judul ditulis otomatis di dalam kotak (ukuran menyesuaikan, `*kata*` = warna sorot). Pilih kotanya lewat dropdown yang muncul di bawah tombol gaya (Balikpapan, Bandung, Denpasar, Jabodetabek, Jayapura, Makassar, Manado, Palembang, Semarang, Sumatera Utara, Surabaya, Yogyakarta); pilihan diingat di browser. Tersedia di **Gaya desain judul slide** dan **Gaya desain thumbnail**, dan ikut daftar izin **🎨 Gaya** per akun (kunci `kota`).
- Menambah kota baru: letakkan `<kota>-post.webp` dan `<kota>-video.webp` (geometri kotak harus sama: post y931–1279, video y1180–1528, x73–1006), lalu tambah satu baris di `KOTA_CITIES` (`studio.html`) dan satu `<option>` di `#car-kota` & `#thumb-kota`.
- Slide 2 dst yang tanpa teks tetap memakai desain polos seperti gaya lain (tidak ada frame kota versi "tanpa judul").

### Kuota 3 GB per akun (1 GB Pustaka Media + 2 GB Media Pool)
| Bagian | Disimpan di | Ditegakkan oleh |
|---|---|---|
| **Pustaka Media** 1 GB (gambar di server + video hasil render sementara di browser) | gambar: server (`storage/library`); video: browser (IndexedDB) | gambar: `lib_save()` di `app/library_lib.php` menolak simpan yang melewati jatah; video: `libEnsureRoom()` di `studio.html` (menghitung gambar server + video lokal) |
| **Media Pool** 2 GB | server (`storage/social`) | `pool_save()` di `app/libraries/social/pool.php` — upload yang melewati jatah ditolak (HTTP 400, pesan jelas) |

- **Indikator di header**, sebaris dengan status AI dan tombol tema: `📚 Pustaka 245 MB / 1 GB` dan `🗂 Pool 1.2 GB / 2 GB`. Warna hijau, kuning mulai 75 %, merah mulai 95 %. Di ponsel keduanya turun ke baris sendiri. Diperbarui saat membuka studio, setiap perubahan pustaka/pool, dan tiap 60 detik.
- Pemakaian Media Pool dihitung dari **ukuran file sebenarnya** item buatan akun itu (`created_by`), jadi menghapus item langsung mengembalikan jatah dan tidak perlu mengubah skema database. Endpoint: `GET api/pool.php?a=usage`.
- Jatah bisa diubah di `app/config.php`: `'quota_library_mb' => 1024, 'quota_pool_mb' => 2048`.
- **Perpustakaan Gambar kini di server** (`api/library.php`): `list`, `file` (`&t=1` = thumbnail), `save`, `delete`. Pemakaian gambar dihitung dari ukuran file sebenarnya di disk (gambar + thumbnail) dan ikut dilaporkan `api/pool.php?a=usage`. **Video hasil render (3 hari) masih di browser** (IndexedDB `ing-studio-<username>`).
- **Kompresi otomatis**: sisi terpanjang dibatasi 2048 px lalu di-encode ke **WebP kualitas 80** (transparansi PNG tetap terjaga; tanpa WebP di GD → JPEG, atau PNG kalau ada transparansi). Kalau hasilnya malah lebih besar dari file asli, file asli yang disimpan. Thumbnail 480 px dibuat terpisah supaya grid cepat. Atur di `app/config.php`: `'library_max_px' => 2048, 'library_quality' => 80`. Syarat server: PHP GD (`imagewebp` untuk WebP) dan `exif` (opsional, untuk memutar foto kamera).
- **Migrasi otomatis**: saat studio dibuka, gambar Perpustakaan lama yang masih ada di IndexedDB browser itu diunggah ke server (terkompres) lalu dihapus dari browser. Aman diulang (server mengenali `client_id` yang sama). Buka studio sekali di tiap browser/perangkat lama supaya isinya ikut terangkut. Kalau kuota penuh, sisanya tetap aman di browser.

## Alur tersambung: gambar/carousel → caption → jadwal

Ketiga tahap kini menyambung, tidak perlu mencari menu sendiri:

1. **Gambar siap** (Langkah 2) atau **Carousel dibuat** (Langkah 3) → studio **otomatis pindah** ke langkah **✍ Caption & Hashtag** dan menampilkan pemberitahuan singkat. Jumlah hashtag default **5** (`#cap-ht`, bisa diubah).
2. Di langkah caption ada tombol **📅 Jadwalkan ke Media Sosial**. Sekali klik: konten disimpan ke Pool Media (caption & hashtag terbaru ikut tersimpan), konten itu langsung terpilih, lalu **modal penjadwalan terbuka**.
3. Modal **Jadwalkan Postingan Baru** (4 bagian bernomor):
   - **1 Waktu Publikasi** — tanggal + jam terpisah, tombol cepat *09.00 Pagi / 12.30 Siang / 16.30 Sore / 19.30 Malam* dan *⚡ +15 menit*, plus jeda antar konten kalau lebih dari satu.
   - **2 Platform Tujuan** — pil platform memakai **urutan kita** (Facebook, Instagram, TikTok, Threads, X) dengan ikon brand dan jumlah akun. Klik satu pil = pilih/batalkan semua akun platform itu. Platform tanpa akun tampil nonaktif, dengan kotak peringatan **"Belum ada akun … yang terhubung"** + tombol menuju halaman Akun Sosial.
   - **3 Konten yang Dijadwalkan** — kartu konten dengan thumbnail, jenis, jumlah slide, jumlah hashtag, dan waktu kirim yang dihitung otomatis.
   - **4 Caption & Hashtag** — terisi dari konten terpilih; kalau diedit, perubahan ikut disimpan ke Pool Media (token `#…` otomatis dipisah sebagai hashtag). Ada penghitung 5000 karakter.
4. Validasi sebelum kirim: minimal satu akun, tanggal & jam wajib diisi, dan waktu yang sudah lewat ditolak dengan pesan jelas.

## 🗓 Jadwal Posting (halaman khusus di sidebar)
Halaman ini menampilkan **semua** jadwal ke akun sosial, bukan cuma yang menunggu:
- **Banner status pengiriman otomatis** di paling atas — ini yang menjawab pertanyaan "jadwal sudah dibuat, kok tidak terkirim?". Bannernya membedakan tiga keadaan:
  - *hijau* **Otomatis** — cron jalan normal; disebutkan kapan terakhir jalan dan hasilnya.
  - *kuning* **cron-nya berhenti/terlambat** — terakhir jalan lebih dari 10 menit lalu.
  - *merah* **Pengiriman otomatis belum pernah jalan** — cron belum dipasang. Perintah cron yang benar ditampilkan langsung di banner.
  - Kalau folder `storage/` tidak bisa ditulis, itu dilaporkan terpisah (bukan disalahartikan sebagai "cron belum jalan").
- **⚡ Kirim yang tertunda sekarang** — mengirim semua jadwal yang sudah waktunya **tanpa menunggu cron**. Ini pengganti sementara kalau cron belum dipasang, dan sekaligus alat uji: kalau tombol ini berhasil sedangkan otomatis tidak, berarti masalahnya di cron.
- **Kartu statistik** (Menunggu / Total / Terkirim / Gagal), **tab filter**, dan daftar yang **dikelompokkan per hari** dengan thumbnail, ikon platform, nama akun, jam, dan hitung mundur ("dalam 25 menit" / "2 jam lalu").
- Jadwal yang sudah lewat waktu tapi masih menunggu ditandai **"⚠ terlambat — tekan Kirim sekarang"**.
- Setiap baris punya aksi sendiri: **⚡ Kirim sekarang** + **Batalkan** (saat menunggu) atau **↻ Coba lagi** (saat gagal/dibatalkan). Kegagalan menampilkan **pesan asli dari Meta apa adanya**; baris yang sudah **Terkirim dibersihkan** dari pesan "Mengirim…".
- Endpoint: `?a=list` (daftar + ringkasan + status cron), `?a=send_now`, `?a=retry`, `?a=run_due`, `?a=cancel` (semua POST).

### Pengiriman tanpa cron
Cron tetap cara paling andal, tetapi **tidak wajib lagi**: setiap kali halaman **🗓 Jadwal Posting** dibuka, server ikut mengirim semua jadwal yang sudah waktunya (`social_autotick()` di `app/libraries/social/queue.php`). Dua pengaman supaya tidak boros:

1. Hanya jalan kalau denyut terakhir lebih tua dari **45 detik** (maksimal 5 kiriman sekali jalan).
2. Kunci file (`flock`) — dua permintaan bersamaan tidak akan mengirim barang yang sama, dan klaim baris di database memastikan satu jadwal tidak pernah terkirim dua kali.

Hasilnya muncul sebagai pesan "⚡ N jadwal terkirim otomatis saat halaman dibuka". Jadi kalau tombol/otomatis ini berhasil sedangkan cron tidak, berarti masalahnya khusus di cron-nya.

### Memasang cron pengiriman (opsional tapi disarankan)
Sesuai komentar di `cron/run_schedule.php` (di CloudPanel): *Site → Cron Jobs* (jalankan sebagai user situs, tiap menit):

```bash
* * * * *   php /home/<user-situs>/htdocs/<domain>/cron/run_schedule.php >> /home/<user-situs>/social_cron.log 2>&1
```

`run_schedule.php` hanya mau jalan lewat baris perintah (`PHP_SAPI === 'cli'`), jadi tidak bisa dipicu dari browser. Untuk menguji apakah cron-nya benar-benar jalan, pakai tombol **⚡ Kirim yang tertunda sekarang** di halaman Jadwal Posting lalu lihat bannernya.

Setiap kali pengiriman dijalankan, server menulis **denyut** ke `storage/social_cron.json` (waktu + jumlah terkirim/gagal). Halaman Jadwal Posting membacanya untuk menampilkan banner. Tanpa denyut ini, sulit membedakan "cron mati" dari "tidak ada jadwal".

## Kalau tidak semua Facebook Page muncul
Studio **tidak menyaring apa pun** — daftarnya apa adanya dari Meta. Di panel pilih halaman ada baris **"Asal daftar"** yang menunjukkan dari mana halaman itu datang, jadi kelihatan apakah masalahnya di Meta atau di app:
`Asal daftar: 5 dari daftar Page akunmu, 3 dari Business Portfolio.`

Dua jalur yang dibaca server (`app/libraries/social/facebook.php`):
1. `/me/accounts` — Page tempat **profil Facebook yang login** punya peran langsung.
2. `/me/businesses` → `owned_pages` + `client_pages` — Page yang dikelola lewat **Business Portfolio / Business Manager**. Halaman seperti ini sering tidak muncul di `/me/accounts`.

Kalau jumlahnya masih kurang, cek berurutan:
1. **Langkah pilih halaman saat login Facebook.** Kalau app memakai izin tingkat Page, dialog login punya layar "Page mana yang diizinkan" — Page yang tidak dicentang tidak akan pernah dikembalikan Meta. Buka `facebook.com/settings?tab=business_tools`, pilih app-nya → **View and edit** → centang semua Page.
2. **Profil Facebook yang dipakai login.** Kalau beberapa Page dimiliki admin lain, login dengan profil yang benar-benar admin semua Page (pakai "Switch account" di dialog login).
3. **Business Portfolio.** Isi `"extra_scopes": "business_management"` di `config/platforms/facebook.json` supaya server boleh membaca `/me/businesses`. Tanpa izin ini, langkah 2 dilewati dan kegagalannya muncul sebagai *"Catatan dari Meta"* di panel pilih.
4. **Cek mentah di Meta**: buka [Graph API Explorer](https://developers.facebook.com/tools/explorer), pilih app-nya, jalankan `me/accounts?fields=id,name&limit=100` dan `me/businesses?fields=id,name`. Jumlah yang muncul di situ = jumlah yang bisa ditampilkan studio.

Tombol **🔄 Muat ulang daftar** di panel pilih membaca ulang daftar dari Meta memakai token di sesi (tanpa login ulang) — berguna setelah memperbaiki izin di Business Integrations.

### 🔍 Diagnostik Meta (di halaman Akun Sosial)
Kalau jumlah halaman masih kurang, tekan **🔍 Jalankan diagnostik**. Server melaporkan mentah apa yang dikembalikan Graph API, jadi tidak perlu menebak:

| Baris | Artinya |
|---|---|
| Profil Facebook yang login | `me` — memastikan profil yang dipakai benar |
| Izin yang benar-benar diberikan token | `scopes` dari `/debug_token` |
| Page yang diizinkan token (granular_scopes) | jumlah Page yang **benar-benar** diizinkan pengguna ke app |
| `/me/accounts` | jumlah Page dari daftar peran langsung |
| `/me/businesses` + `↳ …/owned_pages`, `…/client_pages` | Page dari Business Portfolio, atau alasan gagalnya |
| Total yang dilihat studio | gabungan yang dipakai panel pilih |
| Tanpa access_token | Page yang app-nya belum berizin → tidak bisa diposting |

Di bawahnya ada **saran perbaikan otomatis**: kekurangan izin (`business_management`, `pages_show_list`), Business yang belum ditautkan ke app, atau Page tanpa access_token.

Catatan penting: **"akses penuh di Meta Business" ≠ "app punya izin pada Page itu"**. Dua hal berbeda. Kalau Page dikelola lewat Business Portfolio, app juga harus ditambahkan ke Business itu: *Business Settings → Accounts → Apps → Add*, lalu *Accounts → Pages → pilih Page → Assign / Connected assets* → tambahkan app. Page yang tidak menyertakan `access_token` tetap ditandai **⚠ app belum berizin** di panel pilih dan tidak bisa dicentang, karena posting ke Page itu akan gagal.

---

## Struktur Direktori

```text
ing-studio/
├── public/                     ← folder yang bisa diakses web (Root Directory)
│   ├── index.php               gerbang: wajib login, lalu menampilkan aplikasi utama
│   ├── login.php               satu-satunya halaman publik untuk autentikasi (hanya form; validasi di api/auth.php)
│   ├── logout.php              mengakhiri sesi pengguna
│   ├── achrerkawsh4yu8g8b285c539o8p70.html     berkas verifikasi domain Meta (JANGAN dihapus)
│   ├── tiktokTaUT9VVkcmzOxoRXTS0NJHzHMbqMASgb.txt  berkas verifikasi URL TikTok (JANGAN dihapus)
│   └── api/                    endpoint backend
│       ├── auth.php            proses validasi login & sesi (POST dari login.php; GET ?a=session)
│       ├── users.php           manajemen data pengguna
│       ├── config.php          konfigurasi publik aplikasi (API Config)
│       ├── ai-proxy.php        proxy integrasi AI (?svc=did — D-ID; layanan lain menyusul)
│       ├── pool.php            Pool Media (simpan, daftar, caption, hapus)
│       ├── media.php           tautan media publik bertanda tangan (diunduh server Meta untuk Instagram)
│       ├── oauth.php           callback & awal OAuth Meta/Instagram/Threads (URI-nya terdaftar di dashboard Meta — jangan dipindah)
│       ├── recreate.php        Recreate Video: unduh dari link, musik, render, daftar hasil sementara
│       ├── social.php          akun, antrean & pengiriman lintas platform (create, cancel, send_now, retry, run_due, ...)
│       └── social/             endpoint aksi per platform media sosial
│           ├── facebook.php    status, publish, pemilih halaman & diagnostik Meta, webhook Facebook
│           ├── instagram.php   status, publish, webhook Instagram Graph API
│           ├── threads.php     status, publish, webhook Meta Threads API
│           ├── twitter.php     Login X (OAuth 2.0 PKCE), refresh token, upload media, publish X; batas caption 280
│           └── tiktok.php      Login Kit TikTok, refresh token, publish Direct Post (video + foto)
├── app/                        ← TIDAK boleh bisa diakses web secara langsung
│   ├── bootstrap.php           inisialisasi sistem (konfigurasi, sesi, header keamanan, fungsi bantu)
│   ├── config.php              konfigurasi utama: app_key & base_url (dari config.sample.php)
│   ├── config.sample.php       template konfigurasi dasar
│   ├── studio.html             tampilan antarmuka utama ING Studio Ai
│   ├── libraries/recreate_lib.php   logika Recreate Video (yt-dlp + ffmpeg, storage/recreate/)
│   ├── social_lib.php          pemuat modul sosial media (require_once semua berkas di libraries/social/)
│   └── libraries/              pustaka inti aplikasi
│       ├── Database.php        koneksi PDO tunggal & tabel settings
│       ├── Security.php        header HTTP, sesi, token CSRF, enkripsi AES-256-GCM, level akun
│       ├── Logger.php          log file harian (storage/logs) + audit ke tabel activity_logs
│       └── social/             modul sosial media, dipecah per tanggung jawab
│           ├── core.php        konfigurasi, HTTP ke API platform, akun terhubung, tautan media, caption
│           ├── facebook.php    OAuth Page, pemilih halaman, diagnostik Meta, publish Facebook
│           ├── instagram.php   Login Instagram, perpanjangan token, publish Instagram
│           ├── threads.php     Login Threads, perpanjangan token, publish Threads
│           ├── twitter.php     batas & pemotongan caption X 280 karakter
│           ├── pool.php        Pool Media
│           ├── queue.php       antrean jadwal, pengiriman, denyut cron, social_autotick()
│           └── endpoint.php    pintu masuk generik public/api/social/<platform>.php (status, publish, webhook)
├── config/                     ← konfigurasi terpusat kredensial & platform (tidak bisa diakses web)
│   ├── database.php            pengaturan parameter database
│   ├── platforms/              konfigurasi terpisah tiap platform media sosial
│   │   ├── facebook.json       App ID, App Secret, extra_scopes, endpoint Graph/dialog, webhook_verify_token
│   │   ├── instagram.json      Instagram app ID/Secret (Login Instagram), redirect_uri, endpoint, webhook_verify_token
│   │   ├── threads.json        Threads app ID/Secret, redirect_uri, endpoint, webhook_verify_token
│   │   ├── twitter.json        Client ID/Secret + redirect_uri (dipakai); API Key/Bearer Token (belum dipakai)
│   │   └── tiktok.json         Client Key & Secret + redirect_uri (dipakai)
│   └── samples/                template tanpa rahasia (database.sample.php dan platforms/*.json)
├── cron/
│   └── run_schedule.php        pengiriman jadwal tiap menit + perpanjangan token (hanya lewat CLI)
├── database/
│   ├── schema.sql              skema dasar (users, login_attempts, settings, activity_logs)
│   ├── social.sql              tabel sosial media (akun, pool, jadwal) — jalankan setelah schema.sql
│   └── threads.sql             kolom expires_at untuk Threads (hanya untuk database lama)
├── storage/                    ← data runtime (tidak bisa diakses web, jangan ditimpa saat update)
│   ├── social/                 berkas media Pool
│   ├── logs/                   log aplikasi harian (app-YYYY-MM-DD.log, otomatis dihapus > 30 hari)
│   └── social_cron.json        denyut cron (dibuat otomatis)
└── tools/
    ├── hash.php                utilitas pembuat hash password aman
    └── admin.php               buat/reset administrator & diagnosa login lewat SSH
```

**Catatan kredensial.** Token akses akun media sosial (Page/Instagram/Threads) **tidak** disimpan di `config/platforms/*.json`: token didapat lewat OAuth dan disimpan terenkripsi (AES-256-GCM) di tabel `social_accounts`. Berkas JSON hanya memuat kredensial *aplikasi* (App ID/Secret) dan alamat endpoint.

## Langkah di CloudPanel
1. **Buat situs**: Sites → Add Site → *Create a PHP Site* (PHP 8.1+), isi domain.
2. **Upload** seluruh isi folder ini ke `/home/<user-situs>/htdocs/<domain>/` (File Manager atau SFTP), sehingga folder `public/` ada di dalamnya.
3. **Root Directory**: Site → Settings → atur Root Directory ke `public`. Ini penting agar `app/` dan `database/` tidak bisa dibuka dari browser. Jika menu itu tidak tersedia di versi CloudPanel Anda, letakkan isi `public/` di folder domain, pindahkan `app/` satu tingkat di atasnya, dan ubah path `../app` menjadi path barunya di semua file `public/*.php` dan `public/api/*.php`.
4. **Database**: Databases → Add Database. Catat nama, user, password. Buka database manager lalu jalankan isi `database/schema.sql`.
5. **Config**:
   - Salin `app/config.sample.php` menjadi `app/config.php`, isi `app_key` (buat dengan `openssl rand -hex 32`) dan `base_url`.
   - Salin `config/samples/database.sample.php` menjadi `config/database.php`, isi kredensial database.
   - Untuk tiap platform yang dipakai, salin `config/samples/platforms/<platform>.json` ke `config/platforms/<platform>.json` lalu isi App ID/Secret-nya. Platform yang berkasnya kosong/tidak ada tetap aman (fiturnya hanya tidak aktif).
   - Setelah ada akun sosial/API Config tersimpan, **jangan ganti `app_key`**: token terenkripsi tidak akan bisa dibuka lagi (akun harus dihubungkan ulang).
6. **Administrator**: lewat SSH (user situs) jalankan
   `php tools/hash.php 'PasswordKuat123' admin`
   lalu jalankan perintah `INSERT INTO users ...` yang tercetak di database manager. Lupa password? Pakai perintah yang sama dan jalankan `UPDATE` yang tercetak.
7. **SSL**: SSL/TLS → Actions → New Let's Encrypt Certificate. Pastikan HTTPS aktif sebelum dipakai.
8. Buka domain: harus muncul halaman login. Setelah masuk, aplikasi tampil.

## Karakter foto asli + lipsync D-ID
Karakter 2D sudah dihapus. Karakter sekarang adalah **foto asli** (Langkah 3 → Pilih Karakter Avatar → ＋ Upload Foto, beri nama dan jenis suara). Karakter tersimpan di browser dan bisa dipilih lagi.

1. Administrator Utama: ⚙ Pengaturan → tab **Avatar** → tempel API key (studio.d-id.com → Account → API). Tombol *Test Koneksi* menampilkan sisa kredit.
2. Langkah 3: generate suara seperti biasa.
3. Langkah 4: Render Video. Foto + suara dikirim ke D-ID (`api/ai-proxy.php`), hasilnya video wajah bicara yang ditempel sebagai presenter di video akhir (tanpa bingkai; posisi & ukuran bisa diatur, latar polos otomatis dibuat transparan).
4. Hasil D-ID disimpan selama halaman terbuka: re-render dengan foto + suara yang sama **tidak memotong kredit lagi**. Ubah teks/suara atau muat ulang halaman = kredit terpakai lagi.
5. Matikan centang *Lipsync D-ID* untuk memakai foto statis (tanpa kredit). Jika D-ID gagal, render otomatis jatuh ke foto statis dan memberi tahu alasannya.

Kelola karakter: kartu karakter dan panel karakter aktif punya tombol **Edit** dan **Hapus**. Edit membuka form untuk mengganti nama, foto (📷 Ganti Foto), kategori suara, dan suara per provider (Google TTS, OpenAI TTS, ElevenLabs nama + Voice ID). Mengganti suara mengosongkan audio yang sudah di-generate; mengganti foto membuat D-ID memproses ulang (memakai kredit).

Kredit D-ID: panel avatar menampilkan *Sisa kredit D-ID* (tombol *cek*), diperbarui otomatis setelah lipsync. Sebelum memanggil D-ID, aplikasi meminta konfirmasi; Batal = foto statis tanpa kredit.

Gerak badan: pengaturan avatar punya pilihan *Mati / Halus / Hidup*. Badan bernapas dan bergoyang mengikuti volume suara; titik tumpunya di tepi bawah video sehingga potongan bawah foto tetap menempel. Tangan tidak bergerak (itu hanya ada di avatar D-ID Premium+/Agents). Tidak memakai kredit.

Latar foto: pilihan *Transparan otomatis* menghapus latar hanya bila foto berlatar polos (dinding polos / green screen); latar ramai dibiarkan apa adanya. *Paksa hapus latar* memaksa penghapusan, *Apa adanya* menampilkan foto utuh.

Catatan: key D-ID **tidak dikirim ke browser akun selain Administrator Utama**; semua panggilan lewat `api/ai-proxy.php`. Nginx/CloudPanel perlu `client_max_body_size` minimal 20M (unggah suara). Foto dan suara dikirim ke D-ID, jadi pakai foto milik sendiri atau yang sudah berizin; D-ID menolak foto selebriti/konten tidak pantas. Karakter tersimpan per browser (bukan per akun).

## Level akun
| Level | Akses |
|---|---|
| `superadmin` (Administrator Utama) | semua fitur, ⚙ Pengaturan (termasuk tab AI/Tema, Gambar, Suara, Avatar), halaman 🔗 Akun Sosial, kelola semua akun. Hanya bisa dibuat lewat database. |
| `admin` | memakai studio dan mengelola akun `user` |
| `user` | memakai studio saja |

## Keamanan yang sudah diterapkan
Password di-hash (bcrypt), sesi cookie `HttpOnly`/`Secure`/`SameSite`, token CSRF, pembatasan percobaan login, semua endpoint API memeriksa level di server, API key disimpan terenkripsi (AES-256-GCM) di database. Kredensial aplikasi (DB, App Secret) dipisah ke `config/` di luar folder web, header `Strict-Transport-Security` aktif di HTTPS, sesi memakai `use_strict_mode`, dan login/kelola akun/putus akun sosial tercatat di log audit (lihat di bawah).

## Catatan penting
- **API key** disimpan di server dan hanya Administrator Utama yang bisa mengubahnya, tetapi aplikasi masih memanggil penyedia AI langsung dari browser, jadi key ikut dikirim ke browser setiap akun yang login (terlihat lewat DevTools). Tahap berikutnya: proxy PHP agar key tidak pernah keluar dari server.
- **Video hasil render 3 hari** masih tersimpan di browser masing-masing (IndexedDB), belum di server. Perpustakaan Gambar sudah di server.
- Jika situs lewat Cloudflare proxy, pembatasan login berdasarkan IP kurang akurat; pembatasan per username tetap berlaku.

## Log, audit, dan webhook

- **Log teknis**: `storage/logs/app-YYYY-MM-DD.log`, satu baris per kejadian (`ERROR`, `WARN`, `INFO`, `AUDIT`). Error server, kegagalan refresh token, dan penolakan webhook tercatat di sini — mulai dari sini kalau ada "Kesalahan server". Log lebih dari 30 hari dihapus otomatis. Nilai bernama `password/token/secret/key` disensor.
- **Audit**: login berhasil/gagal, logout, tambah/reset/hapus akun, ganti password, dan putus akun sosial juga masuk tabel `activity_logs` (dibuat otomatis).
  Contoh: `SELECT created_at, actor, action, detail, ip FROM activity_logs ORDER BY id DESC LIMIT 50;`
- **Webhook** (Facebook, Instagram, Threads): `https://DOMAIN/api/social/<platform>.php?a=webhook`. Nonaktif sampai `webhook_verify_token` diisi di `config/platforms/<platform>.json`. Webhook hanya memverifikasi (token & tanda tangan `X-Hub-Signature-256`) lalu **mencatat ke log**; tidak mengubah data apa pun. X dan TikTok belum memiliki webhook.
- **Status per platform**: `api/social/<platform>.php?a=status` (kredensial terisi? jumlah akun & jadwal menunggu), `?a=accounts`, dan `?a=publish` (kirim satu jadwal milik platform itu).

## Panduan pengembangan

**Menambah platform baru** (mis. mengaktifkan X):
1. `config/platforms/<platform>.json` + daftarkan peta kuncinya di `PLATFORM_KEYMAP` (`app/bootstrap.php`).
2. Tulis modul `app/libraries/social/<platform>.php` (fungsi `xxx_publish()`, OAuth, refresh token) dan tambahkan namanya di daftar `app/social_lib.php`.
3. Daftarkan di `SOCIAL_PLATFORMS` (`app/libraries/social/endpoint.php`): ubah `live` menjadi `true`, isi `secrets`/`verify` kalau ada webhook.
4. Sambungkan ke pengiriman: tambahkan platform ke daftar yang diizinkan dan cabang pemanggilannya di `social_publish_post()` (`queue.php`).
5. `public/api/social/<platform>.php` sudah ada sebagai kerangka (3 baris).

**Konvensi**: logika bersama di `app/`, `public/` hanya berisi pintu masuk tipis; kredensial hanya di `config/`; error dicatat lewat `Logger::error()` (bukan `error_log()`); aksi penting lewat `Logger::audit()`; fungsi global lama (`db()`, `csrf_ok()`, `enc()`, `dec()`, `json_out()`) tetap tersedia sebagai jalan pintas ke `Database`/`Security`.

## Migrasi dari struktur lama

| Dulu | Sekarang |
|---|---|
| `app/config.php` berisi DB, Meta, Instagram, Threads | `app/config.php` (app_key, base_url) + `config/database.php` + `config/platforms/*.json`. Model lama **masih terbaca** kalau berkas baru belum ada |
| `app/social_lib.php` (satu berkas ±1000 baris) | `app/social_lib.php` sebagai pemuat + `app/libraries/social/*.php` |
| `public/api/did.php` | `public/api/ai-proxy.php` (`?svc=did`) |
| `api/social.php?a=pages\|pages_save\|pages_cancel\|pages_refresh\|diag` | `api/social/facebook.php?a=...` |
| Validasi login di `login.php` | Form di `login.php`, validasi di `api/auth.php` |
| `error_log()` | `Logger::error()` → `storage/logs/` |

Yang **tidak** berubah: `api/oauth.php` (redirect URI di dashboard Meta tetap valid), `api/pool.php`, `api/media.php`, `api/users.php`, `api/config.php`, `logout.php`, skema database, format enkripsi, dan cron (`cron/run_schedule.php`).

## Instagram: login langsung (tanpa Facebook Page)

Sebelumnya tombol **+ Hubungkan** Instagram memakai Login Facebook, jadi yang diminta selalu akun Facebook (sesi Instagram di browser tidak dipakai). Sekarang tersedia **Login Instagram**:

1. Dashboard Meta → app kamu → **Add product → Instagram** → **API setup with Instagram login**.
2. Salin **Instagram app ID** dan **Instagram app secret** (berbeda dari App ID/Secret Meta biasa) ke `config/platforms/instagram.json` → `app_id`, `app_secret`.
3. Di halaman yang sama, **Business login settings** → *OAuth redirect URIs*: `https://DOMAIN-KAMU/api/oauth.php?p=instagram`.
4. Selama app masih mode *Development*: tambahkan akun Instagram yang mau dihubungkan sebagai **Instagram Tester** (App roles → Roles → Instagram Testers), lalu terima undangannya di Instagram (Setelan → Situs web dan aplikasi → Undangan tester).
5. Akun harus berstatus **Professional** (Business/Creator).

Cara kerja: **+ Hubungkan** membuka layar login Instagram dan langsung memakai akun yang sedang login di browser. **+ Tambah Akun** memaksa layar login muncul lagi supaya bisa memilih akun Instagram lain. Token berlaku 60 hari dan diperpanjang otomatis oleh cron (`run_schedule.php`) serta sebelum posting kalau hampir habis. Kalau `app_id`/`app_secret` di `instagram.json` kosong, studio tetap memakai cara lama (Login Facebook + Page). Akun lama yang dihubungkan lewat Facebook tetap berjalan; hubungkan ulang lewat Login Instagram untuk memindahkannya.

## X (Twitter): login langsung dan publish

Publish: teks + gambar (maks 4; carousel lebih dari 4 gambar memakai 4 pertama), atau teks + 1 video. Teks otomatis dimuat ke 280 karakter (atau caption X manual dari panel jadwal).

1. X Developer Portal → app kamu → **User authentication settings** → aktifkan **OAuth 2.0**, *Type of App* = **Web App, Automated App or Bot** (confidential client), izin **Read and write**.
2. **Callback URI**: `https://DOMAIN-KAMU/api/oauth.php` (cek URI persis yang dikirim: `/api/oauth.php?p=x&uri=1`).
3. Salin **OAuth 2.0 Client ID** dan **Client Secret** ke `config/platforms/twitter.json` → `client_id`, `client_secret`.
4. Studio → Akun Sosial → X → **+ Hubungkan**. Scope yang diminta: `tweet.read tweet.write users.read media.write offline.access`.

Token akses X hanya berlaku 2 jam; refresh token berganti setiap dipakai. Keduanya disimpan terenkripsi dalam satu kolom `token_enc` (JSON), dan diperpanjang otomatis sesaat sebelum posting. Tidak ada perpanjangan lewat cron. Kalau refresh gagal, hubungkan ulang akunnya.

## TikTok: login langsung dan publish (Direct Post)

Publish: video (1 file) atau foto/carousel (semua gambar, PNG otomatis jadi JPEG). TikTok mengunduh media dari URL tertanda tangan studio (`api/media.php`), lalu studio menunggu sampai status `PUBLISH_COMPLETE`.

1. TikTok Developer Portal → app kamu → tambahkan produk **Login Kit** dan **Content Posting API** (aktifkan **Direct Post**). Scope yang dipakai: `user.info.basic`, `video.publish`.
2. Login Kit → **Redirect URI**: `https://DOMAIN-KAMU/api/oauth.php` (cek URI persis yang dikirim: `/api/oauth.php?p=tiktok&uri=1`).
3. **URL properties** → verifikasi domain atau prefix `https://DOMAIN-KAMU/` (berkas `tiktok…txt` di `public/` dipakai untuk ini; JANGAN dihapus). Tanpa ini publish gagal dengan `url_ownership_unverified`.
4. Salin **Client key** dan **Client secret** ke `config/platforms/tiktok.json`.
5. Studio → Akun Sosial → TikTok → **+ Hubungkan**.

**Penting — sebelum app lolos audit TikTok**, semua post dipaksa **privat** (hanya terlihat oleh pemilik akun) dan hanya sebagian kecil pengguna per 24 jam yang boleh memakainya; selama app masih mode sandbox, akun harus ditambahkan sebagai *Target User*. Audit diajukan lewat portal setelah integrasi diuji. Studio memilih `PUBLIC_TO_EVERYONE` kalau ditawarkan TikTok, selain itu `SELF_ONLY`. Post privat yang sudah terbit tidak otomatis menjadi publik setelah audit lolos.

Token akses TikTok berlaku sekitar 24 jam; refresh token jauh lebih lama. Keduanya disimpan terenkripsi dalam satu kolom `token_enc` (JSON) dan diperpanjang otomatis sesaat sebelum posting. Batas TikTok: 6 permintaan init per menit per akun, judul video 2200 karakter, judul foto 90 karakter (deskripsi 4000).

**Musik otomatis (post foto/carousel).** Di form *Jadwalkan Postingan Baru*, begitu ada akun TikTok dicentang dan kontennya gambar/carousel, muncul centang **🎵 Tambahkan musik otomatis di TikTok**. Kalau dicentang, jadwal TikTok itu disimpan dengan `scheduled_posts.tt_music = 1` dan dikirim dengan `post_info.auto_add_music = true`. Lagunya dipilih TikTok (musik rekomendasi) — API tidak menyediakan pilihan lagu — dan bisa diganti pemilik akun di aplikasi TikTok. Tidak berlaku untuk video. Kolom `tt_music` dibuat otomatis (`social_ensure_post_cols()`); kalau user database tidak boleh `ALTER`, jalankan barisnya di `database/social.sql`. Pilihan centang terakhir diingat di browser (`ing_tt_music`). Instagram, Facebook, Threads, dan X tetap tanpa musik: API Instagram hanya menerima musik untuk Reels, bukan gambar/carousel.

## YouTube (posting video)

Login Google (OAuth 2.0), upload resumable lewat YouTube Data API v3. Kredensial di `config/platforms/youtube.json` (`client_id`, `client_secret`, opsional `redirect_uri`, `privacy`, `shorts`). Authorized redirect URI di Google Cloud Console harus persis sama dengan `base_url/api/oauth.php` (cek: `api/oauth.php?p=youtube&uri=1`). Token akses berlaku 1 jam, refresh token disimpan terenkripsi di `token_enc` (JSON) dan diperpanjang otomatis sebelum upload.

- Hanya video; foto/carousel ditolak saat penjadwalan.
- Judul = baris pertama caption tanpa hashtag (maks 100 karakter); deskripsi = caption lengkap + `#Shorts` (matikan dengan `"shorts": "0"`).
- Privasi bawaan `public`. App Google yang belum diverifikasi: video hasil upload API dikunci privat oleh YouTube. Kuota bawaan 10.000 unit/hari, satu upload 1.600 unit.
- Kode: `app/libraries/social/youtube.php`, endpoint `public/api/social/youtube.php`.

## Gaya bahasa caption (✍ Caption & Hashtag)

Kartu Caption & Hashtag punya tiga kolom tambahan:

- **Gaya bahasa** (`#cap-style`) — gaya umum (Standar, Formal, Jurnalistik, Santai, Gaul Gen Z, Anak Jaksel, Humor, Bercerita, Promosi, Edukatif, Inspiratif) dan logat daerah dikelompokkan per pulau: Sumatera (Aceh, Medan, Batak, Nias, Minang, Melayu Riau/Kepri, Jambi, Palembang, Bengkulu, Lampung, Bangka Belitung), Jawa (Betawi, Sunda, Cirebon/Indramayu, Banten, Jawa Tengah, Yogyakarta, Ngapak, Jawa Timuran, Malang, Madura, Osing), Bali & Nusa Tenggara (Bali, Sasak, Sumbawa/Bima, Kupang/NTT), Kalimantan (Pontianak, Banjar, Kalteng, Kaltim/Kaltara), Sulawesi (Makassar/Bugis, Toraja, Mandar, Palu, Manado, Gorontalo, Kendari/Buton), Maluku & Papua (Ambon, Ternate, Papua).
- **Tingkat logat** (`#cap-style-lv`, hanya muncul untuk logat daerah) — *Biasa* (Indonesia santai + sedikit kata khas), *Sedang* (logat jelas), *Gaul daerah* (kental, gaya anak muda setempat).
- **Instruksi tambahan** (`#cap-extra`, maks 300 karakter) — teks bebas yang ikut dikirim ke AI.

Gaya **Standar** tanpa instruksi tambahan menghasilkan prompt yang sama persis seperti sebelumnya. Untuk gaya lain, aturan "bahasa setara SMP" diganti aturan gaya; aturan fakta, SEO, batas karakter platform, dan format JSON tetap berlaku. Kata kunci utama, hashtag, dan alt text selalu bahasa Indonesia baku supaya tetap mudah dicari. Daftar gaya ada di `CAP_STYLE_GROUPS` (`app/studio.html`); menambah daerah baru cukup satu baris `[id, label, ciri khas]`. Pilihan terakhir diingat di browser (`ing_cap_style`, `ing_cap_style_lv`, `ing_cap_extra`).

## Recreate Video (menu ♻ ketiga)

Mengemas ulang video yang sudah ada: tempel link → atur judul, desain, dan musik → render di server. Pipeline-nya tiga langkah.

1. **Prompt & Tema** — tempel link Instagram Reels, TikTok, atau YouTube Shorts lalu klik **Proses**. Server mengunduh videonya (yt-dlp) di latar belakang; studio menampilkan persen unduhan, lalu pemutar video beserta akun sumber, judul, caption, dan hashtag. Dari teks itu AI mengusulkan 5 tema (isi videonya tidak dianalisis). Kalau video tidak punya caption atau API key AI belum diisi, tulis tema/judul sendiri di kolom manual. Link yang tidak bisa diunduh bisa diganti dengan **unggah file video**.
2. **Edit** — kartu *Judul & Thumbnail* yang sama dengan menu Generated Video (satu kartu `#thumb-card`, dipindah ke `#thumb-slot-rc`), dengan latar berupa frame video sumber yang dipilih lewat slider. Di bawahnya:
   - **Tampilan judul di video**: *Cover di awal* (cover 2/3/5 detik, lalu video diputar penuh — pilih isi layar atau utuh dengan latar blur) atau *Menempel sepanjang video* (judul/frame tetap terlihat; posisi video mengikuti "Posisi & zoom gambar").
   - **Musik**: unggah file audio (MP3/M4A/WAV/OGG, maks 60 MB) atau ambil audio dari link video TikTok/Instagram/YouTube lain. Ada pengatur volume musik, volume suara asli (0% = suara asli diganti musik), dan detik mulai musik. Musik diulang otomatis kalau lebih pendek dari video. Lagu dari pustaka musik TikTok/Instagram tidak bisa diambil lewat API resmi, jadi tidak tersedia di sini.
3. **Proses Video** — tombol **Proses Video** mengirim desain ke server; ffmpeg merender MP4 9:16 (H.264 + AAC, 30 fps) di latar belakang dan studio menampilkan persennya. Halaman boleh ditutup: saat dibuka lagi, pemantauan berlanjut. Hasil bisa diputar, diunduh, atau **disimpan ke Pool Media** untuk dijadwalkan. Kartu Caption & Hashtag juga tampil di sini; bahannya diambil dari caption video sumber dan akun sumber ditulis sebagai kredit (`Video by: @akun (Platform)`).

**🎞 Video Tersimpan** di langkah 3 adalah daftar hasil render di server, terpisah per pengguna, dan dihapus otomatis setelah 3 hari (video sumber dan musiknya juga). Video yang sudah disimpan ke Pool Media tidak ikut terhapus.

**Hak cipta.** Fitur ini mengunduh dan memakai ulang video serta audio orang lain. Gunakan hanya untuk konten milik sendiri atau yang sudah diizinkan pemiliknya; platform bisa membisukan atau menurunkan unggahan yang melanggar.

### Pemasangan di server

- **ffmpeg + ffprobe** (sudah dipakai untuk TikTok) dan **exec()** PHP harus aktif.
- **yt-dlp** untuk unduhan dari link:
  ```
  sudo curl -L https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp -o /usr/local/bin/yt-dlp
  sudo chmod a+rx /usr/local/bin/yt-dlp
  ```
  Perbarui berkala dengan `sudo yt-dlp -U` — platform sering berubah, dan yt-dlp lama adalah penyebab paling umum unduhan gagal. Tanpa yt-dlp, menu tetap bisa dipakai lewat unggah file.
- Instagram (dan kadang TikTok) bisa meminta login. Kalau unduhan ditolak, ekspor cookies akun ke berkas format Netscape dan isi `ytdlp_cookies` di `app/config.php`.
- Folder `storage/recreate/` dibuat otomatis dan harus bisa ditulis user PHP.
- Unggah file video/audio dibatasi `upload_max_filesize` dan `post_max_size` PHP serta `client_max_body_size` nginx.
- Kunci opsional di `app/config.php` (contoh di `app/config.sample.php`): `ytdlp_bin`, `ffmpeg_bin`, `ffprobe_bin`, `ytdlp_cookies`, `recreate_max_mb` (bawaan 300), `recreate_max_minutes` (bawaan 10).
- Pembersihan 3 hari dijalankan `cron/run_schedule.php` sekali per jam, dan juga setiap kali daftar Video Tersimpan dibuka.

Kalau ada program yang belum terpasang, langkah 1 menampilkan peringatannya (`api/recreate.php?a=tools`).

### Berkas

| Berkas | Isi |
|---|---|
| `app/libraries/recreate_lib.php` | Unduh (yt-dlp), musik, penyusun perintah ffmpeg (`rc_ffmpeg_cmd`), pantau proses, daftar, pembersihan. Tanpa tabel database: tiap sumber/hasil punya folder + `meta.json` di `storage/recreate/`. |
| `public/api/recreate.php` | Endpoint: `tools`, `fetch`, `upload`, `src`, `music_upload`, `music_link`, `music_delete`, `render`, `job`, `list`, `file`, `delete`. |
| `app/studio.html` | Panel `#panel-r1..r3` dan blok JS `ING: RECREATE VIDEO` (objek `RC`). |

**Masa simpan.** Video sumber (hasil unduh dari link / unggahan, beserta musiknya) di `storage/recreate/src/` dihapus otomatis setelah **6 jam** (`RC_TTL_SRC`); hasil render di `storage/recreate/out/` tetap **3 hari** (`RC_TTL`). Penghapusan dijalankan cron tiap 10 menit dan setiap daftar hasil dibuka. Hasil render tidak bergantung pada sumbernya, jadi tetap bisa diunduh setelah sumbernya terhapus; untuk render ulang, proses lagi videonya di Langkah 1.

**Desain iotomagz = satu kesatuan.** Frame video, frame post, dan bumper out iotomagz hanya untuk akun yang diberi gaya desain iotomagz (kunci `frame`, tab 🎨 Gaya Desain). Untuk akun tanpa akses: `public/index.php` mengosongkan aset tertanamnya (`styles_strip_ioto_assets()` di `DesignStyles.php`), pilihan bumper tidak muncul, dan `api/recreate.php` menolak render dengan bumper (403).

**Logo iotomagz sepanjang video (khusus gaya iotomagz).** Generated Video: `drawIotoLogo()` menggambar bagian kanan-atas frame iotomagz di tiap frame isi video (fase 2), tidak di bumper out. Recreate Video mode cover: klien mengirim `logo:true`, `rc_ffmpeg_cmd()` menempelkan `app/assets/ioto-logo.png` (potongan `RC_LOGO_BOX`, skala mengikuti ukuran video) di atas video utama sebelum disambung cover dan bumper. Mode overlay tidak memakainya karena logo sudah ada di gambar overlay.

**Bumper out iotomagz (khusus gaya iotomagz, Langkah 2 → Tampilan judul di video).** Tiga pilihan: *Tambahkan di akhir video* (bawaan), *Ganti bumper out video sumber* (N detik terakhir video sumber, gambar dan suaranya, dibuang lalu disambung bumper iotomagz), atau *Tanpa bumper out*. Tombol **🔍 Cek titik potong** membuka pemutar kecil: geser ke detik pertama bumper lama lalu klik **✂ Potong mulai dari posisi ini**. Bumper tampil sendirian (judul/frame tidak menimpanya); musik tambahan tetap berjalan sampai bumper selesai. Klipnya ada di `app/assets/ioto-bumper.mp4` (1080×1920, 5 detik, tanpa audio); ganti file itu untuk mengganti bumper. Opsi render: `bumper` (`add`|`replace`) dan `cut_end` (detik).

**Posisi & ukuran kotak teks (khusus Recreate Video).** Kontrol "Posisi & zoom gambar" di editor judul berubah fungsi di menu ini: slider **Ukuran** (30–300%) dan tombol panah menggeser / mengubah ukuran kotak judul (`HMADJ.txt`), bukan gambarnya; video selalu memenuhi layar. Berlaku untuk cover maupun overlay. Tombol "Pas (tanpa crop)" disembunyikan. Pada gaya berbasis kotak (Kartu Putih, Neon, Breaking, Outline, Stiker, Kaca Blur) hanya kotak judul yang bergerak; pada iotomagz panel judul bawah yang bergerak (logo atas tetap); pada gaya frame penuh (Frame Kota WOW, Inversi) frame dan judulnya bergerak sebagai satu kesatuan. **Humas Media dikecualikan**: di gaya itu kontrol tetap "Posisi & zoom gambar" dan mengatur video di dalam bingkainya seperti semula. Di Generated Video kontrol ini tetap mengatur gambar (`HMADJ.vid`). Nilainya tidak disimpan antar sesi.

Cara overlay dibuat (mode *Menempel sepanjang video*): desain digambar dua kali di kanvas, sekali di atas gambar hitam polos dan sekali di atas putih polos seukuran video. Selisihnya menjadi tingkat tembus pandang tiap piksel, sehingga semua gaya desain (termasuk frame kota) otomatis didukung tanpa kode khusus per gaya. Posisi video dibaca dari transformasi kanvas saat gambar itu digambar, lalu ffmpeg menaruh video di posisi yang sama dan menimpanya dengan overlay PNG. Paling banyak 2 proses latar per pengguna berjalan bersamaan.

## Langkah 1 — Link Artikel & Postingan Sosmed (Single / Multi link)

Kartu **🔗 Link Artikel & Postingan Sosmed** di *Prompt & Tema* punya dua mode (pilihan diingat di browser):

- **Single link** — satu link, artikel **atau** postingan sosmed. Isinya masuk ke *Prompt Konten*, nama media/akun terisi otomatis untuk kredit foto.
- **Multi link** — 2–8 link (satu per baris, boleh campur artikel & sosmed). Semua dibaca (3 sekaligus), digabung AI jadi **satu rangkuman** (topik, poin kunci, perbedaan sudut pandang, hal yang perlu dicek), lalu AI memberi **4 rekomendasi angle konten** (judul, hook, alasan, format, tone, audiens, sumber yang dipakai). Klik satu angle → prompt gabungan terisi → **✦ Susun Tema dari Angle Terpilih**. Tersedia juga *Pakai rangkuman saja* dan *↻ Buat ulang*. Link yang gagal dibaca dilewati, sisanya tetap digabung.

**Platform yang dibaca:** Instagram, Facebook, TikTok, Threads, X/Twitter, YouTube, Reddit, Bluesky, LinkedIn, Pinterest, Telegram (+ artikel web biasa).

**Cara kerja** — `api/fetch.php?a=social&url=...` (hanya untuk user login, anti-SSRF sama seperti `a=page`/`a=img`) memakai `app/libraries/SocialReader.php`:

| Platform | Sumber data (berurutan) |
|---|---|
| X | API publik FxTwitter (teks utuh, foto, kutipan) → oEmbed X → Open Graph |
| TikTok | oEmbed TikTok → Open Graph |
| Instagram | oEmbed Meta (jika `meta_app_id/secret` diisi & fitur *oEmbed Read* aktif) → Open Graph → halaman embed |
| Facebook | oEmbed Meta (sama) → Open Graph |
| Threads, LinkedIn, Pinterest, Telegram | Open Graph (pratinjau link) |
| YouTube | oEmbed + deskripsi video |
| Reddit | JSON publik → Open Graph |
| Bluesky | API publik AppView |

**Batasan yang perlu diketahui**
- Hanya postingan **publik**. Privat / perlu login / dihapus / diblokir platform → pesan jelas, dan user bisa menempel isi manual di Prompt Konten.
- Postingan **video** (TikTok, Reel, YouTube): yang terbaca hanya caption/judul/deskripsi, bukan isi suara atau gambar. Sistem memberi catatan ini otomatis.
- Instagram & Facebook sering membatasi akses dari IP server; hasilnya bisa bervariasi. Mengisi App ID/Secret Meta di `config/platforms/facebook.json` dan mengaktifkan *oEmbed Read* meningkatkan keberhasilan.
- Rangkuman & angle memakai AI yang dipilih di ⚙ Pengaturan (butuh API key). AI diminta memakai hanya isi sumber dan menandai klaim yang bertentangan di bagian "Perlu dicek".

## 📥 Kotak masuk dari Analisaas (tombol "Send proses")
Ringkasan isu dari Analisaas masuk ke **Buat Konten Baru → Prompt & Tema**.
- **Aktifkan**: isi `'inbox_token'` di `app/config.php` (min. 32 karakter, `openssl rand -hex 32`) dan salin nilai yang sama ke `ING_STUDIO_TOKEN` di `.env` Analisaas. Kosong = endpoint menjawab 503.
- **Alur**: Analisaas `POST api/inbox.php?a=receive` (header `X-Inbox-Token`) → disimpan di tabel `inbox_items` (dibuat otomatis; ada juga di `database/schema.sql`) selama 48 jam → tab baru membuka `index.php?inbox=<id>`. Belum login: tujuan diingat di sesi dan `api/auth.php` meneruskan setelah login.
- **Form yang terisi**: Prompt Konten (judul, wilayah, kategori, sentimen, skor, ringkasan, sumber), kolom link (Single = link pertama, Multi = semua), nama media untuk kredit "Source by", plus kartu "Dikirim dari Analisaas". Susun Tema tidak dijalankan otomatis.
- **Keamanan**: token dibandingkan dengan `hash_equals`; payload dibatasi 64 KB dan dibersihkan (hanya tautan http/https); id acak 48 hex; satu kiriman diklaim akun pertama yang membukanya (akun lain ditolak); kejadian `inbox.terima` tercatat di audit.
- **Berkas**: `app/libraries/Inbox.php`, `public/api/inbox.php`, `applyInbox()` di `app/studio.html`.
