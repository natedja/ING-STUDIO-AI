<?php
// Pemakaian (SSH): php tools/hash.php 'PasswordKuat123' [username]
if (PHP_SAPI !== 'cli') { exit("Jalankan lewat CLI.\n"); }
$pw = $argv[1] ?? '';
$user = strtolower($argv[2] ?? 'admin');
if (strlen($pw) < 8) { exit("Password minimal 8 karakter.\nPemakaian: php tools/hash.php 'PasswordKuat123' [username]\n"); }
$hash = password_hash($pw, PASSWORD_DEFAULT);
echo "Hash:\n$hash\n\n";
echo "Buat administrator baru:\n";
echo "INSERT INTO users (username, password_hash, role) VALUES ('$user', '$hash', 'superadmin');\n\n";
echo "Atau reset password akun yang sudah ada:\n";
echo "UPDATE users SET password_hash = '$hash' WHERE username = '$user';\n";
