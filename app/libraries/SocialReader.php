<?php
declare(strict_types=1);

/**
 * Pembaca postingan sosial media (Instagram, Facebook, TikTok, Threads, X/Twitter, YouTube, Reddit, Bluesky,
 * LinkedIn, Pinterest, Telegram, dan situs lain lewat meta Open Graph).
 *
 * Tanpa layanan berbayar & tanpa login akun: memakai endpoint publik resmi (oEmbed / API publik) bila ada,
 * lalu membaca meta Open Graph sebagai cadangan, seperti yang dilakukan pratinjau link di aplikasi chat.
 * Postingan privat / perlu login / diblokir platform tidak bisa dibaca → RuntimeException berpesan jelas.
 *
 * Pemakaian: (new SocialReader($cfg, $getter))->read($url)
 *   $getter(string $url, int $maxBytes, array $opt): array{0:int,1:string,2:string,3:string}
 *     = [kode HTTP, body, content-type, url akhir]; $opt: ua (string), headers (string[]).
 *     Getter wajib "lunak": kegagalan jaringan mengembalikan kode 0, bukan menghentikan skrip.
 *
 * Hasil read():
 *   platform, platform_label, url, author, handle, text, title, images[], is_video, published, source, note
 */
final class SocialReader
{
    public const UA_FB = 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)';
    public const UA_TW = 'Twitterbot/1.0';
    public const UA_DC = 'Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)';
    public const UA_BR = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

    private const LABELS = [
        'instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'threads' => 'Threads', 'x' => 'X (Twitter)',
        'youtube' => 'YouTube', 'reddit' => 'Reddit', 'bluesky' => 'Bluesky', 'linkedin' => 'LinkedIn', 'pinterest' => 'Pinterest',
        'telegram' => 'Telegram',
    ];
    /** host (tanpa www.) berakhiran → platform */
    private const HOSTS = [
        'instagram.com' => 'instagram', 'instagr.am' => 'instagram',
        'facebook.com' => 'facebook', 'fb.com' => 'facebook', 'fb.watch' => 'facebook', 'fb.me' => 'facebook',
        'tiktok.com' => 'tiktok',
        'threads.net' => 'threads', 'threads.com' => 'threads',
        'x.com' => 'x', 'twitter.com' => 'x', 'fxtwitter.com' => 'x', 'vxtwitter.com' => 'x', 'fixupx.com' => 'x', 't.co' => 'x',
        'youtube.com' => 'youtube', 'youtu.be' => 'youtube',
        'reddit.com' => 'reddit', 'redd.it' => 'reddit',
        'bsky.app' => 'bluesky',
        'linkedin.com' => 'linkedin', 'lnkd.in' => 'linkedin',
        'pinterest.com' => 'pinterest', 'pin.it' => 'pinterest',
        't.me' => 'telegram', 'telegram.me' => 'telegram',
    ];

    /** @var callable */
    private $get;
    private array $cfg;

    public function __construct(array $cfg, callable $getter)
    {
        $this->cfg = $cfg;
        $this->get = $getter;
    }

    /** Nama platform (kunci) kalau URL adalah link sosial media yang dikenal; selain itu null. */
    public static function platformOf(string $url): ?string
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^(www|m|mobile|web|l|lm|vt|vm|old|np)\./', '', $host) ?? $host;
        foreach (self::HOSTS as $suffix => $platform) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) return $platform;
        }
        if (preg_match('/(^|\.)pinterest\.[a-z.]{2,6}$/', $host)) return 'pinterest';
        return null;
    }

    public static function label(string $platform): string { return self::LABELS[$platform] ?? ucfirst($platform); }

    // ═════════════════════════ pintu masuk ═════════════════════════

    public function read(string $url): array
    {
        $url = trim($url);
        $platform = self::platformOf($url);
        if ($platform === null) throw new RuntimeException('Link ini bukan postingan sosial media yang dikenali.');
        $label = self::label($platform);
        $r = null;
        try {
            $r = match ($platform) {
                'x'         => $this->readX($url),
                'tiktok'    => $this->readTikTok($url),
                'instagram' => $this->readInstagram($url),
                'facebook'  => $this->readFacebook($url),
                'threads'   => $this->readThreads($url),
                'youtube'   => $this->readYouTube($url),
                'reddit'    => $this->readReddit($url),
                'bluesky'   => $this->readBluesky($url),
                default     => $this->readOg($url, [self::UA_FB, self::UA_TW, self::UA_BR]),
            };
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && $e->getCode() === 1) throw $e;   // pesan sudah ramah → teruskan
            $r = null;
        }
        if (!$r || (trim((string)($r['text'] ?? '')) === '' && trim((string)($r['title'] ?? '')) === '')) {
            throw new RuntimeException("Postingan $label tidak bisa dibaca (kemungkinan privat, perlu login, dihapus, atau diblokir platform). Tempel isi postingan secara manual di kolom Prompt Konten.");
        }
        return $this->finish($platform, $url, $r);
    }

    private function finish(string $platform, string $url, array $r): array
    {
        $text = self::clean((string)($r['text'] ?? ''));
        $title = self::clean((string)($r['title'] ?? ''));
        if ($text === '') $text = $title;
        if ($title === '') $title = mb_substr(preg_split('/(?<=[.!?])\s|\n/u', $text, 2)[0] ?? $text, 0, 90);
        $handle = ltrim(trim((string)($r['handle'] ?? '')), '@');
        $imgs = [];
        foreach ((array)($r['images'] ?? []) as $i) {
            $i = trim((string)$i);
            if (preg_match('~^https?://~i', $i) && !in_array($i, $imgs, true)) $imgs[] = $i;
        }
        $isVideo = (bool)($r['is_video'] ?? false);
        $note = (string)($r['note'] ?? '');
        if ($isVideo && $note === '') $note = 'Ini postingan video: yang terbaca hanya keterangan/caption-nya, bukan isi suara atau gambar video.';
        return [
            'platform' => $platform, 'platform_label' => self::label($platform), 'url' => (string)($r['url'] ?? $url),
            'author' => self::clean((string)($r['author'] ?? '')), 'handle' => $handle,
            'text' => mb_substr($text, 0, 6000), 'title' => mb_substr($title, 0, 200),
            'images' => array_slice($imgs, 0, 10), 'is_video' => $isVideo,
            'published' => (string)($r['published'] ?? ''), 'source' => (string)($r['source'] ?? ''), 'note' => $note,
        ];
    }

    // ═════════════════════════ per platform ═════════════════════════

    private function readX(string $url): ?array
    {
        $p = parse_url($url);
        $path = (string)($p['path'] ?? '');
        if (strtolower((string)($p['host'] ?? '')) === 't.co') {   // link pendek → ikuti pengalihan
            [, , , $final] = $this->fetch($url, 65536);
            $path = (string)parse_url($final, PHP_URL_PATH); $url = $final;
        }
        if (!preg_match('~^/(?:i/web/)?([A-Za-z0-9_]{1,30}|i)/status(?:es)?/(\d{1,25})~', $path, $m)) return null;
        [$user, $id] = [$m[1], $m[2]];
        // 1) API publik FxTwitter: teks utuh (termasuk post panjang), foto, video, kutipan
        $j = $this->json("https://api.fxtwitter.com/$user/status/$id");
        $t = $j['tweet'] ?? null;
        if (is_array($t) && (($t['text'] ?? '') !== '' || !empty($t['media']))) {
            $text = (string)($t['text'] ?? '');
            if (!empty($t['quote']['text'])) {
                $q = $t['quote'];
                $text .= "\n\n[Mengutip " . ($q['author']['name'] ?? 'akun lain') . ' (@' . ($q['author']['screen_name'] ?? '?') . ')]: ' . $q['text'];
            }
            $imgs = [];
            foreach ((array)($t['media']['photos'] ?? []) as $ph) if (!empty($ph['url'])) $imgs[] = $ph['url'];
            $hasVid = !empty($t['media']['videos']);
            foreach ((array)($t['media']['videos'] ?? []) as $v) if (!empty($v['thumbnail_url'])) $imgs[] = $v['thumbnail_url'];
            $stat = [];
            if (isset($t['likes'])) $stat[] = number_format((int)$t['likes'], 0, ',', '.') . ' suka';
            if (isset($t['retweets'])) $stat[] = number_format((int)$t['retweets'], 0, ',', '.') . ' repost';
            if (isset($t['replies'])) $stat[] = number_format((int)$t['replies'], 0, ',', '.') . ' balasan';
            return ['text' => $text, 'author' => $t['author']['name'] ?? '', 'handle' => $t['author']['screen_name'] ?? $user,
                'images' => $imgs, 'is_video' => $hasVid, 'published' => (string)($t['created_at'] ?? ''), 'source' => 'fxtwitter',
                'note' => $stat ? 'Interaksi: ' . implode(', ', $stat) . '.' : ''];
        }
        // 2) cadangan: oEmbed resmi X
        $j = $this->json('https://publish.twitter.com/oembed?omit_script=1&url=' . rawurlencode("https://twitter.com/$user/status/$id"));
        if (!empty($j['html'])) {
            return ['text' => $this->oembedText((string)$j['html']), 'author' => $j['author_name'] ?? '', 'handle' => $user, 'source' => 'oembed'];
        }
        return $this->readOg("https://x.com/$user/status/$id", [self::UA_TW, self::UA_FB]);
    }

    private function readTikTok(string $url): ?array
    {
        $final = $url;
        if (preg_match('~^https?://(vm|vt)\.tiktok\.com/|tiktok\.com/t/~i', $url)) {   // link pendek → ikuti pengalihan
            [, , , $f] = $this->fetch($url, 32768);
            if ($f) $final = $f;
        }
        $final = preg_replace('~\?.*$~', '', $final) ?? $final;
        $j = $this->json('https://www.tiktok.com/oembed?url=' . rawurlencode($final));
        if (!empty($j['title']) || !empty($j['author_name'])) {
            $handle = $j['author_unique_id'] ?? '';
            if ($handle === '' && !empty($j['author_url'])) $handle = ltrim((string)basename((string)parse_url($j['author_url'], PHP_URL_PATH)), '@');
            return ['text' => (string)($j['title'] ?? ''), 'author' => $j['author_name'] ?? '', 'handle' => $handle,
                'images' => !empty($j['thumbnail_url']) ? [$j['thumbnail_url']] : [], 'is_video' => true, 'url' => $final, 'source' => 'oembed'];
        }
        $r = $this->readOg($final, [self::UA_FB, self::UA_TW, self::UA_BR]);
        if ($r) { $r['is_video'] = true; if (empty($r['handle']) && preg_match('~/@([\w.]+)~', $final, $m)) $r['handle'] = $m[1]; }
        return $r;
    }

    private function readInstagram(string $url): ?array
    {
        $clean = preg_replace('~\?.*$~', '', $url) ?? $url;
        $isVideo = (bool)preg_match('~/(reels?|tv)/~i', $clean);
        $code = preg_match('~/(?:p|reels?|tv)/([A-Za-z0-9_-]+)~i', $clean, $m) ? $m[1] : '';
        // 1) oEmbed resmi Meta (kalau app Meta di config punya fitur oEmbed Read)
        $o = $this->metaOembed('instagram_oembed', $clean);
        $r = null;
        if ($o && (!empty($o['title']) || !empty($o['html']))) {
            $r = ['text' => (string)($o['title'] ?? '') !== '' ? $o['title'] : $this->oembedText((string)$o['html']),
                'author' => $o['author_name'] ?? '', 'images' => !empty($o['thumbnail_url']) ? [$o['thumbnail_url']] : [], 'source' => 'oembed-meta'];
        }
        // 2) meta Open Graph (pratinjau link)
        if (!$r || trim((string)$r['text']) === '') {
            $og = $this->og($clean, [self::UA_FB, self::UA_TW, self::UA_DC]);
            if ($og) {
                [$handle, $cap] = self::parseIgDesc((string)($og['description'] ?? ''));
                $title = (string)($og['title'] ?? '');
                $author = preg_match('~^(.*?)\s+(?:on|di)\s+Instagram\b~iu', $title, $m2) ? trim($m2[1]) : '';
                if ($cap === '' && preg_match('~Instagram\s*:\s*["“”](.+?)["“”]?\s*$~su', $title, $m3)) $cap = $m3[1];
                $r2 = ['text' => $cap, 'author' => $author ?: ($r['author'] ?? ''), 'handle' => $handle, 'images' => $og['images'] ?? [], 'source' => 'og'];
                if ($cap !== '') $r = $r2 + ($r ?? []);
                elseif (!$r) $r = $r2;
            }
        }
        // 3) halaman embed (sering terbuka tanpa login)
        if ((!$r || trim((string)$r['text']) === '') && $code !== '') {
            $e = $this->igEmbed($code);
            if ($e) $r = $e + ($r ?? []);
        }
        if ($r) { $r['is_video'] = $isVideo; $r['url'] = $clean; }
        return $r;
    }

    private function readFacebook(string $url): ?array
    {
        $o = null;
        foreach (['oembed_post', 'oembed_video'] as $kind) {
            $o = $this->metaOembed($kind, $url);
            if ($o && !empty($o['html'])) break;
            $o = null;
        }
        $r = null;
        if ($o) {
            $t = $this->oembedText((string)$o['html']);
            if ($t !== '') $r = ['text' => $t, 'author' => $o['author_name'] ?? '', 'source' => 'oembed-meta'];
        }
        $og = $this->og($url, [self::UA_FB, self::UA_TW, self::UA_DC]);
        if ($og) {
            $desc = (string)($og['description'] ?? '');
            $title = (string)($og['title'] ?? '');
            if (!$r && ($desc !== '' || $title !== '')) $r = ['text' => $desc, 'title' => $title, 'author' => $title, 'source' => 'og'];
            if ($r) $r['images'] = $og['images'] ?? [];
        }
        if ($r) $r['is_video'] = (bool)preg_match('~/(videos?|reel|watch)/|fb\.watch~i', $url);
        return $r;
    }

    private function readThreads(string $url): ?array
    {
        $og = $this->og($url, [self::UA_FB, self::UA_TW, self::UA_DC]);
        if (!$og) return null;
        $title = (string)($og['title'] ?? '');
        $author = ''; $handle = '';
        if (preg_match('~^(.*?)\s*\(@([\w.]+)\)~u', $title, $m)) { $author = trim($m[1]); $handle = $m[2]; }
        if ($handle === '' && preg_match('~/@([\w.]+)~', $url, $m)) $handle = $m[1];
        $text = (string)($og['description'] ?? '');
        if ($text === '') return null;
        return ['text' => $text, 'author' => $author, 'handle' => $handle, 'images' => $og['images'] ?? [], 'source' => 'og'];
    }

    private function readYouTube(string $url): ?array
    {
        $j = $this->json('https://www.youtube.com/oembed?format=json&url=' . rawurlencode($url));
        $og = $this->og($url, [self::UA_BR, self::UA_FB]);
        $title = (string)($j['title'] ?? ($og['title'] ?? ''));
        if ($title === '') return null;
        $desc = (string)($og['description'] ?? '');
        $imgs = [];
        if (!empty($j['thumbnail_url'])) $imgs[] = $j['thumbnail_url'];
        foreach ((array)($og['images'] ?? []) as $i) $imgs[] = $i;
        return ['title' => $title, 'text' => $title . ($desc !== '' ? "\n\n" . $desc : ''), 'author' => $j['author_name'] ?? ($og['author'] ?? ''),
            'images' => $imgs, 'is_video' => true, 'source' => $j ? 'oembed' : 'og',
            'note' => 'Video YouTube: yang terbaca judul dan deskripsinya, bukan transkrip isi video.'];
    }

    private function readReddit(string $url): ?array
    {
        $clean = preg_replace('~[?#].*$~', '', $url) ?? $url;
        if (preg_match('~/comments/~', $clean)) {
            $j = $this->json(rtrim($clean, '/') . '.json?raw_json=1', [self::UA_BR]);
            $d = $j[0]['data']['children'][0]['data'] ?? null;
            if (is_array($d) && !empty($d['title'])) {
                $imgs = [];
                foreach ((array)($d['preview']['images'] ?? []) as $pv) if (!empty($pv['source']['url'])) $imgs[] = $pv['source']['url'];
                if (!$imgs && !empty($d['url_overridden_by_dest']) && preg_match('~\.(jpe?g|png|webp)(\?|$)~i', (string)$d['url_overridden_by_dest'])) $imgs[] = $d['url_overridden_by_dest'];
                return ['title' => $d['title'], 'text' => $d['title'] . (($d['selftext'] ?? '') !== '' ? "\n\n" . $d['selftext'] : ''),
                    'author' => 'r/' . ($d['subreddit'] ?? ''), 'handle' => $d['author'] ?? '', 'images' => $imgs,
                    'is_video' => !empty($d['is_video']), 'published' => !empty($d['created_utc']) ? gmdate('c', (int)$d['created_utc']) : '', 'source' => 'reddit-json'];
            }
        }
        return $this->readOg($clean, [self::UA_FB, self::UA_TW, self::UA_BR]);
    }

    private function readBluesky(string $url): ?array
    {
        if (!preg_match('~/profile/([^/]+)/post/([A-Za-z0-9]+)~', $url, $m)) return $this->readOg($url, [self::UA_FB, self::UA_BR]);
        [$actor, $rkey] = [$m[1], $m[2]];
        if (!str_starts_with($actor, 'did:')) {
            $j = $this->json('https://public.api.bsky.app/xrpc/com.atproto.identity.resolveHandle?handle=' . rawurlencode($actor));
            if (empty($j['did'])) return null;
            $actor = $j['did'];
        }
        $j = $this->json('https://public.api.bsky.app/xrpc/app.bsky.feed.getPostThread?depth=0&parentHeight=0&uri=' . rawurlencode("at://$actor/app.bsky.feed.post/$rkey"));
        $post = $j['thread']['post'] ?? null;
        if (!is_array($post) || !isset($post['record']['text'])) return null;
        $imgs = [];
        foreach ((array)($post['embed']['images'] ?? []) as $im) if (!empty($im['fullsize'])) $imgs[] = $im['fullsize'];
        if (!empty($post['embed']['thumbnail'])) $imgs[] = $post['embed']['thumbnail'];
        return ['text' => (string)$post['record']['text'], 'author' => $post['author']['displayName'] ?? '', 'handle' => $post['author']['handle'] ?? '',
            'images' => $imgs, 'published' => (string)($post['record']['createdAt'] ?? ''), 'source' => 'bsky-api'];
    }

    /** Situs lain (LinkedIn, Pinterest, Telegram, dll): cukup meta Open Graph. */
    private function readOg(string $url, array $uas): ?array
    {
        $og = $this->og($url, $uas);
        if (!$og) return null;
        $text = (string)($og['description'] ?? '');
        $title = (string)($og['title'] ?? '');
        if ($text === '' && $title === '') return null;
        return ['title' => $title, 'text' => $text, 'author' => $og['author'] ?? ($og['site'] ?? ''), 'images' => $og['images'] ?? [], 'source' => 'og'];
    }

    // ═════════════════════════ helpers: jaringan ═════════════════════════

    private function fetch(string $url, int $max = 1048576, array $opt = []): array
    {
        try { $r = ($this->get)($url, $max, $opt); } catch (Throwable $e) { return [0, '', '', $url]; }
        return is_array($r) && count($r) >= 4 ? $r : [0, '', '', $url];
    }

    /** GET JSON; $uas: daftar User-Agent yang dicoba berurutan. Mengembalikan [] kalau gagal. */
    private function json(string $url, array $uas = ['Mozilla/5.0 (compatible; ING-Studio/1.0)']): array
    {
        foreach ($uas as $ua) {
            [$code, $body] = $this->fetch($url, 2097152, ['ua' => $ua, 'headers' => ['Accept: application/json']]);
            if ($code >= 200 && $code < 300 && $body !== '') {
                $j = json_decode($body, true);
                if (is_array($j)) return $j;
            }
        }
        return [];
    }

    /** oEmbed Meta (Instagram / Facebook). Perlu app Meta dengan fitur "oEmbed Read"; kalau tidak ada → null. */
    private function metaOembed(string $kind, string $url): ?array
    {
        $id = trim((string)($this->cfg['meta_app_id'] ?? '')); $sec = trim((string)($this->cfg['meta_app_secret'] ?? ''));
        if ($id === '' || $sec === '') return null;
        $base = rtrim((string)($this->cfg['graph_base'] ?? 'https://graph.facebook.com/v23.0'), '/');
        if (!preg_match('~^https://graph\.facebook\.com/~', $base)) $base = 'https://graph.facebook.com/v23.0';
        $j = $this->json($base . '/' . $kind . '?omitscript=true&url=' . rawurlencode($url) . '&access_token=' . rawurlencode($id . '|' . $sec));
        return $j && empty($j['error']) ? $j : null;
    }

    // ═════════════════════════ helpers: parsing ═════════════════════════

    /**
     * Baca meta Open Graph / Twitter Card; coba beberapa User-Agent sampai dapat isi (bukan halaman login).
     * @return array{title?:string,description?:string,images?:string[],site?:string,author?:string}|null
     */
    private function og(string $url, array $uas): ?array
    {
        foreach ($uas as $ua) {
            [$code, $body, , $final] = $this->fetch($url, 1048576, ['ua' => $ua]);
            if ($code < 200 || $code >= 400 || $body === '') continue;
            $meta = self::parseMeta($body);
            $title = trim((string)($meta['og:title'][0] ?? $meta['twitter:title'][0] ?? ''));
            $desc = trim((string)($meta['og:description'][0] ?? $meta['twitter:description'][0] ?? $meta['description'][0] ?? ''));
            if ($title === '') { $title = self::htmlTitle($body); }
            if (self::isLoginWall($title, $desc, (string)$final)) continue;
            if ($title === '' && $desc === '') continue;
            $imgs = array_merge($meta['og:image'] ?? [], $meta['og:image:url'] ?? [], $meta['og:image:secure_url'] ?? [], $meta['twitter:image'] ?? []);
            return ['title' => $title, 'description' => $desc, 'images' => array_values(array_unique($imgs)),
                'site' => (string)($meta['og:site_name'][0] ?? ''), 'author' => (string)($meta['article:author'][0] ?? $meta['author'][0] ?? '')];
        }
        return null;
    }

    private static function isLoginWall(string $title, string $desc, string $final): bool
    {
        if (preg_match('~/(accounts/login|login|checkpoint|i/flow/login)\b~i', (string)parse_url($final, PHP_URL_PATH))) return true;
        if (preg_match('~^\s*(log\s?in|login|masuk|sign\s?in|instagram|facebook|threads|x|twitter|tiktok|just a moment|attention required)\s*(•.*|\|.*|-.*)?$~iu', $title)) return $desc === '' || mb_strlen($desc) < 40;
        return false;
    }

    /** @return array<string,string[]> nama meta → daftar nilai (urutan kemunculan) */
    private static function parseMeta(string $html): array
    {
        $out = [];
        $prev = libxml_use_internal_errors(true);
        $d = new DOMDocument();
        // hanya <head> yang perlu: potong supaya cepat pada halaman besar
        $pos = stripos($html, '</head>');
        $head = $pos !== false ? substr($html, 0, $pos + 7) : substr($html, 0, 300000);
        $d->loadHTML('<?xml encoding="utf-8"?>' . $head, LIBXML_NOWARNING | LIBXML_NOERROR);
        foreach ($d->getElementsByTagName('meta') as $m) {
            $k = strtolower(trim($m->getAttribute('property') ?: $m->getAttribute('name')));
            $v = trim($m->getAttribute('content'));
            if ($k !== '' && $v !== '') $out[$k][] = $v;
        }
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        return $out;
    }

    private static function htmlTitle(string $html): string
    {
        return preg_match('~<title[^>]*>(.*?)</title>~is', $html, $m) ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    }

    /**
     * og:description Instagram → [username, caption].
     *   '1,234 likes, 56 comments - natgeo on October 5, 2025: "Teks caption."'
     *   '1.234 suka, 56 komentar - natgeo pada 5 Oktober 2025: "Teks caption."'
     * @return array{0:string,1:string}
     */
    public static function parseIgDesc(string $desc): array
    {
        $desc = trim($desc);
        if ($desc === '') return ['', ''];
        if (preg_match('~^.*?\s-\s([A-Za-z0-9._]+)\s(?:on|pada)\s[^:"“”]{3,40}:\s*["“”]([\s\S]*?)["“”]\.?\s*$~u', $desc, $m)) return [$m[1], trim($m[2])];
        if (preg_match('~^[\d.,KMkmrb\s]+(?:likes?|suka|komentar|comments?)\b~u', $desc)) return ['', '']; // hanya angka interaksi, tanpa caption
        return ['', $desc];
    }

    /** Teks inti dari HTML oEmbed (blockquote): ambil <p> pertama, tanpa tanda tangan "— Nama (@akun) tanggal". */
    private function oembedText(string $html): string
    {
        $prev = libxml_use_internal_errors(true);
        $d = new DOMDocument();
        $d->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_NOWARNING | LIBXML_NOERROR);
        $ps = $d->getElementsByTagName('p');
        $text = '';
        if ($ps->length) {
            $p = $ps->item(0);
            foreach ($p->getElementsByTagName('br') as $br) $br->parentNode?->replaceChild($d->createTextNode("\n"), $br);
            $text = $p->textContent;
        } else {
            $text = $d->documentElement?->textContent ?? '';
        }
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        return self::clean($text);
    }

    /** Halaman embed Instagram: caption, username, gambar. Format bisa berubah — best effort. */
    private function igEmbed(string $code): ?array
    {
        [$c, $body] = $this->fetch("https://www.instagram.com/p/$code/embed/captioned/", 1048576, ['ua' => self::UA_BR]);
        if ($c < 200 || $c >= 400 || $body === '') return null;
        $prev = libxml_use_internal_errors(true);
        $d = new DOMDocument();
        $d->loadHTML('<?xml encoding="utf-8"?>' . $body, LIBXML_NOWARNING | LIBXML_NOERROR);
        $x = new DOMXPath($d);
        $handle = trim((string)$x->evaluate('string((//*[contains(@class,"UsernameText") or contains(@class,"CaptionUsername")])[1])'));
        $capNode = $x->query('(//div[contains(@class,"Caption")])[1]')->item(0);
        $cap = '';
        if ($capNode) {
            foreach (iterator_to_array($x->query('.//a[contains(@class,"CaptionUsername")] | .//*[contains(@class,"CaptionComments")]', $capNode)) as $n) $n->parentNode?->removeChild($n);
            foreach ($capNode->getElementsByTagName('br') as $br) $br->parentNode?->replaceChild($d->createTextNode("\n"), $br);
            $cap = trim($capNode->textContent);
            if ($handle !== '' && str_starts_with($cap, $handle)) $cap = trim(substr($cap, strlen($handle)));
        }
        $img = trim((string)$x->evaluate('string((//img[contains(@class,"EmbeddedMediaImage")]/@src)[1])'));
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        if ($cap === '' && $img === '') return null;
        return ['text' => $cap, 'handle' => $handle, 'images' => $img !== '' ? [html_entity_decode($img)] : [], 'source' => 'embed'];
    }

    private static function clean(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $s) ?? $s;
        $s = preg_replace('/[ \t\x{00A0}]+/u', ' ', $s) ?? $s;
        $s = preg_replace('/ *\n */', "\n", $s) ?? $s;
        $s = preg_replace('/\n{3,}/', "\n\n", $s) ?? $s;
        return trim($s);
    }
}
