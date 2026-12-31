<?php
/** AnimeVillage Manga Reader — 25-25 batch loading */
error_reporting(E_ALL);
ini_set('display_errors', '0');
set_time_limit(90);

// CORS: sirf apni site ko allow karna ho to '*' ki jagah 'https://yoursite.com' likhein
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

const BASE = 'https://www.animevillage.org';
// Apna app naam aur contact likhein (MangaDex asli User-Agent maangta hai)
const UA = 'GgMangaReader/1.0 (+https://example.com/contact)';
const PER_BATCH = 25;

$cacheDir = __DIR__ . '/cache';
foreach (['', '/list', '/chapters', '/meta'] as $d) {
    if (!is_dir($cacheDir . $d)) @mkdir($cacheDir . $d, 0755, true);
}

function q($k) { return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : ''; }
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function safeId($s) { return preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $s) ? $s : ''; }

function httpGet($url, $follow = true, $timeout = 20) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => UA,
    ]);
    $body = curl_exec($ch);
    $res = [
        'code' => curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
        'body' => $body,
    ];
    curl_close($ch);
    return $res;
}

function fetchJson($url, $timeout = 20) {
    $r = httpGet($url, true, $timeout);
    if ($r['code'] < 200 || $r['code'] >= 300 || !$r['body']) return null;
    $j = json_decode($r['body'], true);
    return is_array($j) ? $j : null;
}

function readCache($file, $ttl) {
    if (!is_file($file) || time() - filemtime($file) >= $ttl) return null;
    $j = json_decode((string)file_get_contents($file), true);
    return is_array($j) ? $j : null;
}
function writeCache($file, $data) {
    file_put_contents($file, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/* ---------- Image proxy (sirf MangaDex) ---------- */
if (q('img') !== '') {
    $url = (string)base64_decode(strtr(q('img'), '-_', '+/'));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if (parse_url($url, PHP_URL_SCHEME) !== 'https' ||
        !preg_match('/(^|\.)(mangadex\.network|mangadex\.org)$/', $host)) {
        http_response_code(400); exit;
    }
    $r = httpGet($url, false); // redirect follow nahi (SSRF se bachav)
    if ($r['code'] === 200 && $r['body'] && preg_match('#^image/(jpeg|png|webp|gif|avif)#i', $r['type'])) {
        header('Content-Type: ' . $r['type']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=86400');
        echo $r['body'];
    } else {
        http_response_code(404);
    }
    exit;
}
function proxyUrl($u) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $self = ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $_SERVER['SCRIPT_NAME'];
    return $self . '?img=' . rtrim(strtr(base64_encode($u), '+/', '-_'), '=');
}

/* ---------- Manga list: source ka har page alag cache ---------- */
function getSourcePage($p) {
    global $cacheDir;
    $file = "$cacheDir/list/$p.json";
    if ($c = readCache($file, 86400)) return $c;

    usleep(300000); // source server par halka load
    $j = fetchJson(BASE . '/api/manga?page=' . $p);
    if (!isset($j['data']['Page']['media'])) {
        return readCache($file, PHP_INT_MAX); // fail ho to purana cache
    }
    $items = [];
    foreach ($j['data']['Page']['media'] as $m) {
        $id = safeId((string)($m['id'] ?? ''));
        $cover = $m['coverImage']['large'] ?? $m['coverImage']['extraLarge'] ?? $m['coverImage']['medium'] ?? '';
        if ($id === '' || !$cover) continue;
        $item = [
            'id'       => $id,
            'title'    => $m['title']['english'] ?? $m['title']['romaji'] ?? $m['title']['native'] ?? 'Unknown',
            'cover'    => $cover,
            'chapters' => $m['chapters'] ?? null,
            'status'   => $m['status'] ?? '',
        ];
        $items[] = $item;
        writeCache("$cacheDir/meta/$id.json", $item);
    }
    $data = ['items' => $items, 'next' => !empty($j['data']['Page']['pageInfo']['hasNextPage'])];
    writeCache($file, $data);
    return $data;
}

function getBatch($offset) {
    $all = []; $next = true; $error = false;
    for ($p = 1; $next && count($all) < $offset + PER_BATCH; $p++) {
        $page = getSourcePage($p);
        if ($page === null) { $error = true; break; }
        foreach ($page['items'] as $it) $all[$it['id']] = $it;
        $next = $page['next'] && !empty($page['items']);
    }
    $items = array_slice(array_values($all), $offset, PER_BATCH);
    return [
        'items'   => $items,
        'offset'  => $offset + count($items),
        'hasMore' => $error || $next || count($all) > $offset + PER_BATCH,
        'error'   => $error && !$items,
    ];
}

if (isset($_GET['list'])) {
    header('Content-Type: application/json');
    echo json_encode(getBatch(max(0, min(20000, (int)q('list')))));
    exit;
}

/* ---------- Chapters ---------- */
function getChapters($id) {
    global $cacheDir;
    $file = "$cacheDir/chapters/$id.json";

    $j = fetchJson(BASE . "/api/manga/$id/chapters", 10);
    $list = $j['chapters'] ?? null;
    if (empty($list)) {
        $d = fetchJson(BASE . "/api/manga/$id", 10);
        $list = $d['chapters'] ?? $d['data']['chapters'] ?? [];
    }
    $clean = [];
    foreach (is_array($list) ? $list : [] as $c) {
        if (empty($c['id'])) continue;
        $clean[] = [
            'id'     => (string)$c['id'],
            'number' => (string)($c['chapter'] ?? $c['number'] ?? ''),
            'title'  => (string)($c['title'] ?? ''),
        ];
    }
    if ($clean) writeCache($file, $clean);
    return $clean ?: (readCache($file, PHP_INT_MAX) ?: []);
}

// Cache turant do (purana bhi); naya data alag request me aata hai
if (safeId(q('chapters')) !== '') {
    $cid = safeId(q('chapters'));
    $file = "$cacheDir/chapters/$cid.json";
    $old = isset($_GET['refresh']) ? null : readCache($file, PHP_INT_MAX);
    header('Content-Type: application/json');
    echo json_encode([
        'list'  => $old ?: getChapters($cid),
        'stale' => $old && time() - filemtime($file) > 21600,
    ]);
    exit;
}

/* ---------- Reader pages ---------- */
function getPages($chapterId) {
    global $cacheDir;
    $file = "$cacheDir/chapters/pages_$chapterId.json";
    if ($c = readCache($file, 600)) return $c;
    $j = fetchJson('https://api.mangadex.org/at-home/server/' . $chapterId);
    if (!isset($j['baseUrl'], $j['chapter']['hash'], $j['chapter']['data'])) return [];
    $base = $j['baseUrl']; $hash = $j['chapter']['hash'];
    $saver = $j['chapter']['dataSaver'] ?? [];
    $pages = [];
    foreach ($j['chapter']['data'] as $i => $f) {
        $pages[] = [
            'normal' => proxyUrl("$base/data/$hash/$f"),
            'saver'  => isset($saver[$i]) ? proxyUrl("$base/data-saver/$hash/{$saver[$i]}") : '',
        ];
    }
    if ($pages) writeCache($file, $pages);
    return $pages;
}

/* ---------- API routes ---------- */
function out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($id = safeId(q('manga'))) !== '') {
    $m = readCache("$cacheDir/meta/$id.json", PHP_INT_MAX);
    $m ? out($m) : out(['error' => 'Manga nahi mila'], 404);
}
if (($chId = safeId(q('pages'))) !== '') {
    $pages = getPages($chId);
    $pages ? out(['pages' => $pages]) : out(['error' => 'Pages nahi mile'], 502);
}
out(['endpoints' => ['?list=0', '?manga=ID', '?chapters=ID', '?pages=CHAPTER_ID']]);
