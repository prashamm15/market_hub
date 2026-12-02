<?php
/**
 * Market Hub API - When each spot price last changed
 * GET /api/spot_changed_at.php
 * Public, read-only. Written by spot_price_monitor.php.
 *
 * Response: { "success": true, "sheets": { "non_ferrous": { "DELHI|COPPER ARMATURE": "2026-12-01T05:43:12+00:00" } } }
 * Keys are upper-cased so the app can match them without caring about case.
 */
header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$file = __DIR__ . '/spot_changed_at.json';
$cache_file = __DIR__ . '/spot_cache.json';
$sheets = [];

$stamps = [];
if (file_exists($file)) {
    $decoded = json_decode((string)file_get_contents($file), true);
    if (is_array($decoded)) $stamps = $decoded;
}

// Seed: any price the monitor already knows about but has no change time for
// (e.g. right after this feature is first deployed) is stamped with the
// moment it is first seen here. Real changes then overwrite it, written by
// spot_price_monitor.php. Without this, Non-Ferrous would show no time until
// someone next edits the sheet.
$seeded = false;
if (file_exists($cache_file)) {
    $cache = json_decode((string)file_get_contents($cache_file), true);
    if (is_array($cache)) {
        $now = gmdate('c');
        foreach ($cache as $sheet => $prices) {
            if (!is_array($prices)) continue;
            if (!isset($stamps[$sheet]) || !is_array($stamps[$sheet])) $stamps[$sheet] = [];
            foreach ($prices as $k => $_v) {
                if (!isset($stamps[$sheet][$k])) {
                    $stamps[$sheet][$k] = $now;
                    $seeded = true;
                }
            }
        }
    }
}
if ($seeded) {
    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, json_encode($stamps), LOCK_EX) !== false) {
        @rename($tmp, $file);
    }
}

if (true) {
    $decoded = $stamps;
    if (is_array($decoded)) {
        foreach ($decoded as $sheet => $prices) {
            if (!is_array($prices)) continue;
            $sheets[$sheet] = [];
            foreach ($prices as $key => $stamp) {
                $sheets[$sheet][mb_strtoupper((string)$key, 'UTF-8')] = $stamp;
            }
        }
    }
}

echo json_encode(['success' => true, 'sheets' => $sheets], JSON_UNESCAPED_UNICODE);
