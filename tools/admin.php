<?php
// Alat admin lewat SSH (CLI). Jalankan dari folder situs, contoh:
//   php tools/admin.php check admin 'PasswordAnda'     -> diagnosa kenapa login gagal
//   php tools/admin.php set   admin 'PasswordBaru123'  -> buat / reset administrator (tanpa menulis SQL manual)
//   php tools/admin.php set   budi  'PasswordBaru123' user   (level opsional: superadmin | admin | user)
if (PHP_SAPI !== 'cli') { exit("Hanya untuk CLI.\n"); }
[$self, $cmd, $user, $pw] = array_pad($argv, 4, null);
$role = $argv[4] ?? 'superadmin';
if (!in_array($cmd, ['check', 'set'], true) || !$user || $pw === null) {
    exit("Pemakaian:\n  php tools/admin.php check USERNAME 'PASSWORD'\n  php tools/admin.php set USERNAME 'PASSWORD' [superadmin|admin|user]\n");
}
$user = strtolower(trim($user));
// Kredensial database ada di config/database.php (model lama: app/config.php juga dibaca sebagai cadangan).
$c = [];
foreach ([__DIR__ . '/../app/config.php', __DIR__ . '/../config/database.php'] as $f) { if (is_file($f)) $c = array_merge($c, (array)require $f); }
if (!isset($c['db_host'], $c['db_name'], $c['db_user'], $c['db_pass'])) { exit("config/database.php tidak ditemukan / belum lengkap.\n"); }
try {
    $pdo = new PDO("mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4", $c['db_user'], $c['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) { exit("Gagal konek database: " . $e->getMessage() . "\nPeriksa db_host/db_name/db_user/db_pass di config/database.php.\n"); }

if ($cmd === 'set') {
    if (!preg_match('/^[a-z0-9_.-]{3,32}$/', $user)) { exit("Username 3-32 karakter: huruf kecil, angka, titik, strip, garis bawah.\n"); }
    if (strlen($pw) < 8) { exit("Password minimal 8 karakter.\n"); }
    if (!in_array($role, ['superadmin', 'admin', 'user'], true)) { exit("Level tidak valid.\n"); }
    $pdo->prepare('INSERT INTO users (username, password_hash, role, active) VALUES (?, ?, ?, 1)
                   ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = VALUES(role), active = 1')
        ->execute([$user, password_hash($pw, PASSWORD_DEFAULT), $role]);
    $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$user]);
    exit("OK. Akun '$user' ($role) siap dipakai. Coba login sekarang.\n");
}

$st = $pdo->prepare('SELECT username, role, active, password_hash FROM users WHERE username = ?');
$st->execute([$user]); $r = $st->fetch();
if (!$r) {
    $all = $pdo->query('SELECT username FROM users')->fetchAll(PDO::FETCH_COLUMN);
    exit("Username '$user' TIDAK ADA di tabel users. Yang ada: " . ($all ? implode(', ', $all) : '(kosong)') . "\n");
}
$h = (string)$r['password_hash'];
$info = password_get_info($h);
echo "Username     : {$r['username']}\n";
echo "Level        : {$r['role']}\n";
echo "Aktif        : " . ($r['active'] ? 'ya' : 'TIDAK (active=0, akun diblokir)') . "\n";
echo "Panjang hash : " . strlen($h) . " (normal bcrypt = 60)\n";
echo "Awal hash    : " . substr($h, 0, 7) . " (normal = \$2y\$10\$)\n";
echo "Algoritma    : " . ($info['algo'] ? $info['algoName'] : 'TIDAK DIKENALI (hash rusak)') . "\n";
echo "Cocok dgn password yang diketik: " . (password_verify($pw, $h) ? "YA" : "TIDAK") . "\n";
$q = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at > (NOW() - INTERVAL 15 MINUTE)');
$q->execute([$user]);
echo "Gagal login 15 menit terakhir: " . (int)$q->fetchColumn() . " (>= 5 = terkunci sementara)\n";
