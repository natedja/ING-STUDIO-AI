<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
// Kiriman dari Analisaas: index.php?inbox=<48 hex>. Belum login → ingat tujuan, masuk dulu (api/auth.php meneruskannya).
$inboxId = (isset($_GET['inbox']) && preg_match('/^[a-f0-9]{48}$/', (string)$_GET['inbox'])) ? (string)$_GET['inbox'] : '';
$u = current_user();
if (!$u) {
    if ($inboxId !== '') $_SESSION['after_login'] = '/index.php?inbox=' . $inboxId;
    header('Location: login.php'); exit;
}

$cfgOut = load_api_cfg();
if ($u['role'] !== 'superadmin') unset($cfgOut['a1_key_did']); // key D-ID hanya dipakai server (api/did.php)
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$boot = '<script>window.ING_USER=' . json_encode(['u' => $u['username'], 'role' => $u['role']], $flags)
      . ';window.ING_CSRF=' . json_encode(csrf(), $flags)
      . ';window.ING_STYLES=' . json_encode(styles_allowed_for($u), $flags)
      . ';window.ING_CFG=' . json_encode((object)$cfgOut, $flags);
if ($inboxId !== '') {   // isi kiriman (atau alasan gagal) untuk Langkah 1; studio.html yang mengisinya ke form
    $got = Inbox::claim($inboxId, $u['username']);
    $boot .= ';window.ING_INBOX=' . json_encode(is_array($got) ? ['ok' => true] + $got : ['ok' => false, 'msg' => $got], $flags);
}
$boot .= ';</script>';

$html = file_get_contents(APP_DIR . '/studio.html');
// Desain iotomagz satu kesatuan (frame video, frame post, bumper out): akun tanpa akses gaya itu tidak menerima asetnya sama sekali.
if (!in_array('frame', styles_allowed_for($u), true)) $html = styles_strip_ioto_assets($html);
$html = str_contains($html, '<!--ING_BOOT-->') ? str_replace('<!--ING_BOOT-->', $boot, $html) : preg_replace('/<body[^>]*>/', '$0' . $boot, $html, 1);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo $html;
