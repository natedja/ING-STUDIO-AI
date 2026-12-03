<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
$me = require_login(true);
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!in_array($me['role'], ['superadmin', 'admin'], true)) json_out(['error' => 'Tidak diizinkan'], 403);
    $rows = $pdo->query("SELECT id, username, role, created_at, last_login FROM users WHERE active = 1 ORDER BY FIELD(role,'superadmin','admin','user'), username")->fetchAll();
    json_out(['users' => $rows]);
}
if (!csrf_ok()) json_out(['error' => 'Token tidak valid, muat ulang halaman.'], 419);
$in = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($in)) $in = [];
$act = (string)($in['action'] ?? '');
$validUser = fn(string $u) => (bool)preg_match('/^[a-z0-9_.-]{3,32}$/', $u);
$target = function (int $id) use ($pdo, $me): array {
    $st = $pdo->prepare('SELECT id, username, role FROM users WHERE id = ?'); $st->execute([$id]);
    $t = $st->fetch();
    if (!$t || !can_manage($me['role'], $t['role'])) json_out(['error' => 'Tidak diizinkan'], 403);
    return $t;
};

switch ($act) {
    case 'changepw':
        $cur = (string)($in['current'] ?? ''); $new = (string)($in['new'] ?? '');
        $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?'); $st->execute([$me['id']]);
        if (!password_verify($cur, (string)$st->fetchColumn())) json_out(['error' => 'Password sekarang salah.'], 400);
        if (strlen($new) < 8) json_out(['error' => 'Password baru minimal 8 karakter.'], 400);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
        Logger::audit('user.ganti_password', [], $me['username']);
        json_out(['ok' => true]);

    case 'add':
        $u = strtolower(trim((string)($in['username'] ?? ''))); $pw = (string)($in['password'] ?? ''); $role = (string)($in['role'] ?? 'user');
        if (!in_array($role, ROLES, true) || !can_manage($me['role'], $role)) json_out(['error' => 'Level akun ini tidak boleh Anda buat.'], 403);
        if (!$validUser($u)) json_out(['error' => 'Username 3–32 karakter: huruf kecil, angka, titik, strip, garis bawah.'], 400);
        if (strlen($pw) < 8) json_out(['error' => 'Password minimal 8 karakter.'], 400);
        try {
            $pdo->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)')->execute([$u, password_hash($pw, PASSWORD_DEFAULT), $role]);
        } catch (PDOException $e) {
            json_out(['error' => $e->getCode() === '23000' ? 'Username sudah dipakai.' : 'Gagal menyimpan akun.'], 400);
        }
        Logger::audit('user.tambah', ['username' => $u, 'role' => $role], $me['username']);
        json_out(['ok' => true]);

    case 'reset':
        $t = $target((int)($in['id'] ?? 0)); $pw = (string)($in['password'] ?? '');
        if (strlen($pw) < 8) json_out(['error' => 'Password minimal 8 karakter.'], 400);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $t['id']]);
        Logger::audit('user.reset_password', ['target' => $t['username']], $me['username']);
        json_out(['ok' => true]);

    case 'delete':
        $t = $target((int)($in['id'] ?? 0));
        if ((int)$t['id'] === (int)$me['id']) json_out(['error' => 'Tidak bisa menghapus akun sendiri.'], 400);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$t['id']]);
        styles_forget($t['username']); features_forget($t['username']);
        try { require_once APP_DIR . '/library_lib.php'; lib_purge_user((string)$t['username']); } catch (Throwable $e) { Logger::error('lib_purge_user: ' . $e->getMessage()); }   // hapus gambar Pustaka milik akun itu
        try { $pdo->prepare('DELETE FROM social_account_access WHERE username = ?')->execute([$t['username']]); } catch (Throwable $e) { /* tabel belum ada: tidak ada yang dibersihkan */ }
        Logger::audit('user.hapus', ['target' => $t['username']], $me['username']);
        json_out(['ok' => true]);
}
json_out(['error' => 'Aksi tidak dikenal'], 400);
