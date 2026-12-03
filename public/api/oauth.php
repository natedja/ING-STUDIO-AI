<?php
declare(strict_types=1);
// Hubungkan akun sosial media lewat OAuth. Administrator Utama dan Admin.
//   ?p=facebook                → Facebook Page (Login Facebook / Meta).
//   ?p=instagram               → Instagram LANGSUNG dengan Login Instagram (butuh app_id & app_secret di
//                                config/platforms/instagram.json). Tidak perlu Facebook Page, dan memakai sesi Instagram di browser.
//                                Tambahan &switch=1 memaksa layar login ulang supaya bisa memilih akun Instagram lain.
//   ?p=instagram&fb=1          → cara lama: lewat Login Facebook + Page yang tertaut (cadangan).
//   ?p=threads                 → Threads LANGSUNG (butuh app_id & app_secret di config/platforms/threads.json).
//                                Cek URI persis yang dikirim: /api/oauth.php?p=threads&uri=1
// redirect_uri: Facebook → .../api/oauth.php?p=facebook ; Login Instagram → .../api/oauth.php (tanpa query).
// Kedua URI didaftarkan di dashboard Meta, masing-masing di produk yang berbeda. Callback dibedakan lewat sesi (social_flow).
// Cek URI persis yang dikirim: buka /api/oauth.php?p=instagram&uri=1 (setelah login sebagai Administrator Utama).
require __DIR__ . '/../../app/bootstrap.php';
require APP_DIR . '/social_lib.php';

const OAUTH_SCOPES = [
    'facebook'  => 'pages_show_list,pages_manage_posts,pages_read_engagement',
    'instagram' => 'pages_show_list,pages_read_engagement,instagram_basic,instagram_content_publish',   // jalur lama (lewat Facebook)
];
const IG_LOGIN_SCOPES = 'instagram_business_basic,instagram_business_content_publish';
const THREADS_SCOPES  = 'threads_basic,threads_content_publish';

$me = current_user();
if (!$me) { header('Location: /login.php'); exit; }
if (!can_link_social($me)) { http_response_code(403); exit('Hanya Administrator Utama dan Admin.'); }

$c   = social_cfg();
$igl = ($c['ig_app_id'] ?? '') !== '' && ($c['ig_app_secret'] ?? '') !== '';

// ───────── 1) mulai ─────────
if (!isset($_GET['code']) && !isset($_GET['error'])) {
    $p = (string)($_GET['p'] ?? '');
    if ($p === 'threads') {
        if (!threads_enabled()) { http_response_code(500); exit('app_id / app_secret belum diisi di config/platforms/threads.json (ambil dari Meta → app kamu → Use case Threads API → Settings: "Threads app ID" & "Threads app secret").'); }
        if (($_GET['uri'] ?? '') === '1') {   // bantuan: tampilkan URI persis yang dikirim ke Threads
            header('Content-Type: text/plain; charset=utf-8');
            exit("redirect_uri yang dikirim ke Threads (daftarkan PERSIS ini di Meta → Use case Threads API → Settings → Redirect callback URLs):\n\n"
               . threads_redirect_uri() . "\n\nThreads app ID yang dipakai: " . $c['threads_app_id'] . "\n(harus sama dengan 'Threads app ID' di halaman Settings use case Threads API, BUKAN App ID utama app Meta)\n");
        }
        $_SESSION['social_state']    = bin2hex(random_bytes(16));
        $_SESSION['social_platform'] = 'threads';
        $_SESSION['social_flow']     = 'thl';
        header('Location: ' . $c['threads_dialog'] . '?' . http_build_query([
            'client_id'     => $c['threads_app_id'],
            'redirect_uri'  => threads_redirect_uri(),
            'scope'         => THREADS_SCOPES,
            'response_type' => 'code',
            'state'         => $_SESSION['social_state'],
        ]));
        exit;
    }
    if (!isset(OAUTH_SCOPES[$p])) { http_response_code(400); exit('Platform belum didukung.'); }
    if ($p === 'instagram' && $igl && (($_GET['uri'] ?? '') === '1')) {   // bantuan: tampilkan URI persis yang dikirim ke Instagram
        header('Content-Type: text/plain; charset=utf-8');
        exit("redirect_uri yang dikirim ke Instagram (daftarkan PERSIS ini di Meta → Instagram → Business login settings → OAuth redirect URIs):\n\n"
           . ig_redirect_uri() . "\n\nInstagram app ID yang dipakai: " . $c['ig_app_id'] . "\n(harus sama dengan 'Instagram app ID' di halaman API setup with Instagram login, BUKAN App ID utama app Meta)\n");
    }
    $_SESSION['social_state']    = bin2hex(random_bytes(16));
    $_SESSION['social_platform'] = $p;

    if ($p === 'instagram' && $igl && ($_GET['fb'] ?? '') !== '1') {
        $_SESSION['social_flow'] = 'igl';
        $q = [
            'client_id'     => $c['ig_app_id'],
            'redirect_uri'  => ig_redirect_uri(),
            'response_type' => 'code',
            'scope'         => IG_LOGIN_SCOPES,
            'state'         => $_SESSION['social_state'],
        ];
        if (($_GET['switch'] ?? '') === '1') $q['force_reauth'] = 'true';     // tampilkan layar login lagi → bisa ganti akun
        header('Location: ' . $c['ig_dialog'] . '?' . http_build_query($q));
        exit;
    }

    $_SESSION['social_flow'] = 'fb';
    if (($c['meta_app_id'] ?? '') === '' || ($c['meta_app_secret'] ?? '') === '') { http_response_code(500); exit('app_id / app_secret belum diisi di config/platforms/facebook.json.'); }
    // Izin tambahan opsional dari config/platforms/facebook.json → "extra_scopes". Isi 'business_management' kalau sebagian
    // Page dikelola lewat Business Portfolio (halaman seperti itu tidak selalu muncul di /me/accounts).
    $extra = trim((string)($c['extra_scopes'] ?? ''));
    $scope = OAUTH_SCOPES[$p] . ($extra !== '' ? ',' . $extra : '');
    header('Location: ' . $c['fb_dialog'] . '?' . http_build_query([
        'client_id'    => $c['meta_app_id'],
        'redirect_uri' => $c['base_url'] . '/api/oauth.php?p=facebook',
        'state'        => $_SESSION['social_state'],
        'scope'        => $scope,
    ]));
    exit;
}

// ───────── 2) callback ─────────
$state = (string)($_SESSION['social_state'] ?? '');
$plat  = (string)($_SESSION['social_platform'] ?? 'facebook');
$flow  = (string)($_SESSION['social_flow'] ?? 'fb');
unset($_SESSION['social_state'], $_SESSION['social_platform'], $_SESSION['social_flow']);
if (!isset(OAUTH_SCOPES[$plat]) && $plat !== 'threads') $plat = 'facebook';
if ($state === '' || !hash_equals($state, (string)($_GET['state'] ?? ''))) { http_response_code(400); exit('State tidak valid. Ulangi dari studio.'); }
if (isset($_GET['error'])) { header('Location: /?social=ditolak'); exit; }

// 2-threads) Login Threads: satu akun per login, langsung disimpan.
if ($flow === 'thl' && $plat === 'threads') {
    try {
        $acc = threads_login_exchange((string)$_GET['code']);
        social_upsert_account('threads', $acc['id'], '@' . $acc['username'], $acc['token'], (string)$me['username'], 'thr', $acc['exp']);
        header('Location: /?social=threads&u=' . rawurlencode($acc['username']));
    } catch (Throwable $e) {
        Logger::error('oauth threads: ' . $e->getMessage());
        header('Location: /?social=th-gagal&m=' . rawurlencode(substr($e->getMessage(), 0, 1000)));
    }
    exit;
}

// 2a) Login Instagram: satu akun per login, langsung disimpan (tidak ada daftar Page yang perlu dipilih).
if ($flow === 'igl' && $plat === 'instagram') {
    try {
        $acc = ig_login_exchange((string)$_GET['code']);
        social_upsert_account('instagram', $acc['id'], '@' . $acc['username'], $acc['token'], (string)$me['username'], 'igl', $acc['exp']);
        header('Location: /?social=instagram&u=' . rawurlencode($acc['username']));
    } catch (Throwable $e) {
        Logger::error('oauth instagram-login: ' . $e->getMessage());
        if ($e->getCode() === 1001) { header('Location: /?social=ig-bukan-pro'); exit; }
        header('Location: /?social=ig-gagal&m=' . rawurlencode(substr($e->getMessage(), 0, 1000)));
    }
    exit;
}

// 2b) Jalur Facebook (Page, dan Instagram lewat Page).
try {
    // Daftar Page diambil dulu, BELUM disimpan — Administrator Utama memilih mana yang dihubungkan di studio.
    $res = fb_fetch_candidates((string)$_GET['code'], $plat);
    if (!$res['pages']) {
        header('Location: /?social=' . ($plat === 'instagram' ? 'tanpa-ig' : 'tanpa-page'));
        exit;
    }
    fb_pending(['platform' => $plat, 'by' => (string)$me['username'], 'at' => time(),
                'pages' => $res['pages'], 'user' => (string)($res['user'] ?? ''), 'src' => (array)($res['src'] ?? [])]);
    if (($res['user'] ?? '') !== '') fb_user_token((string)$res['user']);   // untuk 🔄 Muat ulang & 🔍 Diagnostik
    header('Location: /?social=pilih-' . $plat);
} catch (Throwable $e) {
    Logger::error("oauth $plat: " . $e->getMessage());
    http_response_code(502);
    exit('Gagal menghubungkan ' . ($plat === 'instagram' ? 'Instagram' : 'Facebook') . ': ' . htmlspecialchars($e->getMessage()));
}
