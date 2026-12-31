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
        'error' => curl_error($ch),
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

/* ---------- Manga list (bina cache) ---------- */
function mangaItem($m) {
    return [
        'id'       => safeId((string)($m['id'] ?? '')),
        'title'    => $m['title']['english'] ?? $m['title']['romaji'] ?? $m['title']['native'] ?? 'Unknown',
        'cover'    => $m['coverImage']['large'] ?? $m['coverImage']['extraLarge'] ?? $m['coverImage']['medium'] ?? '',
        'chapters' => $m['chapters'] ?? null,
        'status'   => $m['status'] ?? '',
    ];
}

function getSourcePage($p) {
    $j = fetchJson(BASE . '/api/manga?page=' . $p);
    if (!isset($j['data']['Page']['media'])) return null;
    return [
        'items' => array_map('mangaItem', $j['data']['Page']['media']),
        'next'  => !empty($j['data']['Page']['pageInfo']['hasNextPage']),
    ];
}

// offset se seedha sahi source page par jao, shuru se sab fetch nahi
function getBatch($offset) {
    $fail = ['items' => [], 'offset' => $offset, 'hasMore' => true, 'error' => true];
    $first = getSourcePage(1);
    if ($first === null) return $fail;
    $size = count($first['items']);
    if (!$size) return ['items' => [], 'offset' => $offset, 'hasMore' => false, 'error' => false];

    $p = intdiv($offset, $size) + 1;
    $skip = $offset % $size;
    $all = []; $next = true;
    while ($next && count($all) < $skip + PER_BATCH) {
        $page = $p === 1 ? $first : getSourcePage($p);
        if ($page === null) {
            if (count($all) <= $skip) return $fail;
            break;
        }
        $all = array_merge($all, $page['items']);
        $next = $page['next'] && $page['items'];
        $p++;
    }
    $items = array_slice($all, $skip, PER_BATCH);
    return [
        'items'   => $items,
        'offset'  => $offset + count($items),
        'hasMore' => $next || count($all) > $skip + PER_BATCH,
        'error'   => false,
    ];
}

if (isset($_GET['list'])) {
    header('Content-Type: application/json');
    echo json_encode(getBatch(max(0, min(20000, (int)q('list')))));
    exit;
}

/* ---------- Chapters ---------- */
function getChapters($id) {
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
    return $clean;
}

if (($cid = safeId(q('chapters'))) !== '') {
    header('Content-Type: application/json');
    echo json_encode(['list' => getChapters($cid)]);
    exit;
}

/* ---------- Reader pages ---------- */
function getPages($chapterId) {
    global $mdDebug;
    $r = httpGet('https://api.mangadex.org/at-home/server/' . $chapterId);
    if ($r['code'] === 0) { sleep(1); $r = httpGet('https://api.mangadex.org/at-home/server/' . $chapterId); } // ek retry
    $j = json_decode((string)$r['body'], true);
    $mdDebug = ['curl_error' => $r['error'], 'mangadex_status' => $r['code'], 'reply' => substr(strip_tags((string)$r['body']), 0, 200)];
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
    $j = fetchJson(BASE . "/api/manga/$id", 10);
    $m = $j['data']['Media'] ?? $j['data'] ?? $j;
    isset($m['title']) ? out(mangaItem($m)) : out(['error' => 'Manga nahi mila'], 404);
}
if (($chId = safeId(q('pages'))) !== '') {
    $pages = getPages($chId);
    $pages ? out(['pages' => $pages]) : out(['error' => 'Pages nahi mile (MangaDex ' . $mdDebug['mangadex_status'] . ') ' . $mdDebug['curl_error'], 'chapter_id' => $chId] + $mdDebug, 502);
}
out(['endpoints' => ['?list=0', '?manga=ID', '?chapters=ID', '?pages=CHAPTER_ID']]);
