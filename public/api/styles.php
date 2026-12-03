<?php
declare(strict_types=1);
// Izin Gaya Desain per akun.
//   GET            → {catalog, allowed (milik yang login), custom, default_user, manage, can_default,
//                     users:[{id,username,role,allowed,custom}] + grantable (kalau boleh mengatur)}
//   POST (JSON)    → {username, styles:[kunci,...]}  atur gaya yang boleh dipakai satu akun
//                    {username, reset:true}          kembalikan akun itu ke bawaan levelnya
//                    {default_user:[kunci,...]}      gaya bawaan User yang belum diatur (hanya Administrator Utama)
//                    {username, feature, on:bool}    izin fitur per akun (mis. img_enhance = Percantik gambar AI)
//   GET juga memuat: features (milik yang login), feature_catalog, dan users[].features
require __DIR__ . '/../../app/bootstrap.php';
$me = require_login(true);
$mg = in_array($me['role'], ['superadmin', 'admin'], true);
$mine = styles_allowed_for($me);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $out = ['catalog' => STYLE_CATALOG, 'allowed' => $mine, 'custom' => styles_is_custom($me['username']), 'default_user' => styles_default_user(),
            'manage' => $mg, 'can_default' => $me['role'] === 'superadmin', 'users' => [],
            'features' => features_for($me), 'feature_catalog' => FEATURE_CATALOG];
    if ($mg) {
        foreach (db()->query("SELECT id, username, role FROM users WHERE active = 1 AND role <> 'superadmin' ORDER BY FIELD(role,'admin','user'), username")->fetchAll(PDO::FETCH_ASSOC) as $u) {
            if (!can_manage($me['role'], $u['role'])) continue;
            $out['users'][] = ['id' => (int)$u['id'], 'username' => $u['username'], 'role' => $u['role'], 'allowed' => styles_allowed_for($u), 'custom' => styles_is_custom($u['username']), 'features' => features_for($u)];
        }
        $out['grantable'] = $mine;                       // admin hanya boleh memberi gaya yang ia punya
    }
    json_out($out);
}
if (!csrf_ok()) json_out(['error' => 'Token tidak valid, muat ulang halaman.'], 419);
if (!$mg) json_out(['error' => 'Tidak diizinkan'], 403);
$in = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($in)) $in = [];
$clean = function ($v): array {
    $want = array_values(array_unique(array_map('strval', (array)$v)));
    $bad = array_diff($want, styles_all());
    if ($bad) json_out(['error' => 'Gaya tidak dikenal: ' . implode(', ', $bad)], 400);
    if (!$want) json_out(['error' => 'Pilih minimal satu gaya.'], 400);
    return $want;
};
if (array_key_exists('default_user', $in)) {             // gaya bawaan User: batas dasar, hanya Administrator Utama
    if ($me['role'] !== 'superadmin') json_out(['error' => 'Hanya Administrator Utama.'], 403);
    $want = $clean($in['default_user']);
    styles_default_set($want);
    Logger::audit('styles.default_user', ['styles' => $want], $me['username']);
    json_out(['ok' => true, 'default_user' => styles_default_user()]);
}
$st = db()->prepare('SELECT username, role FROM users WHERE username = ? AND active = 1');
$st->execute([strtolower(trim((string)($in['username'] ?? '')))]);
$t = $st->fetch(PDO::FETCH_ASSOC);
if (!$t || !can_manage($me['role'], $t['role'])) json_out(['error' => 'Tidak diizinkan'], 403);
if (array_key_exists('feature', $in)) {                  // izin fitur per akun; pemberi harus punya fitur itu sendiri
    $k = (string)$in['feature'];
    if (!isset(FEATURE_CATALOG[$k])) json_out(['error' => 'Fitur tidak dikenal.'], 400);
    if (!feature_allowed($me, $k)) json_out(['error' => 'Kamu tidak bisa mengatur fitur yang tidak kamu miliki.'], 403);
    feature_set($t['username'], $k, !empty($in['on']));
    Logger::audit('feature.set', ['target' => $t['username'], 'feature' => $k, 'on' => !empty($in['on'])], $me['username']);
    json_out(['ok' => true, 'features' => features_for($t)]);
}
$cur = styles_allowed_for($t);
if (!empty($in['reset'])) {
    // Admin tidak boleh membuat akun mendapat gaya yang tidak ia miliki lewat jalur "kembali ke bawaan".
    if (array_diff(styles_allowed_for(['username' => '', 'role' => $t['role']]), $mine, $cur)) json_out(['error' => 'Gaya bawaan memuat gaya yang tidak kamu miliki. Minta Administrator Utama.'], 403);
    styles_forget($t['username']);
    Logger::audit('styles.reset', ['target' => $t['username']], $me['username']);
    json_out(['ok' => true, 'allowed' => styles_allowed_for($t), 'custom' => false]);
}
$want = $clean($in['styles'] ?? []);
// Batas pemberi: gaya di luar hak pemberi tidak bisa ia tambah MAUPUN cabut; yang sudah dimiliki target tetap apa adanya.
$keep = array_diff($cur, $mine);
$over = array_diff($want, $mine, $keep);
if ($over) json_out(['error' => 'Kamu tidak bisa memberi gaya yang tidak kamu miliki: ' . implode(', ', $over)], 403);
$want = array_values(array_unique(array_merge(array_intersect($want, $mine), $keep)));
styles_set($t['username'], $want);
Logger::audit('styles.set', ['target' => $t['username'], 'styles' => $want], $me['username']);
json_out(['ok' => true, 'allowed' => styles_allowed_for($t), 'custom' => true]);
