# Log Update — ING Studio AI

Catatan perubahan per paket update. Yang terbaru di atas. Timpa file sesuai struktur folder; tidak ada perubahan database.

## 2026-12-04 (1) — Platform YouTube kembali + video sumber Recreate dihapus setelah 6 jam

**Perubahan**
- **YouTube sebagai platform posting** (setara Instagram/TikTok/X): tombol Hubungkan di Akun Sosial, pilihan akun di penjadwalan Pool Media, antrean & kirim otomatis lewat cron, dan opsi YouTube di Generate Caption (baris pertama = judul).
  - Login Google (OAuth 2.0, izin `youtube.upload` + `youtube.readonly`), satu akun = satu channel. Token diperpanjang otomatis.
  - Upload video resumable per 8 MB (potongan gagal dilanjutkan dari posisi terakhir). Judul diambil dari baris pertama caption (tanpa hashtag, maks 100 karakter), deskripsi = seluruh caption + `#Shorts`.
  - Hanya video: menjadwalkan foto/carousel ke YouTube ditolak dengan pesan jelas.
  - Opsi di `config/platforms/youtube.json`: `privacy` (public/unlisted/private, bawaan public), `shorts` ("0" = tanpa #Shorts otomatis).
- `public/api/oauth.php` kini juga memuat alur **X** dan **TikTok** (fungsinya sudah ada di library, tetapi berkas oauth.php versi folder ini belum memanggilnya). Tambah `&uri=1` untuk melihat redirect_uri persis yang dikirim (`?p=youtube&uri=1`, dst).
- `redirect_uri` opsional di `twitter.json` dan `tiktok.json` sekarang benar-benar terbaca (sebelumnya tidak dipetakan di `bootstrap.php`).
- **Video sumber hasil unduh link (Recreate Video)** disimpan sementara hanya **6 jam** (sebelumnya 30 jam), lalu dihapus otomatis. Pembersihan dijalankan cron tiap **10 menit** (sebelumnya tiap jam) dan saat daftar dibuka. Hasil render tetap 3 hari.

**Yang perlu kamu lakukan sekali**
1. Google Cloud Console → buat project → aktifkan **YouTube Data API v3** → OAuth consent screen → Credentials → OAuth client ID (Web application).
2. Authorized redirect URI: `https://DOMAIN/api/oauth.php` (cek persisnya di `/api/oauth.php?p=youtube&uri=1`).
3. Isi `client_id` dan `client_secret` di `config/platforms/youtube.json`, lalu buka Akun Sosial → YouTube → + Hubungkan.
4. Cron harus jalan tiap menit (`cron/run_schedule.php`) agar pembersihan 6 jam dan jadwal berjalan tepat.
- Catatan Google: selama app belum diverifikasi, YouTube mengunci video hasil upload API menjadi **privat**, dan kuota bawaan 10.000 unit/hari (± 6 upload/hari).

**File berubah**
- `app/libraries/recreate_lib.php`
- `app/libraries/social/queue.php`
- `app/libraries/social/endpoint.php`
- `app/libraries/social/core.php`
- `app/social_lib.php`
- `app/bootstrap.php`
- `app/studio.html`
- `public/api/oauth.php`
- `public/api/social.php`
- `cron/run_schedule.php`
- `dokumentasi_readme_ing_studio_ai.md`
- `LOG_UPDATE.md`

**File baru**
- `app/libraries/social/youtube.php`
- `public/api/social/youtube.php`
- `config/platforms/youtube.json` (kosong, isi kredensial)
- `config/samples/platforms/youtube.json`

## 2026-12-03 (1) — Hasil Recreate Video tidak lagi melebihi batas upload Pool Media

**Perubahan**
- Recreate Video: encode hasil render dibuat lebih hemat. CRF 21 menjadi 24, audio 160k menjadi 128k, dan bitrate video dibatasi menurut durasi total supaya hasil tidak melebihi 90 MB (maksimal 4 Mbps). Sebelumnya video 2,5 menit bisa mencapai 133 MB dan gagal masuk Pool Media karena batas upload 100 MB Cloudflare.
- Batas ukuran bisa diubah lewat kunci opsional `recreate_out_max_mb` di `app/config.php` (bawaan 90).
- Pool Media: sebelum mengunggah, ukuran video dicek di browser. Jika lebih dari 95 MB, muncul pesan yang jelas (bukan lagi saran mengubah nginx/PHP). Pesan error 413 juga diperjelas.
- Catatan server: tambahkan `client_max_body_size 512m;` di blok `server` 80/443 dan blok `listen 8080` pada Vhost CloudPanel.

**File berubah**
- `app/libraries/recreate_lib.php`
- `app/studio.html`
- `LOG_UPDATE.md`

**File baru**
- (tidak ada)

## 2026-11-14 (6) — Percantik gambar AI + Latar AI untuk thumbnail

**Perubahan**
- **✨ Percantik gambar** (AI mengedit foto: cahaya dan warna ditata ulang, isi gambar dipertahankan):
  - Langkah 2 (Generate Gambar, menu Post dan Video): tombol ✨ di tiap gambar unggahan. Hasil menggantikan gambar itu; aslinya disimpan dan bisa dikembalikan ("↩ Kembalikan asli").
  - Editor thumbnail (Generated Video dan Recreate Video): tombol "✨ Percantik latar" untuk latar yang sedang dipakai.
  - Empat gaya: Studio lighting, Cerah & tajam, Sinematik, Latar bersih, ditambah kolom instruksi bebas.
  - Memakai provider gambar yang aktif di Pengaturan: OpenAI GPT Image atau OpenRouter Image. Pollinations tidak mendukung edit foto (muncul pesan untuk ganti provider).
- **✦ Buat latar AI** di editor thumbnail: membuat gambar latar thumbnail/cover dari tema yang dipilih (otomatis) atau dari deskripsi yang diketik. Tidak menambah scene; hanya mengganti latar thumbnail. Ada tautan "Kembali ke latar asli".
- **Izin per akun** untuk Percantik gambar: Pengaturan → 🎨 Gaya & Fitur → Akses per akun → Aktifkan / Nonaktifkan. Administrator Utama selalu aktif, Admin aktif bawaan, User nonaktif sampai diaktifkan. Admin hanya bisa memberi fitur yang ia miliki. "Buat latar AI" tidak dibatasi (sama seperti generate gambar biasa).
- Tab Pengaturan "Gaya Desain" berganti nama menjadi "Gaya & Fitur".

**File berubah**
- `app/studio.html`
- `app/libraries/DesignStyles.php`
- `public/api/styles.php`
- `public/api/users.php`
- `public/index.php`
- `dokumentasi_readme_ing_studio_ai.md`
- `LOG_UPDATE.md`

**File baru**
- (tidak ada)

## 2026-11-14 (5) — Logo iotomagz sepanjang video (khusus gaya iotomagz)

**Perubahan**
- Generated Video, gaya iotomagz: logo iotomagz kanan-atas tampil di sepanjang isi video (di atas gambar, avatar, dan subtitle). Cover di awal sudah memuat logo dari frame-nya; bumper out tanpa logo.
- Recreate Video, gaya iotomagz:
  - tampilan *Cover di awal*: logo ditempel server (ffmpeg) di atas video sumber sepanjang video; tidak di bumper out,
  - tampilan *Menempel sepanjang video*: tidak berubah, logo sudah menjadi bagian dari frame yang menempel.
- Hanya untuk akun yang diberi gaya iotomagz (server menolak permintaan logo dari akun tanpa akses). Gaya desain lain tidak berubah.

**File berubah**
- `app/studio.html`
- `app/libraries/recreate_lib.php`
- `public/api/recreate.php`
- `dokumentasi_readme_ing_studio_ai.md`
- `LOG_UPDATE.md`

**File baru**
- `app/assets/ioto-logo.png` (logo yang kamu kirim, dipakai ffmpeg di server)

## 2026-11-14 (4) — Masa simpan sumber 30 jam, bumper out iotomagz, akses desain iotomagz

**Perubahan**
- Recreate Video: video sumber (hasil unduh dari link / unggahan, beserta musiknya) dihapus otomatis setelah **30 jam** (sebelumnya 3 hari). Hasil render tetap 3 hari.
- Recreate Video, gaya iotomagz: pilihan **Bumper out iotomagz** di Langkah 2 → Tampilan judul di video:
  - *Tambahkan di akhir video* (bawaan),
  - *Ganti bumper out video sumber*: N detik terakhir video sumber (gambar dan suara) dipotong, lalu disambung bumper out iotomagz. Ada tombol **Cek titik potong** untuk menentukan detiknya dari pratinjau,
  - *Tanpa bumper out*.
- Desain iotomagz diperlakukan satu kesatuan (frame video, frame post, bumper out): hanya untuk akun yang diberi gaya iotomagz. Akun tanpa akses tidak menerima asetnya, tidak melihat pilihan bumper, dan server menolak render dengan bumper.

**File berubah**
- `app/studio.html`
- `app/libraries/recreate_lib.php`
- `app/libraries/DesignStyles.php`
- `public/api/recreate.php`
- `public/index.php`
- `cron/run_schedule.php` (hanya komentar)
- `dokumentasi_readme_ing_studio_ai.md`

**File baru**
- `app/assets/ioto-bumper.mp4` (bumper out iotomagz untuk ffmpeg di server)
- `LOG_UPDATE.md` (file ini)

## 2026-11-14 (3) — Humas Media dikecualikan dari kotak teks

**Perubahan**
- Recreate Video: pada gaya Humas Media, kontrol kembali menjadi "Posisi & zoom gambar" (mengatur video di dalam bingkai). Label berganti otomatis saat ganti gaya.

**File berubah**
- `app/studio.html`
- `dokumentasi_readme_ing_studio_ai.md`

## 2026-11-14 (2) — Posisi & ukuran kotak teks di Recreate Video

**Perubahan**
- Recreate Video: kontrol "Posisi & zoom gambar" menjadi "Posisi & ukuran kotak teks" (slider Ukuran 30–300% + tombol panah). Video selalu memenuhi layar. Tombol "Pas (tanpa crop)" disembunyikan di menu ini.
- Generated Video dan Generated Post tidak berubah.

**File berubah**
- `app/studio.html`
- `dokumentasi_readme_ing_studio_ai.md`

## 2026-11-14 (1) — Batas akses Gaya Desain + responsif

**Perubahan**
- Tab baru Pengaturan → 🎨 Gaya Desain: gaya bawaan User, akses per akun, kembali ke bawaan. User hanya melihat gayanya sendiri.
- User yang belum diatur hanya mendapat "Gaya bawaan User" (awal: Kartu Putih, Neon, Breaking, Outline, Stiker, Kaca Blur). Admin yang belum diatur tetap semua gaya.
- Admin hanya bisa memberi/mencabut gaya yang ia miliki; gaya lain milik User tidak ikut berubah.
- Panel Pengaturan bisa di-scroll di desktop/tablet/HP mendatar; tata letak tablet dan dialog HP diperbaiki.

**File berubah**
- `app/studio.html`
- `app/libraries/DesignStyles.php`
- `public/api/styles.php`
- `dokumentasi_readme_ing_studio_ai.md`
