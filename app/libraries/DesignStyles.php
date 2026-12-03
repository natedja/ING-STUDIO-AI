<?php
declare(strict_types=1);
/**
 * Izin Gaya Desain (judul slide & thumbnail) per akun, dengan batas antar level seperti pada Akun Sosial.
 *
 * Katalog gaya ada di STYLE_CATALOG (kunci → label). Daftar gaya yang BOLEH dipakai tiap akun disimpan di tabel settings
 * (nama 'style_perms', JSON {username: [kunci,...]}).
 *   - Administrator Utama: selalu semua gaya.
 *   - Admin yang belum diatur: semua gaya (Administrator Utama bisa membatasinya).
 *   - User yang belum diatur: HANYA "gaya bawaan User" (settings 'style_default_user', diatur Administrator Utama).
 *     Gaya lain baru muncul di studionya setelah diberi oleh Admin / Administrator Utama.
 *   - Admin hanya bisa mengatur User, dan hanya bisa memberi/mencabut gaya yang ia punya sendiri.
 * Menambah gaya baru: tambah satu baris di katalog ini + tombolnya di studio.html (data-s / setThumbStyle) + gambarnya di drawThumbCore.
 * Gaya baru otomatis TIDAK ikut ke User sampai dicentang (di gaya bawaan atau di akunnya).
 * Catatan: gambar slide dirender di browser, jadi pembatasan ini menyembunyikan & menolak gaya di studio; server menjaga
 * daftarnya (siapa yang boleh mengubah, minimal satu gaya, tidak melebihi hak pemberi).
 */
const STYLE_CATALOG = [
    'frame'   => 'iotomagz',
    'card'    => 'Kartu Putih',
    'neon'    => 'Neon',
    'news'    => 'Breaking',
    'outline' => 'Outline',
    'sticker' => 'Stiker',
    'glass'   => 'Kaca Blur',
    'hm'      => 'Humas Media',
    'kota'    => 'Frame Kota WOW',
    'inversi' => 'Inversi',
];

function styles_all(): array { return array_keys(STYLE_CATALOG); }

function styles_perms_load(): array {
    $j = json_decode((string)(setting_get('style_perms') ?? ''), true);
    return is_array($j) ? $j : [];
}

/** Gaya bawaan untuk User yang belum diatur, sebelum Administrator Utama mengubahnya. */
const STYLE_DEFAULT_USER = ['card', 'neon', 'news', 'outline', 'sticker', 'glass'];

/** Gaya bawaan User (urutan katalog, tidak pernah kosong). */
function styles_default_user(): array {
    $all = styles_all();
    $j = json_decode((string)(setting_get('style_default_user') ?? ''), true);
    $ok = is_array($j) ? array_values(array_intersect($all, array_map('strval', $j))) : [];
    if (!$ok) $ok = array_values(array_intersect($all, STYLE_DEFAULT_USER));
    return $ok ?: [$all[0]];
}
function styles_default_set(array $keys): void {
    setting_set('style_default_user', json_encode(array_values(array_intersect(styles_all(), array_map('strval', $keys)))));
}

/** true = akun ini punya daftar gaya sendiri (bukan bawaan levelnya). */
function styles_is_custom(string $username): bool {
    $p = styles_perms_load();
    return isset($p[$username]) && is_array($p[$username]) && array_intersect(styles_all(), array_map('strval', $p[$username]));
}

/** Gaya yang boleh dipakai $user ('username','role'). Urutan mengikuti katalog. */
function styles_allowed_for(array $user): array {
    $all = styles_all();
    $role = (string)($user['role'] ?? '');
    if ($role === 'superadmin') return $all;
    $p = styles_perms_load();
    $u = (string)($user['username'] ?? '');
    if (isset($p[$u]) && is_array($p[$u])) {
        $ok = array_values(array_intersect($all, array_map('strval', $p[$u])));
        if ($ok) return $ok;                             // daftar rusak/kosong → jatuh ke bawaan levelnya
    }
    return $role === 'admin' ? $all : styles_default_user();
}

function styles_set(string $username, array $keys): void {
    $p = styles_perms_load();
    $p[$username] = array_values(array_intersect(styles_all(), array_map('strval', $keys)));
    setting_set('style_perms', json_encode($p, JSON_UNESCAPED_UNICODE));
}
function styles_forget(string $username): void {
    $p = styles_perms_load();
    if (isset($p[$username])) { unset($p[$username]); setting_set('style_perms', json_encode($p, JSON_UNESCAPED_UNICODE)); }
}

/**
 * Kosongkan aset tertanam desain iotomagz di studio.html (frame video, frame post, bumper out) untuk akun tanpa akses gaya 'frame'.
 * Memakai pencarian teks biasa (bukan regex) karena tiap aset berukuran ratusan KB.
 */
const STYLE_BLANK_PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
function styles_strip_ioto_assets(string $html): string {
    $cut = function (string $h, int $from, int $until): string {   // kosongkan semua '…data:…' di antara $from dan $until
        $out = substr($h, 0, $from); $p = $from;
        while (($a = strpos($h, "'data:", $p)) !== false && $a < $until) {
            $b = strpos($h, "'", $a + 1); if ($b === false) break;
            // gambar diganti PNG 1×1 transparan (bukan string kosong) supaya pemuat gambar gaya lain tidak gagal; video dikosongkan
            $out .= substr($h, $p, $a - $p) . (strncmp(substr($h, $a + 1, 11), 'data:image/', 11) === 0 ? "'" . STYLE_BLANK_PNG . "'" : "''"); $p = $b + 1;
        }
        return $out . substr($h, $p);
    };
    foreach (["const IOTO_FRAME_SRC = ", "const IOTO_BUMPER_SRC = ", "const CF = {"] as $mark) {
        $i = strpos($html, $mark); if ($i === false) continue;
        $end = strpos($html, "\n", $i); if ($end === false) $end = strlen($html);
        $html = $cut($html, $i, $end);
    }
    return $html;
}

// ── Izin fitur per akun (di luar gaya desain). Tersimpan di settings 'feature_perms' sebagai {username: {kunci: bool}}. ──
// Administrator Utama: selalu boleh. Admin yang belum diatur: boleh. User yang belum diatur: TIDAK boleh sampai diberi.
const FEATURE_CATALOG = ['img_enhance' => 'Percantik gambar AI'];

function features_load(): array {
    $j = json_decode((string)(setting_get('feature_perms') ?? ''), true);
    return is_array($j) ? $j : [];
}
function feature_allowed(array $user, string $key): bool {
    if (!isset(FEATURE_CATALOG[$key])) return false;
    $role = (string)($user['role'] ?? '');
    if ($role === 'superadmin') return true;
    $p = features_load(); $u = (string)($user['username'] ?? '');
    if (isset($p[$u]) && is_array($p[$u]) && array_key_exists($key, $p[$u])) return (bool)$p[$u][$key];
    return $role === 'admin';
}
/** Semua fitur untuk satu akun: {kunci: bool}. */
function features_for(array $user): array {
    $o = [];
    foreach (FEATURE_CATALOG as $k => $_) $o[$k] = feature_allowed($user, $k);
    return $o;
}
function feature_set(string $username, string $key, bool $on): void {
    $p = features_load();
    if (!isset($p[$username]) || !is_array($p[$username])) $p[$username] = [];
    $p[$username][$key] = $on;
    setting_set('feature_perms', json_encode($p, JSON_UNESCAPED_UNICODE));
}
function features_forget(string $username): void {
    $p = features_load();
    if (isset($p[$username])) { unset($p[$username]); setting_set('feature_perms', json_encode($p, JSON_UNESCAPED_UNICODE)); }
}
