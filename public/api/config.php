<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
$me = require_login(true);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $c = load_api_cfg();
    if ($me['role'] !== 'superadmin') unset($c['a1_key_did']);
    json_out(['entries' => (object)$c]);
}

if (!csrf_ok()) json_out(['error' => 'Token tidak valid, muat ulang halaman.'], 419);
if ($me['role'] !== 'superadmin') json_out(['error' => 'API Config hanya untuk Administrator Utama.'], 403);
$in = json_decode(file_get_contents('php://input') ?: '', true);
$clean = [];
foreach ((array)($in['entries'] ?? []) as $k => $v) {
    if (is_string($k) && is_string($v) && strlen($v) <= 2000 && preg_match('/^a1_(key|prov)_[A-Za-z0-9_.-]{1,60}$/', $k)) $clean[$k] = $v;
}
setting_set('api_config', enc(json_encode($clean)));
json_out(['ok' => true]);