<?php
/**
 * Market Hub API - Market data page proxy (fallback for the app)
 * GET /api/market_proxy.php?exchange=LME
 *
 * The app normally reads quote.fx678.com straight from the phone. Some phones
 * and networks cannot reach it, so the app falls back to this endpoint, which
 * fetches the same public page from the server and hands it back unchanged.
 *
 * Only the fixed list of exchange pages below can be requested (no arbitrary
 * URLs), and each page is cached for a few seconds so many phones polling
 * every 15s cause at most one upstream request per exchange per cache window.
 */
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-store, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}

$allowed = ['LME', 'SHFE', 'CZCE', 'COMEX', 'WGJS', 'MAINMETAL'];
$exchange = isset($_GET['exchange']) ? strtoupper(trim($_GET['exchange'])) : '';
if (!in_array($exchange, $allowed, true)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unknown exchange';
    exit;
}

$cache_ttl = 8;
$cache_file = sys_get_temp_dir() . '/mh_market_proxy_' . $exchange . '.html';

if (is_file($cache_file) && (time() - filemtime($cache_file)) < $cache_ttl) {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Proxy-Cache: hit');
    readfile($cache_file);
    exit;
}

$url = 'https://quote.fx678.com/exchange/' . $exchange;
$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

$body = false;
if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 14,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_HTTPHEADER     => ['Accept-Language: en-US,en;q=0.5'],
        CURLOPT_ENCODING       => '',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) $body = false;
} elseif (ini_get('allow_url_fopen')) {
    $ctx = stream_context_create(['http' => ['timeout' => 14, 'header' => "User-Agent: $ua\r\nAccept-Language: en-US,en;q=0.5\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
}

if ($body === false || strlen($body) < 1000) {
    // Serve a stale copy rather than nothing; it is still the last real data.
    if (is_file($cache_file)) {
        header('Content-Type: text/html; charset=utf-8');
        header('X-Proxy-Cache: stale');
        readfile($cache_file);
        exit;
    }
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Upstream unavailable';
    exit;
}

@file_put_contents($cache_file, $body, LOCK_EX);
header('Content-Type: text/html; charset=utf-8');
header('X-Proxy-Cache: miss');
echo $body;
