<?php
/**
 * AnimeVillage Manga Reader — Pure JSON API
 * No cache folder, no UI, CORS enabled, Cover Proxy + Reader Fallback
 *
 * Endpoints (GET):
 *   ?list=<offset>            → Manga list batch (25 items)
 *   ?manga=<id>               → Single manga detail
 *   ?chapters=<id>            → Chapter list for a manga
 *   ?pages=<chapterId>&manga=<id> → Page image URLs for a chapter
 *   ?img=<base64url>          → Image proxy (MangaDex / AniList / AnimeVillage)
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');
set_time_limit(90);

const BASE = 'https://www.animevillage.org';
const UA = 'Mozilla/5.0 (Linux; Android 13; Mobile) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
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

function httpGet(string $url, bool $follow = true, array $headers = []): array {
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
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_SSL_VERIFYPEER => false,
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

function fetchJson(string $url, array $headers = []): ?array {
    $r = httpGet($url, true, $headers);
    if ($r['code'] < 200 || $r['code'] >= 300 || !$r['body']) return null;
    $j = json_decode($r['body'], true);
    return is_array($j) ? $j : null;
}

function proxyUrl(string $u): string {
    return '?img=' . rtrim(strtr(base64_encode($u), '+/', '-_'), '=');
}

function normalizeUrl(string $u): string {
    $u = trim($u);
    if ($u === '') return '';
    if (substr($u, 0, 2) === '//') return 'https:' . $u;
    if ($u[0] === '/') return BASE . $u;
    return $u;
}

/* ---------- Image proxy (MangaDex + AniList + AnimeVillage) ---------- */
if (q('img') !== '') {
    $raw = q('img');
    $pad = strlen($raw) % 4;
    if ($pad) $raw .= str_repeat('=', 4 - $pad);
    $url = (string)base64_decode(strtr($raw, '-_', '+/'));
    $url = normalizeUrl($url);

    $scheme = parse_url($url, PHP_URL_SCHEME);
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));

    $allowed =
        preg_match('/(^|\.)(mangadex\.network|mangadex\.org)$/', $host) ||
        preg_match('/(^|\.)anilist\.co$/', $host) ||
        preg_match('/(^|\.)animevillage\.org$/', $host);

    if ($scheme !== 'https' || !$allowed) {
        http_response_code(400);
        exit;
    }

    $headers = ['Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8'];
    if (preg_match('/animevillage\.org$/', $host)) {
        $headers[] = 'Referer: https://www.animevillage.org/';
        $headers[] = 'Origin: https://www.animevillage.org';
    } elseif (preg_match('/mangadex\.(org|network)$/', $host)) {
        $headers[] = 'Referer: https://mangadex.org/';
        $headers[] = 'Origin: https://mangadex.org';
    } elseif (preg_match('/anilist\.co$/', $host)) {
        $headers[] = 'Referer: https://anilist.co/';
    }

    $r = httpGet($url, true, $headers);
    $ct = strtolower(trim(explode(';', $r['type'])[0] ?? ''));
    $body = $r['body'] ?? '';

    $isImage = preg_match('#^image/(jpeg|jpg|png|webp|gif|avif)#i', $ct) ||
               (strlen($body) > 4 && (
                   substr($body, 0, 3) === "\xFF\xD8\xFF" ||
                   substr($body, 0, 4) === "\x89PNG" ||
                   substr($body, 0, 4) === "GIF8" ||
                   (substr($body, 0, 4) === "RIFF" && substr($body, 8, 4) === "WEBP")
               ));

    if ($r['code'] >= 200 && $r['code'] < 300 && $body && $isImage) {
        if (!$ct || $ct === 'application/octet-stream' || $ct === 'binary/octet-stream') {
            $ct = 'image/jpeg';
        }
        header('Content-Type: ' . $ct);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=86400');
        echo $body;
    } else {
        http_response_code(404);
    }
    exit;
}

/* ---------- Source (AnimeVillage) ---------- */
function getSourcePage(int $p): array {
    usleep(250000);
    $j = fetchJson(BASE . '/api/manga?page=' . $p);
    if (!isset($j['data']['Page']['media']) || !is_array($j['data']['Page']['media'])) {
        return ['items' => [], 'next' => false];
    }
    $items = [];
    foreach ($j['data']['Page']['media'] as $m) {
        $id = safeId((string)($m['id'] ?? ''));
        $rawCover = $m['coverImage']['large']
                 ?? $m['coverImage']['extraLarge']
                 ?? $m['coverImage']['medium']
                 ?? $m['cover']
                 ?? '';
        $rawCover = is_string($rawCover) ? normalizeUrl($rawCover) : '';

        if ($id === '' || $rawCover === '') continue;

        $items[] = [
            'id'       => $id,
            'title'    => $m['title']['english']
                       ?? $m['title']['romaji']
                       ?? $m['title']['native']
                       ?? 'Unknown',
            'cover'    => proxyUrl($rawCover),
            'coverRaw' => $rawCover,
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
        if (empty($c['id']) && empty($c['chapterId'])) continue;
        $cid = (string)($c['id'] ?? $c['chapterId'] ?? '');
        $mdId = (string)($c['mdId'] ?? $c['mangaDexId'] ?? $c['uuid'] ?? '');
        if ($mdId === '' && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $cid)) {
            $mdId = $cid;
        }
        $clean[] = [
            'id'     => $cid,
            'mdId'   => $mdId,
            'number' => (string)($c['chapter'] ?? $c['number'] ?? ''),
            'title'  => (string)($c['title'] ?? ''),
        ];
    }
    return $clean;
}

function getPages(string $chapterId, string $mangaId = ''): array {
    $mdHeaders = [
        'Accept: application/json',
        'Referer: https://mangadex.org/',
        'Origin: https://mangadex.org',
    ];

    // 1. Backend MangaDex at-home try
    $j = fetchJson('https://api.mangadex.org/at-home/server/' . rawurlencode($chapterId), $mdHeaders);
    if (isset($j['baseUrl'], $j['chapter']['hash'], $j['chapter']['data']) && is_array($j['chapter']['data'])) {
        $base  = $j['baseUrl'];
        $hash  = $j['chapter']['hash'];
        $saver = $j['chapter']['dataSaver'] ?? [];
        $pages = [];
        foreach ($j['chapter']['data'] as $i => $f) {
            $normalUrl = "$base/data/$hash/$f";
            $saverUrl  = isset($saver[$i]) ? "$base/data-saver/$hash/{$saver[$i]}" : '';
            $pages[] = [
                'normal'      => proxyUrl($normalUrl),
                'saver'       => $saverUrl ? proxyUrl($saverUrl) : '',
                'normalRaw'   => $normalUrl,
                'saverRaw'    => $saverUrl,
            ];
        }
        return ['pages' => $pages, 'clientFallback' => null];
    }

    // 2. Try AnimeVillage own chapter endpoints (fallback)
    $candidates = [
        BASE . "/api/chapter/$chapterId",
        BASE . "/api/manga/$mangaId/chapter/$chapterId",
        BASE . "/api/manga/$mangaId/chapters/$chapterId",
        BASE . "/api/chapter/$chapterId/pages",
    ];
    foreach ($candidates as $url) {
        $av = fetchJson($url);
        if (!is_array($av)) continue;
        $arr = $av['pages'] ?? $av['images'] ?? $av['data']['pages'] ?? $av['chapter']['pages'] ?? null;
        if (is_array($arr) && count($arr)) {
            $pages = [];
            foreach ($arr as $p) {
                $u = is_string($p) ? $p : ($p['url'] ?? $p['src'] ?? $p['image'] ?? '');
                $u = normalizeUrl($u);
                if ($u === '') continue;
                $pages[] = [
                    'normal' => proxyUrl($u),
                    'saver'  => '',
                    'normalRaw' => $u,
                    'saverRaw'  => '',
                ];
            }
            if ($pages) return ['pages' => $pages, 'clientFallback' => null];
        }
    }

    // 3. Tell frontend to fetch MangaDex directly from user's browser (residential IP)
    return [
        'pages' => [],
        'clientFallback' => [
            'type' => 'mangadex',
            'chapterId' => $chapterId,
        ],
    ];
}

/* ---------- Router ---------- */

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

if (q('chapters') !== '') {
    $id = safeId(q('chapters'));
    if ($id === '') jsonErr('Invalid manga id', 400);
    $chapters = getChapters($id);
    jsonOut(['ok' => true, 'id' => $id, 'chapters' => $chapters, 'count' => count($chapters)]);
}

if (q('pages') !== '') {
    $chId = safeId(q('pages'));
    $mId  = safeId(q('manga'));
    if ($chId === '') jsonErr('Invalid chapter id', 400);
    $res = getPages($chId, $mId);
    jsonOut([
        'ok'             => true,
        'chapter'        => $chId,
        'pages'          => $res['pages'],
        'clientFallback' => $res['clientFallback'],
        'count'          => count($res['pages']),
    ]);
}

if (q('manga') !== '') {
    $id = safeId(q('manga'));
    if ($id === '') jsonErr('Invalid manga id', 400);
    $d = fetchJson(BASE . "/api/manga/$id");
    if (!is_array($d)) jsonErr('Manga not found', 404);
    $m = $d['manga'] ?? $d['data'] ?? $d;
    $rawCover = $m['coverImage']['large']
             ?? $m['coverImage']['extraLarge']
             ?? $m['coverImage']['medium']
             ?? $m['cover'] ?? '';
    $rawCover = is_string($rawCover) ? normalizeUrl($rawCover) : '';
    jsonOut([
        'ok'   => true,
        'manga' => [
            'id'       => $id,
            'title'    => $m['title']['english']
                       ?? $m['title']['romaji']
                       ?? $m['title']['native']
                       ?? 'Unknown',
            'cover'    => $rawCover ? proxyUrl($rawCover) : '',
            'coverRaw' => $rawCover,
            'status'   => $m['status'] ?? '',
        ],
    ]);
}

jsonOut([
    'ok'      => true,
    'name'    => 'AnimeVillage Manga API',
    'version' => '1.1',
    'endpoints' => [
        'list'     => '?list=<offset>                → manga list batch (25)',
        'manga'    => '?manga=<id>                   → manga detail',
        'chapters' => '?chapters=<id>                → chapter list',
        'pages'    => '?pages=<chapterId>&manga=<id> → page image URLs',
        'img'      => '?img=<base64url>              → image proxy',
    ],
    'cors' => true,
]);