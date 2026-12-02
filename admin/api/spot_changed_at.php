<?php
/**
 * Market Hub API - When each spot price last changed
 * GET /api/spot_changed_at.php
 * Public, read-only.
 *
 * Response: { "success": true, "sheets": { "non_ferrous": { "DELHI|COPPER|SCRAP (ARM)": "2026-12-01T05:43:12+00:00" },
 *                                          "ferrous":     { "INGOT:|MUMBAI": "..." } } }
 * Keys are upper-cased with single spaces. How they are built, and why, is explained in
 * spot_change_tracker.php.
 */
header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

require_once __DIR__ . '/spot_change_tracker.php';

// Refresh from the sheets if the last refresh is older than 20s (shared by every caller).
try {
    spot_tracker_refresh(20);
} catch (Throwable $e) {
    error_log('spot_changed_at: ' . $e->getMessage());
}

$times = spot_tracker_read(spot_tracker_dir() . '/spot_price_times.json');
$sheets = [];
foreach (['non_ferrous', 'ferrous'] as $name) {
    if (isset($times[$name]) && is_array($times[$name])) $sheets[$name] = $times[$name];
}

echo json_encode(['success' => true, 'sheets' => $sheets], JSON_UNESCAPED_UNICODE);
