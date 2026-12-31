<?php
/**
 * AnimeVillage Manga Reader — Pure JSON API
 * No cache folder, no UI, CORS enabled.
 *
 * Endpoints (GET):
 *   ?list=<offset>       → Manga list batch (25 items)
 *   ?manga=<id>          → Single manga detail
 *   ?chapters=<id>       → Chapter list for a manga
 *   ?pages=<chapterId>   → Page image URLs for a chapter
 *   ?img=<base64url>     → Image proxy (MangaDex only)
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');
set_time_limit(90);

const BASE = 'https://www.animevillage.org';
const UA = 'GgMangaReader/1.0 (+https://example.com/contact)';
const PER_BATCH = 25;

/* ---------- CORS ---------- */
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/* ---------- Helpers ---------- */
function q($k) {
    return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : '';
}
function safeId($s) {
    return preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $s) ? $s : '';
}
function jsonOut($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function jsonErr(string $msg, int $code = 400, array $extra = []): void {
    jsonOut(array_merge(['ok' => false, 'error' => $msg], $extra), $code);
}

function httpGet(string $url, bool $follow = true): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => UA,
    ]);
    $body = curl_exec($ch);
    $res = [
        'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
        'body' => $body,
    ];
    curl_close($ch);
    return $res;
}

function fetchJson(string $url): ?array {
    $r = httpGet($url);
    if ($r['code'] < 200 || $r['code'] >= 300 || !$r['body']) return null;
    $j = json_decode($r['body'], true);
    return is_array($j) ? $j : null;
}

function proxyUrl(string $u): string {
    return '?img=' . rtrim(strtr(base64_encode($u), '+/', '-_'), '=');
}

/* ---------- Image proxy (MangaDex only) ---------- */
if (q('img') !== '') {
    $url = (string)base64_decode(strtr(q('img'), '-_', '+/'));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if (parse_url($url, PHP_URL_SCHEME) !== 'https' ||
        !preg_match('/(^|\.)(mangadex\.network|mangadex\.org)$/', $host)) {
        http_response_code(400);
        exit;
    }
    $r = httpGet($url, false);
    if ($r['code'] === 200 && $r['body'] &&
        preg_match('#^image/(jpeg|png|webp|gif|avif)#i', $r['type'])) {
        header('Content-Type: ' . $r['type']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=86400');
        echo $r['body'];
    } else {
        http_response_code(404);
    }
    exit;
}

/* ---------- Source (AnimeVillage) ---------- */
function getSourcePage(int $p): array {
    usleep(300000);
    $j = fetchJson(BASE . '/api/manga?page=' . $p);
    if (!isset($j['data']['Page']['media']) || !is_array($j['data']['Page']['media'])) {
        return ['items' => [], 'next' => false];
    }
    $items = [];
    foreach ($j['data']['Page']['media'] as $m) {
        $id = safeId((string)($m['id'] ?? ''));
        $cover = $m['coverImage']['large']
              ?? $m['coverImage']['extraLarge']
              ?? $m['coverImage']['medium']
              ?? '';
        if ($id === '' || !$cover) continue;
        $items[] = [
            'id'       => $id,
            'title'    => $m['title']['english']
                       ?? $m['title']['romaji']
                       ?? $m['title']['native']
                       ?? 'Unknown',
            'cover'    => $cover,
            'chapters' => $m['chapters'] ?? null,
            'status'   => $m['status'] ?? '',
        ];
    }
    return [
        'items' => $items,
        'next'  => !empty($j['data']['Page']['pageInfo']['hasNextPage']),
    ];
}

function getBatch(int $offset): array {
    $all = [];
    $next = true;
    $error = false;
    for ($p = 1; $next && count($all) < $offset + PER_BATCH; $p++) {
        $page = getSourcePage($p);
        if (!$page['items'] && !$page['next']) { $error = true; break; }
        foreach ($page['items'] as $it) $all[$it['id']] = $it;
        $next = $page['next'] && !empty($page['items']);
    }
    $items = array_slice(array_values($all), $offset, PER_BATCH);
    return [
        'items'   => $items,
        'offset'  => $offset + count($items),
        'hasMore' => $error || $next || count($all) > $offset + PER_BATCH,
    ];
}

function getChapters(string $id): array {
    $j = fetchJson(BASE . "/api/manga/$id/chapters");
    $list = $j['chapters'] ?? null;
    if (empty($list)) {
        $d = fetchJson(BASE . "/api/manga/$id");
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

function getPages(string $chapterId): array {
    $j = fetchJson('https://api.mangadex.org/at-home/server/' . $chapterId);
    if (!isset($j['baseUrl'], $j['chapter']['hash'], $j['chapter']['data'])) return [];
    $base  = $j['baseUrl'];
    $hash  = $j['chapter']['hash'];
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

/* ---------- Router ---------- */

// Manga list batch
if (isset($_GET['list'])) {
    $offset = max(0, min(20000, (int)q('list')));
    $batch  = getBatch($offset);
    jsonOut([
        'ok'      => true,
        'items'   => $batch['items'],
        'offset'  => $batch['offset'],
        'hasMore' => $batch['hasMore'],
        'count'   => count($batch['items']),
    ]);
}

// Chapters
if (q('chapters') !== '') {
    $id = safeId(q('chapters'));
    if ($id === '') jsonErr('Invalid manga id', 400);
    $chapters = getChapters($id);
    jsonOut(['ok' => true, 'id' => $id, 'chapters' => $chapters, 'count' => count($chapters)]);
}

// Pages
if (q('pages') !== '') {
    $chId = safeId(q('pages'));
    if ($chId === '') jsonErr('Invalid chapter id', 400);
    $pages = getPages($chId);
    jsonOut(['ok' => true, 'chapter' => $chId, 'pages' => $pages, 'count' => count($pages)]);
}

// Manga detail (cover + title + status)
if (q('manga') !== '') {
    $id = safeId(q('manga'));
    if ($id === '') jsonErr('Invalid manga id', 400);
    $d = fetchJson(BASE . "/api/manga/$id");
    if (!is_array($d)) jsonErr('Manga not found', 404);
    $m = $d['manga'] ?? $d['data'] ?? $d;
    jsonOut([
        'ok'   => true,
        'manga' => [
            'id'     => $id,
            'title'  => $m['title']['english']
                     ?? $m['title']['romaji']
                     ?? $m['title']['native']
                     ?? 'Unknown',
            'cover'  => $m['coverImage']['large']
                     ?? $m['coverImage']['extraLarge']
                     ?? $m['coverImage']['medium']
                     ?? '',
            'status' => $m['status'] ?? '',
        ],
    ]);
}

// Root → API info
jsonOut([
    'ok'      => true,
    'name'    => 'AnimeVillage Manga API',
    'version' => '1.0',
    'endpoints' => [
        'list'     => '?list=<offset>          → manga list batch (25)',
        'manga'    => '?manga=<id>             → manga detail',
        'chapters' => '?chapters=<id>          → chapter list',
        'pages'    => '?pages=<chapterId>      → page image URLs',
        'img'      => '?img=<base64url>        → image proxy (MangaDex)',
    ],
    'cors' => true,
]);