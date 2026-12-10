<?php
/* ========== CORS (cross-origin allow) ========== */
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Range, X-Requested-With');
header('Access-Control-Expose-Headers: Content-Length, Content-Range, X-Page, X-Total-Pages');
header('Access-Control-Max-Age: 86400');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Accel-Buffering: no'); // nginx buffering off (live stream ke liye zaroori)

@ini_set('max_execution_time', 150);
@ini_set('memory_limit', '256M');
@ini_set('zlib.output_compression', '0');

function jEnc($d) {
    $r = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    return $r ?: json_encode(['error' => 'encode fail']);
}
function vote_key($k) { return substr(md5(strtolower(trim((string)$k))), 0, 16); }

/* ============ HOTXV ENGINE ============ */
const HX_BASE = 'https://hotxv.com';
const HX_SEARCH_PATH = '/search/';
const HX_TAG = 'russian';
const HX_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
const HX_TTL = 2592000;
const HX_MAX_PAGES = 30;      // hard safety cap
const HX_TIME_BUDGET = 110;   // seconds server-side auto loop ke liye

function hx_cache_dir() {
    static $d = null;
    if ($d === null) { $d = sys_get_temp_dir() . '/hxv_' . substr(md5(__DIR__), 0, 12); if (!is_dir($d)) @mkdir($d, 0755, true); }
    return $d;
}

function hx_http_get(string $url, string $referer = HX_BASE, int $retries = 2): ?string {
    for ($attempt = 0; $attempt <= $retries; $attempt++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => HX_UA,
            CURLOPT_HTTPHEADER     => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: en-US,en;q=0.9',
                "Referer: $referer",
            ],
        ]);
        $html = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_errno($ch);
        curl_close($ch);
        if ($html !== false && $err === 0 && $code >= 200 && $code < 400) return $html;
        if ($attempt < $retries) usleep(400000 * ($attempt + 1));
    }
    return null;
}

function hx_cache_get(string $key, int $ttl): ?string {
    $f = hx_cache_dir() . '/' . md5($key) . '.cache';
    if (!is_file($f)) return null;
    $mtime = @filemtime($f);
    if ($mtime === false) return null;
    if (time() - $mtime > $ttl) return null;
    $data = @file_get_contents($f);
    return $data ?: null;
}
function hx_cache_get_stale(string $key): ?string {
    $f = hx_cache_dir() . '/' . md5($key) . '.cache';
    if (!is_file($f)) return null;
    $data = @file_get_contents($f);
    return $data ?: null;
}
function hx_cache_set(string $key, string $data): void {
    @file_put_contents(hx_cache_dir() . '/' . md5($key) . '.cache', $data, LOCK_EX);
}

function hx_is_generic_text(string $t): bool {
    $t = trim($t);
    if ($t === '' || strlen($t) < 3) return true;
    $l = strtolower($t);
    if (preg_match('/^(hd|sd|4k|uhd|new|free|watch|play|view|preview|click|here|video|image|photo|thumbnail|untitled|loading|ad|ads|sponsor|advertisement|hotxv|hot xv|home|menu|close|open|next|prev|previous|more|less)$/', $l)) return true;
    if (preg_match('/^[\d\s\.\-:\/,%]+$/', $t)) return true;
    return false;
}

function hx_extract_title_from_anchor(DOMXPath $xp, DOMNode $a): string {
    foreach ($xp->query('.//img', $a) as $img) {
        $alt = trim($img->getAttribute('alt'));
        if (strlen($alt) >= 5 && !hx_is_generic_text($alt)) return $alt;
        $ti = trim($img->getAttribute('title'));
        if (strlen($ti) >= 5 && !hx_is_generic_text($ti)) return $ti;
    }
    foreach (['title','aria-label','data-title','data-name','data-video-title','data-original-title'] as $at) {
        $v = trim($a->getAttribute($at));
        if (strlen($v) >= 5 && !hx_is_generic_text($v)) return $v;
    }
    $txt = trim(preg_replace('/\s+/', ' ', $a->textContent));
    if (strlen($txt) >= 5 && !hx_is_generic_text($txt)) return $txt;

    $childSels = [
        './/*[contains(@class,"title")]',
        './/*[contains(@class,"name")]',
        './/*[contains(@class,"caption")]',
        './/*[contains(@class,"desc")]',
        './/h1','.//h2','.//h3','.//h4','.//h5','.//p','.//span',
    ];
    foreach ($childSels as $sel) {
        $n = $xp->query($sel, $a)->item(0);
        if (!$n) continue;
        $t = trim($n->getAttribute('title'));
        if (strlen($t) < 5 || hx_is_generic_text($t)) $t = trim(preg_replace('/\s+/', ' ', $n->textContent));
        if (strlen($t) >= 5 && !hx_is_generic_text($t)) return $t;
    }

    $node = $a->parentNode;
    for ($depth = 0; $depth < 5 && $node; $depth++, $node = $node->parentNode) {
        if ($node instanceof DOMElement) {
            foreach (['data-title','data-name','title','aria-label'] as $at) {
                $t = trim($node->getAttribute($at));
                if (strlen($t) >= 5 && !hx_is_generic_text($t)) return $t;
            }
        }
        $parentSels = [
            './/*[contains(@class,"title")]',
            './/*[contains(@class,"name")]',
            './/*[contains(@class,"caption")]',
            './/*[contains(@class,"desc")]',
            './/h1','.//h2','.//h3','.//h4',
        ];
        foreach ($parentSels as $sel) {
            foreach ($xp->query($sel, $node) as $n) {
                $t = trim($n->getAttribute('title'));
                if (strlen($t) < 5 || hx_is_generic_text($t)) $t = trim(preg_replace('/\s+/', ' ', $n->textContent));
                if (strlen($t) >= 5 && !hx_is_generic_text($t)) return $t;
            }
        }
        $raw = trim(preg_replace('/\s+/', ' ', $node->textContent));
        if (strlen($raw) >= 5 && strlen($raw) <= 200 && !hx_is_generic_text($raw)) return $raw;
    }
    return '';
}

function hx_parse_video_listing(string $html): array {
    $videos = [];
    try {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        $xp = new DOMXPath($dom);

        $anchors = $xp->query('//a[contains(@href, "/video-") or contains(@href, "/v/")]');
        if (!$anchors || $anchors->length === 0) return [];

        $byId = [];
        foreach ($anchors as $a) {
            $href = $a->getAttribute('href');
            if (!preg_match('~/(?:video-|v/)([a-z0-9]+)(?:[/?#]|$)~i', $href, $m)) continue;
            $id = $m[1];
            if (!isset($byId[$id])) {
                $byId[$id] = [
                    'id' => $id,
                    'url' => strpos($href, '/') === 0 ? HX_BASE . $href : $href,
                    'href_raw' => $href,
                    'titles' => [],
                    'thumb' => '',
                    'node' => $a,
                ];
            }
            $t = hx_extract_title_from_anchor($xp, $a);
            if ($t !== '') $byId[$id]['titles'][] = $t;
            if ($byId[$id]['thumb'] === '') {
                $img = $xp->query('.//img', $a)->item(0)
                    ?: $xp->query('following-sibling::img[1]', $a)->item(0)
                    ?: $xp->query('preceding-sibling::img[1]', $a)->item(0);
                if (!$img && $a->parentNode) $img = $xp->query('.//img', $a->parentNode)->item(0);
                if ($img) {
                    foreach (['src','data-src','data-original','data-lazy-src','data-thumb'] as $attr) {
                        $v = $img->getAttribute($attr);
                        if ($v && stripos($v, 'data:image') !== 0) { $byId[$id]['thumb'] = $v; break; }
                    }
                }
            }
        }

        foreach ($byId as &$info) {
            $best = '';
            foreach ($info['titles'] as $t) {
                $t = trim(preg_replace('/\s+/', ' ', $t));
                if (strlen($t) >= 5 && !hx_is_generic_text($t) && strlen($t) > strlen($best)) $best = $t;
            }
            if (strlen($best) >= 8) continue;
            $node = $info['node'];
            for ($depth = 0; $depth < 5 && $node; $depth++, $node = $node->parentNode) {
                if (!$node instanceof DOMElement) continue;
                $found = false;
                foreach (['data-title','data-name','title','aria-label'] as $at) {
                    $t = trim($node->getAttribute($at));
                    if (strlen($t) >= 5 && !hx_is_generic_text($t)) { $info['titles'][] = $t; $found = true; break; }
                }
                if ($found) break;
                foreach ($xp->query('.//*[contains(@class,"title") or contains(@class,"name") or contains(@class,"caption") or contains(@class,"desc")]', $node) as $n) {
                    $t = trim($n->getAttribute('title'));
                    if (strlen($t) < 5 || hx_is_generic_text($t)) $t = trim(preg_replace('/\s+/', ' ', $n->textContent));
                    if (strlen($t) >= 5 && !hx_is_generic_text($t)) { $info['titles'][] = $t; $found = true; }
                }
                if ($found) break;
                $raw = trim(preg_replace('/\s+/', ' ', $node->textContent));
                if (strlen($raw) >= 5 && strlen($raw) <= 200 && !hx_is_generic_text($raw)) { $info['titles'][] = $raw; break; }
            }
        }
        unset($info);

        foreach ($byId as $id => $info) {
            $best = '';
            foreach ($info['titles'] as $t) {
                $t = trim(preg_replace('/\s+/', ' ', $t));
                if (strlen($t) >= 5 && !hx_is_generic_text($t) && strlen($t) > strlen($best)) $best = $t;
            }
            $title = $best;
            if ($title === '' && preg_match('~/(?:video-|v/)[a-z0-9]+/([^/?#]+)~i', $info['href_raw'], $sm)) {
                $slug = trim(preg_replace('/[-_]+/', ' ', urldecode($sm[1])));
                if (strlen($slug) >= 3 && !hx_is_generic_text($slug)) $title = ucwords($slug);
            }
            if ($title === '') $title = 'Video ' . $id;

            $thumb = $info['thumb'];
            if ($thumb === '') $thumb = HX_BASE . '/thumbs/xv/med/' . $id . '.jpg';
            if (strpos($thumb, '//') === 0) $thumb = 'https:' . $thumb;
            elseif (strpos($thumb, '/') === 0) $thumb = HX_BASE . $thumb;

            $videos[] = ['id' => $id, 'title' => $title, 'thumbnail' => $thumb, 'url' => $info['url']];
        }
    } catch (Throwable $e) {}
    return $videos;
}

function hx_scrape_generic(string $url, string $cacheKey, array $meta): array {
    $force = isset($_GET['refresh']);
    if (!$force && ($c = hx_cache_get($cacheKey, HX_TTL))) {
        $d = json_decode($c, true);
        if (is_array($d) && !empty($d['videos'])) return $d;
    }
    $html = hx_http_get($url);
    if (!$html) {
        if ($c = hx_cache_get_stale($cacheKey)) {
            $d = json_decode($c, true);
            if (is_array($d) && !empty($d['videos'])) { $d['stale'] = true; return $d; }
        }
        return array_merge(['error' => 'Fetch failed. Check connection / try again.', 'videos' => [], 'total' => 0], $meta);
    }
    $videos = hx_parse_video_listing($html);
    if (empty($videos)) {
        if ($c = hx_cache_get_stale($cacheKey)) {
            $d = json_decode($c, true);
            if (is_array($d) && !empty($d['videos'])) { $d['stale'] = true; return $d; }
        }
        return array_merge(['error' => 'No videos parsed. Site layout may have changed.', 'videos' => [], 'total' => 0], $meta);
    }
    $result = array_merge(['total' => count($videos), 'videos' => $videos], $meta);
    hx_cache_set($cacheKey, json_encode($result));
    return $result;
}

function hx_scrape_listing(string $tag, int $page = 1): array {
    $url = HX_BASE . '/tags/' . urlencode($tag) . '/';
    if ($page > 1) $url .= '?page=' . $page;
    return hx_scrape_generic($url, "list_{$tag}_{$page}", ['tag' => $tag, 'page' => $page, 'mode' => 'tag']);
}
function hx_scrape_search(string $query, int $page = 1): array {
    $url = HX_BASE . HX_SEARCH_PATH . urlencode($query) . '/';
    if ($page > 1) $url .= '?page=' . $page;
    return hx_scrape_generic($url, "search_{$query}_{$page}", ['query' => $query, 'page' => $page, 'mode' => 'search']);
}

function hx_extract_direct_video(string $pageUrl): array {
    $cacheKey = 'vid_' . $pageUrl;
    $force = isset($_GET['refresh']);
    if (!$force && ($c = hx_cache_get($cacheKey, HX_TTL))) {
        $d = json_decode($c, true);
        if (is_array($d) && (!empty($d['streams']) || !empty($d['iframe']))) return $d;
    }
    $html = hx_http_get($pageUrl);
    if (!$html) {
        if ($c = hx_cache_get_stale($cacheKey)) {
            $d = json_decode($c, true);
            if (is_array($d) && (!empty($d['streams']) || !empty($d['iframe']))) return $d;
        }
        return ['error' => 'Fetch failed', 'streams' => [], 'page_url' => $pageUrl];
    }

    $streams = []; $type = 'unknown'; $iframe = null;
    if (preg_match_all('/<video[^>]*>.*?<source[^>]+src=["\']([^"\']+)["\'][^>]*>/is', $html, $m)) {
        foreach ($m[1] as $s) $streams[] = $s; $type = 'html5_source';
    }
    if (empty($streams) && preg_match('/<video[^>]+src=["\']([^"\']+)["\']/i', $html, $m)) {
        $streams[] = $m[1]; $type = 'html5_video';
    }
    if (empty($streams)) {
        foreach (['og:video:secure_url','og:video:url','og:video'] as $prop) {
            $p = preg_quote($prop, '/');
            if (preg_match("/<meta[^>]+property=[\"']{$p}[\"'][^>]+content=[\"']([^\"']+)[\"']/i", $html, $m)) {
                $streams[] = $m[1]; $type = 'og_meta'; break;
            }
        }
    }
    if (empty($streams) && preg_match('/"contentUrl"\s*:\s*"([^"]+)"/i', $html, $m)) {
        $streams[] = $m[1]; $type = 'json_ld';
    }
    if (empty($streams) && preg_match_all('/["\'](?:file|hls|src|videoUrl|video_url|stream)["\']\s*:\s*["\']([^"\']+\.(?:mp4|m3u8)[^"\']*)["\']/i', $html, $m)) {
        foreach ($m[1] as $s) $streams[] = $s; $type = 'js_config';
    }
    if (empty($streams) && preg_match_all('/data-(?:video-)?src=["\']([^"\']+\.(?:mp4|m3u8)[^"\']*)["\']/i', $html, $m)) {
        foreach ($m[1] as $s) $streams[] = $s; $type = 'data_attr';
    }
    if (empty($streams) && preg_match_all('~https?://[^"\'\s<>]+\.(?:mp4|m3u8)[^"\'\s<>]*~i', $html, $m)) {
        $streams = array_unique($m[0]); $type = 'raw_url';
    }
    if (preg_match('/<iframe[^>]+src=["\']([^"\']+)["\']/i', $html, $m)) $iframe = trim($m[1]);

    $clean = [];
    foreach ($streams as $s) {
        $s = html_entity_decode(str_replace('\/', '/', trim($s)));
        if (strpos($s, '//') === 0) $s = 'https:' . $s;
        elseif (strpos($s, '/') === 0) $s = HX_BASE . $s;
        if (filter_var($s, FILTER_VALIDATE_URL)) $clean[] = $s;
    }
    if ($iframe && strpos($iframe, '//') === 0) $iframe = 'https:' . $iframe;

    $result = ['streams' => array_values(array_unique($clean)), 'type' => $type, 'iframe' => $iframe, 'page_url' => $pageUrl];
    if (!empty($result['streams']) || !empty($result['iframe'])) hx_cache_set($cacheKey, json_encode($result));
    return $result;
}

/* helper: page result -> clean items */
function hx_page_items(array $r): array {
    $out = [];
    foreach ($r['videos'] ?? [] as $v) {
        $t = trim(html_entity_decode((string)($v['title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($t === '') continue;
        $out[] = [
            'title' => $t,
            'thumb' => (string)($v['thumbnail'] ?? ''),
            'link'  => (string)($v['url'] ?? ''),
            'vk'    => vote_key('Hentai|' . $t),
        ];
    }
    return $out;
}

/* helper: ek page fetch */
function hx_fetch_page(string $q, int $page): array {
    return $q !== '' ? hx_scrape_search($q, $page) : hx_scrape_listing(HX_TAG, $page);
}

/* ============ ROUTER ============ */
$__act   = $_GET['action'] ?? 'hx_list';
$q       = trim((string)($_GET['q'] ?? ''));
$startPg = max(1, (int)($_GET['start_page'] ?? ($_GET['page'] ?? 1)));
$stream  = !empty($_GET['stream']);
$auto    = !empty($_GET['auto']);
$maxPg   = min(HX_MAX_PAGES, max(1, (int)($_GET['pages'] ?? ($auto ? HX_MAX_PAGES : 1))));
$budget  = HX_TIME_BUDGET;
$t0      = time();

/* ---- stream (NDJSON, real-time) ---- */
if ($__act === 'hx_list' && $stream) {
    header('Content-Type: application/x-ndjson; charset=utf-8');
    while (ob_get_level()) ob_end_clean();
    @set_time_limit(0);
    $sent = 0; $pg = $startPg; $stop = false;
    while (!$stop && $pg < $startPg + $maxPg && (time() - $t0) < $budget) {
        $r = hx_fetch_page($q, $pg);
        $items = hx_page_items($r);
        if (empty($items)) {
            echo jEnc(['type' => 'done', 'pages_fetched' => $pg - $startPg, 'total_items' => $sent, 'next_page' => null]) . "\n";
            flush();
            $stop = true; break;
        }
        foreach ($items as $it) {
            echo jEnc(array_merge(['type' => 'item', 'page' => $pg], $it)) . "\n";
            $sent++;
            if (function_exists('ob_flush')) @ob_flush();
            @flush();
        }
        $next = $pg + 1;
        echo jEnc(['type' => 'page_done', 'page' => $pg, 'items_in_page' => count($items), 'next_page' => $next]) . "\n";
        if (function_exists('ob_flush')) @ob_flush();
        @flush();
        $pg++;
    }
    if (!$stop) {
        $next = ($pg < $startPg + $maxPg) ? $pg : null;
        echo jEnc(['type' => 'done', 'pages_fetched' => $pg - $startPg, 'total_items' => $sent, 'next_page' => $next, 'timeout' => (time() - $t0) >= $budget]) . "\n";
        flush();
    }
    exit;
}

/* ---- normal JSON (single / batch auto) ---- */
header('Content-Type: application/json; charset=utf-8');

if ($__act === 'hx_list' || $__act === '') {
    $all = []; $pg = $startPg; $nextPage = null; $error = null;
    while ($pg < $startPg + $maxPg && (time() - $t0) < $budget) {
        $r = hx_fetch_page($q, $pg);
        $items = hx_page_items($r);
        if (empty($items)) {
            if ($pg === $startPg && !empty($r['error'])) $error = $r['error'];
            $nextPage = null;
            break;
        }
        foreach ($items as $it) $all[] = array_merge(['page' => $pg], $it);
        $nextPage = $pg + 1;
        $pg++;
    }
    if (empty($all) && $error) { echo jEnc(['ok' => false, 'error' => $error]); exit; }
    echo jEnc([
        'ok'            => true,
        'start_page'    => $startPg,
        'pages_fetched' => $pg - $startPg,
        'total'         => count($all),
        'next_page'     => $nextPage,
        'timeout'       => (time() - $t0) >= $budget,
        'items'         => $all,
    ]);
    exit;
}

if ($__act === 'hx_stream') {
    $u = (string)($_GET['url'] ?? '');
    if (!preg_match('~^https?://(?:www\.)?hotxv\.com/video-~i', $u)) { echo jEnc(['ok' => false, 'error' => 'bad url']); exit; }
    $d = hx_extract_direct_video($u);
    $s = null;
    foreach ($d['streams'] ?? [] as $x) { if (stripos($x, '.mp4') !== false) { $s = $x; break; } }
    if (!$s) $s = $d['streams'][0] ?? null;
    if (!$s) { echo jEnc(['ok' => false, 'error' => 'Video URL nahi mila', 'raw' => $d]); exit; }
    echo jEnc(['ok' => true, 'url' => $s]);
    exit;
}

echo jEnc(['ok' => false, 'error' => 'unknown action', 'endpoints' => ['hx_list', 'hx_stream']]);