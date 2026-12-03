<?php
declare(strict_types=1);
// Satu-satunya halaman publik untuk autentikasi: hanya menampilkan form. Validasi login ada di api/auth.php.
require __DIR__ . '/../app/bootstrap.php';
if (current_user()) { header('Location: index.php'); exit; }

$err = (string)($_SESSION['login_err'] ?? '');   // pesan dari api/auth.php, tampil sekali
unset($_SESSION['login_err']);
header('Cache-Control: no-store');
$tok = csrf();
?><!DOCTYPE html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#0b0d12">
<title>Masuk — ING Studio Ai</title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;background:#0b0d12;color:#e8eaf0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
.card{width:100%;max-width:380px;background:#12151c;border:1px solid #232834;border-radius:16px;padding:28px 24px;display:flex;flex-direction:column;gap:14px;box-shadow:0 20px 60px rgba(0,0,0,.45)}
h1{margin:0;font-size:20px;text-align:center}.sub{text-align:center;font-size:12px;color:#8a92a6;margin-top:-8px}
label{font-size:11px;font-weight:600;color:#8a92a6;text-transform:uppercase;letter-spacing:.4px;display:block;margin-bottom:6px}
input{width:100%;padding:11px 12px;border-radius:10px;border:1px solid #2a3040;background:#0e1118;color:#e8eaf0;font-size:16px;outline:none}
input:focus{border-color:#00c2ff;box-shadow:0 0 0 3px rgba(0,194,255,.18)}
button{padding:12px;border:none;border-radius:10px;background:#00c2ff;color:#04202b;font-weight:700;font-size:14px;cursor:pointer}
button:hover{background:#5eeaff}.err{background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.4);color:#fca5a5;font-size:12px;padding:9px 11px;border-radius:10px}
</style></head><body>
<form class="card" method="post" action="api/auth.php" autocomplete="on">
  <h1>ING Studio Ai</h1><div class="sub">Masuk untuk melanjutkan</div>
  <?php if ($err): ?><div class="err"><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= htmlspecialchars($tok, ENT_QUOTES, 'UTF-8') ?>">
  <div><label for="u">Username</label><input id="u" name="username" type="text" autocomplete="username" autocapitalize="off" spellcheck="false" required autofocus></div>
  <div><label for="p">Password</label><input id="p" name="password" type="password" autocomplete="current-password" required></div>
  <button type="submit">Masuk</button>
</form></body></html>
