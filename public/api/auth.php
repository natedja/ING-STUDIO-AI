<?php
declare(strict_types=1);
// Proses autentikasi & sesi.
//   POST (form dari login.php) → validasi login, pembatasan percobaan, buat sesi, lalu redirect.
//   GET ?a=session             → info sesi aktif (JSON) atau 401.
require __DIR__ . '/../../app/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['a'] ?? '') === 'session') {
        $u = current_user();
        if (!$u) json_out(['error' => 'Sesi berakhir, silakan login ulang.'], 401);
        json_out(['user' => $u['username'], 'role' => $u['role'], 'csrf' => csrf()]);
    }
    header('Location: /login.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Metode tidak didukung'], 405);

// Gagal → kembali ke halaman login membawa pesan (sekali tampil).
$fail = function (string $msg): never {
    $_SESSION['login_err'] = $msg;
    header('Location: /login.php');
    exit;
};

$u  = strtolower(trim((string)($_POST['username'] ?? '')));
$pw = (string)($_POST['password'] ?? '');
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$pdo = db();
$pdo->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');
if (!csrf_ok()) $fail('Sesi tidak valid, muat ulang halaman.');

$q = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at > (NOW() - INTERVAL 15 MINUTE)');
$q->execute([$u]); $byUser = (int)$q->fetchColumn();
$q = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > (NOW() - INTERVAL 15 MINUTE)');
$q->execute([$ip]); $byIp = (int)$q->fetchColumn();
if ($byUser >= 5 || $byIp >= 40) {
    Logger::warning('login dibatasi (terlalu banyak percobaan)', ['username' => substr($u, 0, 32)]);
    $fail('Terlalu banyak percobaan. Coba lagi dalam beberapa menit.');
}

$st = $pdo->prepare('SELECT id, password_hash FROM users WHERE username = ? AND active = 1');
$st->execute([$u]); $row = $st->fetch();
$dummy = '$2y$10$abcdefghijklmnopqrstuuAbcdefghijklmnopqrstuvwxyz01234';
$ok = password_verify($pw, $row['password_hash'] ?? $dummy) && $row;
if ($ok) {
    $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$u]);
    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $row['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$row['id']; $_SESSION['last'] = time(); $_SESSION['uname'] = $u; unset($_SESSION['csrf']);
    $pdo->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([$row['id']]);
    Logger::audit('login.ok', [], $u);
    // Tautan kiriman dari Analisaas (index.php?inbox=...) yang tertunda karena belum login: lanjutkan ke sana.
    $next = (string)($_SESSION['after_login'] ?? ''); unset($_SESSION['after_login']);
    header('Location: ' . (preg_match('~^/index\.php\?inbox=[a-f0-9]{48}$~', $next) ? $next : '/index.php')); exit;
}
$pdo->prepare('INSERT INTO login_attempts (ip, username) VALUES (?, ?)')->execute([$ip, substr($u, 0, 32)]);
Logger::audit('login.gagal', ['username' => substr($u, 0, 32)], '-');
usleep(400000);
$fail('Username atau password salah.');
