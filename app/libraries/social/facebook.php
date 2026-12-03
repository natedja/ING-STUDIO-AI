<?php
declare(strict_types=1);
// ING Studio — Facebook / Meta: OAuth Page, daftar & pemilihan halaman, diagnostik Meta, publish ke Page.
// Dimuat oleh app/social_lib.php. Fungsi bersifat global (tanpa namespace) agar kompatibel dengan endpoint lama.

// Dua langkah supaya Administrator Utama bisa MEMILIH halaman mana yang dihubungkan:
//   fb_fetch_candidates() tukar code → token panjang, ambil daftar Page, TIDAK menyimpan apa pun;
//   fb_save_pages()       simpan hanya Page yang dipilih, token terenkripsi (enc() dari bootstrap).
// $platform 'facebook': simpan tiap Page. 'instagram': simpan akun Instagram Business/Creator yang tertaut
// ke tiap Page (publish Instagram memakai token Page itu).
function fb_fetch_candidates(string $code, string $platform = 'facebook'): array {
    $c = social_cfg(); $g = $c['graph_base'];
    if (($c['meta_app_id'] ?? '') === '' || ($c['meta_app_secret'] ?? '') === '') throw new RuntimeException('app_id / app_secret belum diisi di config/platforms/facebook.json');
    $app = ['client_id' => $c['meta_app_id'], 'client_secret' => $c['meta_app_secret']];
    $short = social_http('GET', "$g/oauth/access_token", $app + [
        'redirect_uri' => $c['base_url'] . '/api/oauth.php?p=facebook', 'code' => $code]);   // redirect_uri selalu sama: cukup satu URI di Meta
    $long = social_http('GET', "$g/oauth/access_token", $app + [
        'grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $short['access_token']]);
    $r = fb_fetch_pages((string)$long['access_token'], $platform);
    $r['user'] = (string)$long['access_token'];     // token user disimpan di sesi supaya daftar bisa dimuat ulang tanpa login lagi
    return $r;
}

// Ikuti paging.next sampai habis (Meta membatasi jumlah baris per respons).
function fb_graph_paged(string $url, array $params): array {
    $out = [];
    for ($i = 0; $i < 30; $i++) {
        $r = social_http('GET', $url, $params);
        foreach (($r['data'] ?? []) as $row) $out[] = $row;
        $next = $r['paging']['next'] ?? null;
        if (!$next) break;
        $url = $next; $params = [];
    }
    return $out;
}

// Semua Page yang bisa diakses satu token user:
//   1) /me/accounts           → Page tempat pengguna punya peran langsung (cara paling umum)
//   2) Business Portfolio     → /me/businesses → owned_pages & client_pages. Halaman yang dikelola lewat
//      Business Manager TIDAK selalu muncul di /me/accounts; ini sebab paling umum "page saya hilang".
//      Butuh izin business_management (lihat "extra_scopes" di config/platforms/facebook.json); kalau tidak ada, langkah ini dilewati.
// Kembalian: ['pages' => [kandidat...], 'src' => ['personal'=>n, 'business'=>n, 'skipped'=>n]]
function fb_fetch_pages(string $userToken, string $platform = 'facebook'): array {
    $g = social_cfg()['graph_base'];
    $fields = $platform === 'instagram'
        ? 'id,name,access_token,instagram_business_account{id,username,name}'
        : 'id,name,access_token';
    $raw = [];
    $src = ['personal' => 0, 'business' => 0, 'skipped' => 0, 'businesses' => 0, 'errors' => []];

    // 1) Page dengan peran langsung
    foreach (fb_graph_paged("$g/me/accounts", ['fields' => $fields, 'limit' => 100, 'access_token' => $userToken]) as $p) {
        if (!empty($p['id'])) $raw[(string)$p['id']] = $p;
    }
    $src['personal'] = count($raw);

    // 2) Page dari Business Portfolio (opsional; dilewati kalau izinnya tidak ada)
    try {
        $biz = fb_graph_paged("$g/me/businesses", ['fields' => 'id,name', 'limit' => 100, 'access_token' => $userToken]);
        $src['businesses'] = count($biz);
        foreach ($biz as $b) {
            foreach (['owned_pages', 'client_pages'] as $edge) {
                try {
                    foreach (fb_graph_paged("$g/{$b['id']}/$edge", ['fields' => $fields, 'limit' => 100, 'access_token' => $userToken]) as $p) {
                        if (empty($p['id']) || isset($raw[(string)$p['id']])) continue;
                        $raw[(string)$p['id']] = $p;
                        $src['business']++;
                    }
                } catch (Throwable $e) {
                    $src['errors'][] = "Business {$b['name']} / $edge: " . $e->getMessage();   // edge tidak tersedia untuk business ini
                    if (preg_match('/#100|Missing Permission|business_management/i', $e->getMessage())) $src['need_business_scope'] = true;
                }
            }
        }
    } catch (Throwable $e) {
        $src['errors'][] = 'business: ' . $e->getMessage();       // biasanya: izin business_management belum diberikan
        // #100 Missing Permission di sini = izin business_management belum ada di token → Page milik Business
        // Portfolio tidak akan pernah muncul sampai izin itu ditambahkan di config/platforms/facebook.json ("extra_scopes").
        if (preg_match('/#100|Missing Permission|business_management/i', $e->getMessage())) $src['need_business_scope'] = true;
    }

    // 3) Bentuk kandidat
    $out = [];
    foreach ($raw as $p) {
        $tok = (string)($p['access_token'] ?? '');
        if ($platform === 'instagram') {
            $ig = $p['instagram_business_account'] ?? null;
            if (!is_array($ig) || empty($ig['id'])) { $src['skipped']++; continue; }   // Page tanpa akun IG Professional
            $out[] = [
                'external_id' => (string)$ig['id'],
                'name'        => !empty($ig['username']) ? '@' . $ig['username'] : (string)($ig['name'] ?? $ig['id']),
                'extra'       => (string)($p['name'] ?? ''),        // nama Page induk
                'token'       => $tok,
                'has_token'   => $tok !== '',
            ];
        } else {
            $out[] = [
                'external_id' => (string)$p['id'],
                'name'        => (string)($p['name'] ?? $p['id']),
                'extra'       => '',
                'token'       => $tok,
                'has_token'   => $tok !== '',
            ];
        }
    }
    $src['total_raw'] = count($raw);
    $src['without_token'] = count(array_filter($out, fn($c) => empty($c['has_token'])));
    return ['pages' => $out, 'src' => $src];
}

// Simpan HANYA kandidat pilihan yang benar-benar punya access_token (tanpa token tidak bisa dipakai posting).
// Mengembalikan ['saved' => n, 'skipped_no_token' => n].
function fb_save_pages(array $candidates, array $ids, string $by, string $platform): array {
    $want = [];
    foreach ($ids as $i) $want[(string)$i] = true;
    $saved = 0; $noTok = 0; $taken = 0;
    $db = db();
    $me = $db->prepare('SELECT role FROM users WHERE username=?'); $me->execute([$by]);
    $isSuper = $me->fetchColumn() === 'superadmin';
    $own = $db->prepare('SELECT connected_by FROM social_accounts WHERE platform=? AND external_id=?');
    foreach ($candidates as $c) {
        if (!isset($want[(string)$c['external_id']])) continue;
        if (array_key_exists('has_token', $c) && empty($c['has_token'])) { $noTok++; continue; }
        // Akun yang sudah dihubungkan pengguna lain tidak boleh diambil alih (kecuali Administrator Utama, pemilik tetap).
        $own->execute([$platform, (string)$c['external_id']]);
        $owner = $own->fetchColumn();
        if ($owner !== false && (string)$owner !== $by && !$isSuper) { $taken++; continue; }
        social_upsert_account($platform, (string)$c['external_id'], (string)$c['name'], (string)$c['token'], $by);
        $saved++;
    }
    return ['saved' => $saved, 'skipped_no_token' => $noTok, 'skipped_owned' => $taken];
}

// Seleksi Page yang menunggu dipilih. Disimpan di sesi server (bukan browser); token Page ada di dalamnya.
function fb_pending(?array $set = null): array {
    if ($set !== null) { $_SESSION['social_pending'] = $set; return $set; }
    $p = $_SESSION['social_pending'] ?? null;
    return is_array($p) && isset($p['pages'])
        ? $p + ['user' => '', 'src' => []]
        : ['platform' => '', 'by' => '', 'at' => 0, 'pages' => [], 'user' => '', 'src' => []];
}

// Ringkasan asal-usul daftar halaman, untuk ditampilkan di studio (bantu telusuri halaman yang tidak muncul).
function fb_src_note(array $src): string {
    $parts = [];
    $parts[] = (int)($src['personal'] ?? 0) . ' dari daftar Page akunmu';
    if (!empty($src['business'])) $parts[] = (int)$src['business'] . ' dari Business Portfolio';
    if (!empty($src['skipped']))  $parts[] = (int)$src['skipped'] . ' dilewati (tanpa akun Instagram Professional)';
    return implode(', ', $parts);
}

// Versi aman untuk dikirim ke browser: tanpa token.
function fb_candidates_public(array $pages): array {
    return array_map(fn($c) => [
        'id'        => (string)$c['external_id'],
        'name'      => (string)$c['name'],
        'extra'     => (string)($c['extra'] ?? ''),
        'has_token' => !array_key_exists('has_token', $c) || !empty($c['has_token']),
    ], $pages);
}

// Bentuk data untuk studio: kandidat + penanda "sudah terhubung" + ringkasan asal-usul daftar + info izin token.
function social_pages_payload(PDO $db, array $pending, array $tokenInfo = []): array {
    $plat = (string)($pending['platform'] ?? '');
    $have = [];
    foreach ($db->query('SELECT platform, external_id FROM social_accounts')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $have[$r['platform'] . ':' . $r['external_id']] = true;
    }
    $pages = array_map(fn($c) => $c + ['connected' => isset($have[$plat . ':' . $c['id']])],
        fb_candidates_public((array)($pending['pages'] ?? [])));
    $src = (array)($pending['src'] ?? []);
    return [
        'platform'   => $plat,
        'by'         => (string)($pending['by'] ?? ''),
        'pages'      => $pages,
        'count'      => count($pages),
        'src'        => $src,
        'src_note'   => fb_src_note($src),
        'token_info' => $tokenInfo,
    ];
}

// Info izin token untuk panel pilih: dipakai menjelaskan kenapa jumlah halaman kurang dari yang dimiliki.
function fb_pages_token_info(array $pending): array {
    $tok = (string)($pending['user'] ?? '') !== '' ? (string)$pending['user'] : fb_user_token();
    if ($tok === '') return ['ok' => false, 'error' => 'token tidak ada di sesi', 'count' => 0, 'scopes' => [], 'allowed_ids' => []];
    return meta_token_scopes($tok);
}

// Disimpan terenkripsi di sesi server, tidak pernah dikirim ke browser. Terpisah dari fb_pending()
// supaya tidak hilang setelah halaman dipilih.
function fb_user_token(?string $set = null): string {
    if ($set !== null) { $_SESSION['social_usertoken'] = ['v' => enc($set), 'at' => time()]; return $set; }
    $s = $_SESSION['social_usertoken'] ?? null;
    if (!is_array($s) || empty($s['v'])) return '';
    if (time() - (int)($s['at'] ?? 0) > 24 * 3600) { unset($_SESSION['social_usertoken']); return ''; }   // kedaluwarsa sendiri
    return (string)(dec((string)$s['v']) ?? '');
}

function fb_user_token_age(): int {
    $s = $_SESSION['social_usertoken'] ?? null;
    return is_array($s) ? max(0, time() - (int)($s['at'] ?? 0)) : -1;
}

function meta_try(callable $fn): array {
    try { return ['ok' => true, 'data' => $fn(), 'error' => '']; }
    catch (Throwable $e) { return ['ok' => false, 'data' => null, 'error' => $e->getMessage()]; }
}

// Izin yang BENAR-BENAR diberikan token + daftar id Page yang diizinkan pengguna saat login (granular_scopes).
// Ini pembeda penting: kalau jumlah di sini lebih banyak dari /me/accounts, halaman sisanya ada di Business
// Portfolio (atau perlu izin business_management). Kalau jumlahnya sama, berarti halaman itu tidak dicentang
// pengguna di layar "pilih halaman" saat login Facebook.
// Kembalian: ['ok','scopes'=>[],'allowed_ids'=>[],'count','valid','error']
function meta_token_scopes(string $userToken): array {
    $c = social_cfg();
    $appToken = (string)($c['meta_app_id'] ?? '') . '|' . (string)($c['meta_app_secret'] ?? '');
    $r = meta_try(fn() => social_http('GET', $c['graph_base'] . '/debug_token', ['input_token' => $userToken, 'access_token' => $appToken]));
    if (!$r['ok']) return ['ok' => false, 'scopes' => [], 'allowed_ids' => [], 'count' => 0, 'valid' => null, 'error' => $r['error']];
    // /debug_token membungkus hasilnya: { "data": { "scopes": [...], "granular_scopes": [...] } }
    $t = $r['data'];
    if (isset($t['data']) && is_array($t['data'])) $t = $t['data'];
    $allowed = [];
    foreach ((array)($t['granular_scopes'] ?? []) as $gs) {
        if (in_array((string)($gs['scope'] ?? ''), ['pages_show_list', 'pages_manage_posts', 'pages_read_engagement'], true)) {
            foreach ((array)($gs['target_ids'] ?? []) as $id) $allowed[(string)$id] = true;
        }
    }
    return ['ok' => true, 'scopes' => array_values((array)($t['scopes'] ?? [])), 'allowed_ids' => array_keys($allowed),
            'count' => count($allowed), 'valid' => $t['is_valid'] ?? null, 'error' => ''];
}

// Diagnostik mentah ke Meta. Menjawab "kenapa Page saya tidak muncul": setiap langkah dilaporkan apa adanya,
// termasuk izin yang BENAR-BENAR diberikan token (granular_scopes berisi daftar id Page yang diizinkan).
function meta_diag(string $userToken): array {
    $c = social_cfg(); $g = $c['graph_base'];
    $out = ['graph' => $g, 'age_sec' => fb_user_token_age(), 'advice' => []];

    $out['me'] = meta_try(fn() => social_http('GET', "$g/me", ['fields' => 'id,name', 'access_token' => $userToken]));

    // Izin token + daftar Page yang diizinkan pengguna saat login
    $ti = meta_token_scopes($userToken);
    $out['token'] = $ti;
    if ($ti['ok']) {
        $out['scopes'] = $ti['scopes'];
        $out['token_valid'] = $ti['valid'];
        $out['pages_allowed_by_token'] = $ti['allowed_ids'];
        $out['pages_allowed_count'] = $ti['count'];
    }

    $out['accounts'] = meta_try(function () use ($g, $userToken) {
        $rows = fb_graph_paged("$g/me/accounts", ['fields' => 'id,name,access_token', 'limit' => 100, 'access_token' => $userToken]);
        return ['count' => count($rows), 'pages' => array_map(fn($r) => [
            'id' => (string)$r['id'], 'name' => (string)($r['name'] ?? $r['id']), 'has_token' => !empty($r['access_token']),
        ], $rows)];
    });

    $biz = meta_try(fn() => fb_graph_paged("$g/me/businesses", ['fields' => 'id,name', 'limit' => 100, 'access_token' => $userToken]));
    $out['businesses'] = $biz['ok']
        ? ['ok' => true, 'error' => '', 'data' => ['count' => count($biz['data']), 'list' => $biz['data']]]
        : ['ok' => false, 'error' => $biz['error'], 'data' => ['count' => 0, 'list' => []]];

    $bp = [];
    foreach ((array)($out['businesses']['data']['list'] ?? []) as $b) {
        foreach (['owned_pages', 'client_pages'] as $edge) {
            $r = meta_try(fn() => fb_graph_paged("$g/{$b['id']}/$edge", ['fields' => 'id,name,access_token', 'limit' => 100, 'access_token' => $userToken]));
            $bp[] = [
                'business' => (string)($b['name'] ?? $b['id']), 'edge' => $edge,
                'ok' => $r['ok'], 'error' => $r['error'],
                'count' => $r['ok'] ? count($r['data']) : 0,
                'pages' => $r['ok'] ? array_map(fn($p) => ['id' => (string)$p['id'], 'name' => (string)($p['name'] ?? $p['id']), 'has_token' => !empty($p['access_token'])], $r['data']) : [],
            ];
        }
    }
    $out['business_pages'] = $bp;

    // Gabungan seperti yang dilihat studio
    $merged = [];
    foreach ((array)($out['accounts']['data']['pages'] ?? []) as $p) $merged[$p['id']] = $p;
    $fromBiz = 0;
    foreach ($bp as $row) foreach (($row['pages'] ?? []) as $p) if (!isset($merged[$p['id']])) { $merged[$p['id']] = $p; $fromBiz++; }
    $out['merged'] = ['total' => count($merged), 'from_accounts' => (int)($out['accounts']['data']['count'] ?? 0), 'from_business' => $fromBiz,
                      'without_token' => count(array_filter($merged, fn($p) => empty($p['has_token'])))];

    // ── Saran otomatis berdasarkan temuan ──
    if (!empty($out['pages_allowed_count']) && $out['merged']['total'] < $out['pages_allowed_count']) {
        $out['advice'][] = "Token kamu sebenarnya mengizinkan {$out['pages_allowed_count']} Page (lihat pages_allowed_by_token), tetapi Meta hanya mengembalikan {$out['merged']['total']}. Coba 🔄 Muat ulang daftar dulu.";
    }
    if (empty($out['scopes']) || !in_array('business_management', (array)$out['scopes'], true)) {
        $out['advice'][] = "Izin business_management belum ada di token. Isi \"extra_scopes\": \"business_management\" di config/platforms/facebook.json, lalu hubungkan ulang supaya server boleh membaca Page dari Business Portfolio.";
    }
    if (!empty($out['businesses']['ok']) && !empty($out['businesses']['data']['count']) && $out['merged']['from_business'] === 0) {
        $out['advice'][] = "Business Portfolio terbaca tetapi tidak ada Page yang bisa dibaca darinya. Biasanya karena app belum ditambahkan ke Business itu: Business Settings → Accounts → Apps → Add → pilih app-nya, lalu di Accounts → Pages → pilih Page → Assign / Connected assets → tambahkan app tersebut.";
    }
    if (!empty($out['merged']['without_token'])) {
        $out['advice'][] = "{$out['merged']['without_token']} Page tidak menyertakan access_token. Artinya app belum diberi izin pada Page itu (Business Settings → Pages → Assign app). Page seperti ini tidak bisa dipakai posting walau dihubungkan.";
    }
    if (empty($out['scopes']) || !in_array('pages_show_list', (array)$out['scopes'], true)) {
        $out['advice'][] = "Izin pages_show_list tidak ada di token — dialog login mungkin dibatalkan sebagian. Hubungkan ulang dan setujui semua permintaan.";
    }
    if (!$out['advice']) $out['advice'][] = 'Tidak ada masalah izin yang terdeteksi. Kalau jumlahnya masih kurang, bandingkan daftar di halaman ini dengan Graph API Explorer.';
    return $out;
}

// Video → /videos. 1 gambar → /photos. Carousel → tiap foto diunggah tanpa publish, lalu satu post /feed.
function fb_publish(string $pageId, string $token, string $caption, array $item): string {
    $g = social_cfg()['graph_base']; $dir = social_media_dir();
    $files = json_decode((string)$item['media'], true) ?: [];
    foreach ($files as $f) if (!is_file("$dir/$f")) throw new RuntimeException('file media hilang');
    if (!$files) throw new RuntimeException('item pool tanpa media');

    if ($item['type'] === 'video') {
        $r = social_http('POST', "$g/$pageId/videos", ['description' => $caption, 'source' => new CURLFile("$dir/$files[0]"), 'access_token' => $token]);
        return (string)($r['id'] ?? '');
    }
    if (count($files) === 1) {
        $r = social_http('POST', "$g/$pageId/photos", ['message' => $caption, 'source' => new CURLFile("$dir/$files[0]"), 'access_token' => $token]);
        return (string)($r['post_id'] ?? $r['id'] ?? '');
    }
    $fields = ['message' => $caption, 'access_token' => $token];
    foreach ($files as $i => $f) {
        $r = social_http('POST', "$g/$pageId/photos", ['published' => 'false', 'source' => new CURLFile("$dir/$f"), 'access_token' => $token]);
        $fields["attached_media[$i]"] = json_encode(['media_fbid' => $r['id']]);
    }
    return (string)(social_http('POST', "$g/$pageId/feed", $fields)['id'] ?? '');
}

// ── API pemilih halaman Facebook (dipanggil dari public/api/social/facebook.php) ──
// Aksi: GET ?a=pages | ?a=diag   POST ?a=pages_save | ?a=pages_cancel | ?a=pages_refresh
// Dipindahkan apa adanya dari api/social.php. Semua cabang berakhir dengan json_out(); kalau $a bukan salah satunya, fungsi kembali.
function social_facebook_pages_api(string $a, bool $post, array $in, array $me, PDO $db): void {
    // Daftar Page hasil OAuth terakhir yang menunggu dipilih (Administrator Utama & Admin; tanpa token).
    if (!$post && $a === 'pages') {
        if (!can_link_social($me)) json_out(['platform' => '', 'pages' => []]);
        $p = fb_pending();
        if (!$p['pages']) json_out(['platform' => '', 'pages' => []]);
        json_out(social_pages_payload($db, $p, fb_pages_token_info($p)));
    }
    // Simpan hanya halaman yang dicentang di daftar Page (?a=pages).
    if ($post && $a === 'pages_save') {
        if (!can_link_social($me)) json_out(['error' => 'Hanya Administrator Utama dan Admin.'], 403);
        $p = fb_pending();
        if (!$p['pages']) json_out(['error' => 'Daftar halaman sudah tidak ada. Ulangi dari tombol Hubungkan.'], 400);
        $ids = array_values(array_filter(array_map('strval', (array)($in['ids'] ?? [])), fn($v) => $v !== ''));
        if (!$ids) json_out(['error' => 'Pilih minimal satu halaman.'], 400);
        if (time() - (int)$p['at'] > 3600) { unset($_SESSION['social_pending']); json_out(['error' => 'Sesi pilih halaman sudah kedaluwarsa (lebih dari 1 jam). Ulangi dari tombol Hubungkan.'], 400); }
        $n = fb_save_pages($p['pages'], $ids, (string)$p['by'], (string)$p['platform']);
        unset($_SESSION['social_pending']);
        json_out($n + ['ok' => true]);
    }
    if ($post && $a === 'pages_cancel') {
        if (!can_link_social($me)) json_out(['error' => 'Hanya Administrator Utama dan Admin.'], 403);
        unset($_SESSION['social_pending']);
        json_out(['ok' => true]);
    }
    // Ambil ulang daftar halaman dari Meta tanpa login Facebook lagi (pakai token user di sesi).
    if ($post && $a === 'pages_refresh') {
        if (!can_link_social($me)) json_out(['error' => 'Hanya Administrator Utama dan Admin.'], 403);
        $p = fb_pending();
        $tok = (string)($p['user'] ?? '') !== '' ? (string)$p['user'] : fb_user_token();
        if (!$p['pages'] || $tok === '') json_out(['error' => 'Tidak ada sesi hubungkan yang aktif. Ulangi dari tombol + Hubungkan.'], 400);
        if (time() - (int)$p['at'] > 3600) { unset($_SESSION['social_pending']); json_out(['error' => 'Sesi sudah kedaluwarsa (lebih dari 1 jam). Ulangi dari tombol + Hubungkan.'], 400); }
        try {
            $res = fb_fetch_pages($tok, (string)$p['platform']);
        } catch (Throwable $e) {
            json_out(['error' => 'Meta menolak permintaan: ' . $e->getMessage()], 400);
        }
        $p['pages'] = $res['pages']; $p['src'] = $res['src']; $p['at'] = time();
        fb_pending($p);
        json_out(social_pages_payload($db, fb_pending(), fb_pages_token_info($p)));
    }
    // Diagnostik: laporkan mentah apa yang dikembalikan Meta (termasuk izin & granular_scopes).
    if (!$post && $a === 'diag') {
        if ($me['role'] !== 'superadmin') json_out(['error' => 'Hanya Administrator Utama.'], 403);
        $tok = (string)(fb_pending()['user'] ?? '') !== '' ? (string)fb_pending()['user'] : fb_user_token();
        if ($tok === '') json_out(['error' => 'Belum ada token dari sesi hubungkan. Klik + Hubungkan dulu (login Meta sekali), lalu buka diagnostik ini.'], 400);
        json_out(['ok' => true, 'diag' => meta_diag($tok)]);
    }
}
