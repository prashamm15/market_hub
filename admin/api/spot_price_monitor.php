<?php
/**
 * Spot Price Monitor - Cron Script
 * 
 * Polls Google Sheets for spot price changes and sends FCM push notifications.
 * 
 * Usage: Run via cron every minute:
 *   * * * * * php /path/to/spot_price_monitor.php
 * 
 * Can also be triggered via HTTP for testing:
 *   GET /api/spot_price_monitor.php?key=YOUR_CRON_SECRET
 */

// Prevent direct browser access without secret key
$is_cli = php_sapi_name() === 'cli';
require_once __DIR__ . '/../includes/cron_secret.php';
if (!$is_cli) {
    $cron_key = isset($_REQUEST['key']) ? $_REQUEST['key'] : '';
    if (!cron_secret_matches($cron_key)) {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
}

define('ADMIN_PANEL', true);

// Manually set headers because config.php skips them when ADMIN_PANEL is defined
if (php_sapi_name() !== 'cli') {
    header('Access-Control-Allow-Origin: *');
    header('Content-Type: application/json; charset=utf-8');
}

require_once __DIR__ . '/config.php';

// ─── Configuration ───────────────────────────────────────────────
$CACHE_FILE = __DIR__ . '/spot_cache.json';
$LOG_FILE = __DIR__ . '/spot_monitor.log';

// Google Sheet IDs (same as in Flutter app)
$SHEETS_TO_MONITOR = [
    'non_ferrous' => [
        'id'    => '1VrCzC-sDcri5hO_TWfpHGx3ua7iaScLAtf-CFwQYBsI',
        'gid'   => '365100361',
        'label' => 'Non-Ferrous',
        'type'  => 'non_ferrous'
    ],
    'ferrous' => [
        'id'    => '1MGL9LrQn0M3WiHZYWnuGNukgqglezk3zWkzak2OXwg4',
        'gid'   => '0',
        'label' => 'Steel',
        'type'  => 'key_value'
    ],
    'minor' => [
        'id'    => '1sOs1Hp8aPf6VjpAg9vhpY_kjxgOAgtx0ue9HbDgmvmM',
        'gid'   => '1353908069',
        'label' => 'Minor and Ferro',
        'type'  => 'key_value'
    ],
    'app_tab' => [
        'id'    => '1sOs1Hp8aPf6VjpAg9vhpY_kjxgOAgtx0ue9HbDgmvmM',
        'gid'   => '914913757',
        'label' => 'App Update',
        'type'  => 'app_unified'
    ],
];

// ─── Ensure notifications table exists ───────────────────────────
ensure_notifications_table();

// ─── Main Logic ──────────────────────────────────────────────────
$log_func = function($msg) use ($is_cli, $LOG_FILE) {
    $timestamp = date('Y-m-d H:i:s');
    $line = "[$timestamp] $msg";
    if ($is_cli) {
        echo $line . "\n";
    }
    // Always write to log file for server-side debugging
    @file_put_contents($LOG_FILE, $line . "\n", FILE_APPEND | LOCK_EX);
};

$log_func("Spot Price Monitor: Starting check...");

// Serialise the read-diff-write of the cache. Several webhooks fire for one sheet edit; without this
// they all read the same old cache and each sends the same notification.
$LOCK_FILE = __DIR__ . '/spot_monitor.lock';
$lock_fh = @fopen($LOCK_FILE, 'c');
if ($lock_fh) { @flock($lock_fh, LOCK_EX); }

// Load previous cache
$cache = [];
if (file_exists($CACHE_FILE)) {
    $raw = file_get_contents($CACHE_FILE);
    if ($raw !== false) {
        $cache = json_decode($raw, true);
        if (!is_array($cache)) $cache = [];
    }
}

$all_changes = [];
$new_cache = $cache; // Default to old cache

// INSTANT PUSH LOGIC (Google Apps Script)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['csv_data'], $_POST['sheet_type'])) {
    $log_func("Webhook triggered via direct POST push...");
    $sheet_type = $_POST['sheet_type'];
    $csv_data = trim($_POST['csv_data']);
    // The Non-Ferrous cache must only ever be built from the FOR APP tab. Edits on the other tabs of that
    // spreadsheet used to arrive here too and were parsed with the FOR APP column layout.
    if ($sheet_type === 'non_ferrous' && !looks_like_for_app_sheet($csv_data)) {
        $log_func("  Ignored: this data is not the FOR APP tab (an edit on another tab). Cache and notifications untouched.");
        if (!$is_cli) {
            echo json_encode(['success' => true, 'ignored' => 'not_for_app_sheet']);
        }
        exit;
    }
    // filter_city: when set, only report changes for that city.
    // Prevents formula-cascaded changes in other cities from appearing in notifications
    // (e.g. editing Delhi shouldn't also notify Chennai if Chennai has Delhi-linked formulas).
    $filter_city = !empty($_POST['filter_city']) ? strtoupper(trim($_POST['filter_city'])) : null;
    $sheet_key = '';
    $sheet_label = '';

    foreach ($SHEETS_TO_MONITOR as $key => $config) {
        if ($config['type'] === $sheet_type) {
            $sheet_key = $key;
            $sheet_label = $config['label'];
            break;
        }
    }

    if ($sheet_key) {
        $current_prices = parse_csv_prices($csv_data, $sheet_type);
        $log_func("  Parsed " . count($current_prices) . " price entries from POST.");

        $old_prices = isset($cache[$sheet_key]) ? $cache[$sheet_key] : [];
        $all_changes = detect_changes($old_prices, $current_prices, $sheet_label);

        // Filter to only the edited city for non_ferrous sheets.
        // This isolates the edit to the city the user actually touched,
        // ignoring formula-driven changes in other cities.
        if (!empty($filter_city) && $sheet_type === 'non_ferrous' && !empty($all_changes)) {
            $before = count($all_changes);
            $all_changes = array_values(array_filter($all_changes, function($c) use ($filter_city) {
                return strtoupper($c['city']) === $filter_city;
            }));
            $suppressed = $before - count($all_changes);
            if ($suppressed > 0) {
                $log_func("  City filter '$filter_city': kept " . count($all_changes) . ", suppressed $suppressed from other cities.");
            }
        }

        if (!empty($all_changes)) {
            $log_func("  Found " . count($all_changes) . " price changes!");
        } else {
            $log_func("  No changes detected.");
        }

        if (count($current_prices) > 0) {
            $new_cache[$sheet_key] = $current_prices;
        }
    } else {
        $log_func("  Unknown sheet type: $sheet_type");
    }
} else {
    // FALLBACK GET / CRON LOGIC (1 pass)
    $all_changes = [];
    $new_cache = [];
    
    foreach ($SHEETS_TO_MONITOR as $key => $sheet_config) {
        // non_ferrous is managed exclusively by the Apps Script webhook (POST path).
        // The cron's direct CSV export produces a different row count than the
        // Apps Script CSV (quoted multi-line rows differ), so cron updates drop
        // Mumbai/other keys from cache, causing subsequent webhook POSTs to see
        // them as "new keys" and skip change detection entirely.
        if ($key === 'non_ferrous') {
            if (isset($cache[$key])) $new_cache[$key] = $cache[$key];
            $log_func("Skipping non_ferrous via GET (managed by Apps Script webhook).");
            continue;
        }

        $log_func("Checking sheet via GET/Cron: {$sheet_config['label']} ($key)");

        $csv_data = fetch_sheet_csv($sheet_config['id'], $sheet_config['gid']);
        if ($csv_data === null) {
            $log_func("  Failed to fetch $key sheet, skipping.");
            if (isset($cache[$key])) {
                $new_cache[$key] = $cache[$key];
            }
            continue;
        }
        
        $current_prices = parse_csv_prices($csv_data, $sheet_config['type']);
        $log_func("  Parsed " . count($current_prices) . " price entries.");
        
        $old_prices = isset($cache[$key]) ? $cache[$key] : [];
        $changes = detect_changes($old_prices, $current_prices, $sheet_config['label']);
        
        if (!empty($changes)) {
            $log_func("  Found " . count($changes) . " price changes!");
            $all_changes = array_merge($all_changes, $changes);
        } else {
            $log_func("  No changes detected.");
        }
        
        if (count($current_prices) === 0 && count($old_prices) > 0) {
            $new_cache[$key] = $old_prices;
        } else {
            $new_cache[$key] = $current_prices;
        }
    }
}

// Record when each price last changed (served to the app by spot_changed_at.php).
// Isolated so a problem here can never stop the notifications below.
if (is_file(__DIR__ . '/spot_change_tracker.php')) {
    try {
        require_once __DIR__ . '/spot_change_tracker.php';
        spot_track_changes($cache, $new_cache);
    } catch (Throwable $e) {
        error_log('spot_change_tracker: ' . $e->getMessage());
    }
}

// Save updated cache atomically
$tmp_cache = $CACHE_FILE . '.tmp';
file_put_contents($tmp_cache, json_encode($new_cache, JSON_PRETTY_PRINT));
rename($tmp_cache, $CACHE_FILE);
$log_func("Cache updated.");
if (!empty($lock_fh)) { @flock($lock_fh, LOCK_UN); @fclose($lock_fh); $lock_fh = null; }

// TEST MODE: inject fake changes to verify the new notification format
if (!$is_cli && isset($_GET['test_notify'])) {
    $test_city = strtoupper(trim($_GET['test_notify'])) ?: 'MUMBAI';
    $all_changes = [
        ['key' => "{$test_city}|Steel Sponge Scrap", 'category' => 'Steel', 'city' => $test_city, 'item' => 'Steel Sponge Scrap', 'old_price' => '34000', 'new_price' => '35000', 'direction' => 'up'],
        ['key' => "{$test_city}|Steel HMS",          'category' => 'Steel', 'city' => $test_city, 'item' => 'Steel HMS',          'old_price' => '27000', 'new_price' => '27500', 'direction' => 'up'],
        ['key' => "{$test_city}|Steel TMT 12mm",     'category' => 'Steel', 'city' => $test_city, 'item' => 'Steel TMT 12mm',     'old_price' => '51500', 'new_price' => '52000', 'direction' => 'up'],
    ];
    $log_func("TEST MODE: injecting " . count($all_changes) . " fake changes for city={$test_city}");
}

// Send notifications if there are changes
if (!empty($all_changes)) {
    $log_func("Sending notifications for " . count($all_changes) . " changes...");
    $result = send_spot_price_notification($all_changes);
    $log_func("Notification result: sent={$result['sent']}, failed={$result['failed']}");
} else {
    $log_func("No changes to notify.");
}

$log_func("Spot Price Monitor: Complete.");

if (!$is_cli) {
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'changes' => count($all_changes),
        'details' => $all_changes,
    ]);
}

// ─── Helper Functions ────────────────────────────────────────────

/**
 * True when the data has the layout of the FOR APP tab: the city names sit in row 1 at
 * columns A, E, H, K ... and BME at column AO.
 */
function looks_like_for_app_sheet($csv_data) {
    $lines = str_getcsv_multiline($csv_data);
    if (count($lines) < 20) return false;
    $row = $lines[0];
    $cell = function($i) use ($row) { return strtoupper(trim(isset($row[$i]) ? $row[$i] : '')); };
    return $cell(0) === 'DELHI' && $cell(4) === 'MUMBAI' && $cell(7) === 'HYDERABAD'
        && $cell(10) === 'AHMEDABAD' && $cell(13) === 'PUNE' && strpos($cell(40), 'BME') === 0;
}

/**
 * Fetch CSV data from a Google Sheet
 */
function fetch_sheet_csv($sheet_id, $gid) {
    $time = time();
    $url = "https://docs.google.com/spreadsheets/d/{$sheet_id}/gviz/tq?tqx=out:csv&gid={$gid}&_cb={$time}";
    
    $context = stream_context_create([
        'http' => [
            'timeout' => 15,
            'header' => "Accept: text/csv\r\n",
        ],
    ]);
    
    $data = @file_get_contents($url, false, $context);
    if ($data === false) {
        return null;
    }
    return $data;
}

/**
 * Parse CSV into a normalized price map: ["key" => "price_string"]
 */
function parse_csv_prices($csv_data, $sheet_type) {
    $prices = [];
    $lines = str_getcsv_multiline($csv_data);
    
    if (count($lines) < 2) return $prices;
    
    $headers = $lines[0];
    
    switch ($sheet_type) {
        case 'non_ferrous':
            // Column mapping for cities on the FOR APP sheet
            $city_configs = [
                'DELHI' => [0, 1], 'MUMBAI' => [4, 5], 'HYDERABAD' => [7, 8],
                'AHMEDABAD' => [10, 11], 'PUNE' => [13, 14], 'CHENNAI' => [16, 17],
                'JODHPUR' => [19, 20], 'KOLKATA' => [22, 23], 'JAMNAGAR' => [25, 26],
                'JAGADHRI' => [28, 29], 'MORADABAD' => [31, 32], 'HATHRAS' => [34, 35],
                'JALANDHAR' => [37, 38], 'BME' => [40, 41]
            ];
            
            // Known metal subsection headers
            $known_metal_headers = ['COPPER', 'BRASS', 'ALUMINIUM', 'GUN METAL', 'ZINC', 'STEEL', 'NICKEL', 'TIN', 'LEAD', 'NICKEL CATHODE', 'BME MINOR METAL', 'MUMBAI MINOR METAL & FERRO'];
            
            // State tracking for each city's current subsection
            $current_categories = [];
            foreach ($city_configs as $city => $cols) {
                $current_categories[$city] = 'General';
            }

            // Start scanning downwards from row 1 (row 0 is just city headers)
            for ($i = 1; $i < count($lines); $i++) {
                $row = $lines[$i];
                if (empty($row) || count($row) === 0) continue;

                foreach ($city_configs as $city => $cols) {
                    $name_col = $cols[0];
                    $price1_col = $cols[1];
                    
                    if ($name_col < count($row)) {
                        $rawName = trim(isset($row[$name_col]) ? $row[$name_col] : '');
                        if (empty($rawName)) continue;
                        
                        $rawPrice = isset($row[$price1_col]) ? trim($row[$price1_col]) : '';
                        $price = parse_price_number($rawPrice);
                        
                        $cleanName = clean_section_name($rawName);
                        $upperName = strtoupper($cleanName);
                        
                        // Check if this row acts as a subsection header for this city
                        if (in_array($upperName, $known_metal_headers) && ($price === null || $price === 0)) {
                            $current_categories[$city] = ucwords(strtolower($cleanName));
                        } else if ($price !== null && $price > 0) {
                            // Valid price row
                            $subtype = $cleanName;
                            $cat = $current_categories[$city];
                            $prices["{$city}|{$cat} {$subtype}"] = $rawPrice;
                        }
                    }
                }
            }
            break;
            
        case 'key_value':
            for ($i = 1; $i < count($lines); $i++) {
                $row = $lines[$i];
                if (empty($row) || count($row) === 0) continue;
                
                $first_cell = trim(isset($row[0]) ? $row[0] : '');
                if (empty($first_cell)) continue;
                
                for ($col = 1; $col < count($row) && $col < count($headers); $col++) {
                    $price_val = trim(isset($row[$col]) ? $row[$col] : '');
                    if (!empty($price_val) && is_numeric_price($price_val)) {
                        $header = trim(isset($headers[$col]) ? $headers[$col] : "Col$col");
                        $key = "{$first_cell}|{$header}";
                        $prices[$key] = $price_val;
                    }
                }
            }
            break;

        case 'forex':
            // GID 0 in 1sOs... sheet
            // Rows are generally stable. We'll look for SBI and RBI rows.
            foreach ($lines as $row) {
                if (count($row) < 5) continue;
                $first = strtoupper(trim($row[0]));
                if (strpos($first, 'SBI') !== false) {
                    $prices['Forex|SBI USD'] = $row[1];
                    $prices['Forex|SBI EUR'] = $row[2];
                    $prices['Forex|SBI GBP'] = $row[3];
                    $prices['Forex|SBI JPY'] = $row[4];
                } else if (strpos($first, 'RBI') !== false) {
                    $prices['Forex|RBI USD'] = $row[1];
                    $prices['Forex|RBI GBP'] = $row[2];
                    $prices['Forex|RBI EUR'] = $row[3];
                    $prices['Forex|RBI JPY'] = $row[4];
                }
            }
            break;

        case 'app_unified':
            // GID 914913757 in 1sOs... sheet
            // This tab contains Warehouse (A-E), Settlement (N-S), and RBI/SBI (U-X)
            for ($i = 0; $i < count($lines); $i++) {
                $row = $lines[$i];
                if (empty($row)) continue;

                // 1. Warehouse section (Left side, Columns A-G)
                if (count($row) >= 5) {
                    $symbol = strtoupper(trim($row[0])); // Col A
                    if (in_array($symbol, ['COPPER', 'ALUMINIUM', 'ZINC', 'NICKEL', 'LEAD', 'TIN', 'AL. ALLOY', 'NASAAC', 'COBALT', 'CU', 'AL', 'ZN', 'PB', 'NI', 'SN', 'AA'])) {
                        $prices["Warehouse|{$symbol} MT"] = trim($row[1]);     // Col B
                        $prices["Warehouse|{$symbol} Change"] = trim($row[4]); // Col E
                    }
                }

                // 2. Settlement section (Middle-Right, Columns O-R / 14-17)
                if (count($row) >= 16) {
                    $metal = strtoupper(trim($row[14])); // Col O
                    if (in_array($metal, ['COPPER', 'TIN', 'LEAD', 'ZINC', 'ALUMINIUM', 'NICKEL', 'AL. ALLOY', 'NASAAC', 'COBALT'])) {
                        $prices["Settlement|{$metal} Ask"] = trim($row[16]); // Col Q (Ask)
                        $prices["Settlement|{$metal} 3M"] = trim($row[17]);  // Col R
                    }
                }

                // 3. Forex section (Far Right, Columns U-X / 20-23)
                // Layout: Row i: "SBI", Row i+1: "USD/INR"..., Row i+2: Prces
                if (count($row) >= 21) {
                    $label = strtoupper(trim($row[20])); // Col U
                    if ($label === 'SBI' && isset($lines[$i+2]) && count($lines[$i+2]) >= 21) {
                        $p_row = $lines[$i+2];
                        $prices['Forex|SBI USD'] = trim($p_row[20]); // Col U
                        $prices['Forex|SBI EUR'] = trim($p_row[21]); // Col V
                        $prices['Forex|SBI GBP'] = trim($p_row[22]); // Col W
                        $prices['Forex|SBI JPY'] = trim($p_row[23]); // Col X
                    } else if ($label === 'RBI' && isset($lines[$i+2]) && count($lines[$i+2]) >= 21) {
                        $p_row = $lines[$i+2];
                        $prices['Forex|RBI USD'] = trim($p_row[20]); // Col U
                        $prices['Forex|RBI GBP'] = trim($p_row[21]); // Col V
                        $prices['Forex|RBI EUR'] = trim($p_row[22]); // Col W
                        $prices['Forex|RBI JPY'] = trim($p_row[23]); // Col X
                    }
                }
            }
            break;
    }
    
    return $prices;
}

/**
 * Parse CSV respecting quoted fields with newlines
 */
function str_getcsv_multiline($csv_string) {
    $rows = [];
    $current_row = [];
    $current_cell = '';
    $in_quotes = false;
    
    $data = str_replace(["\r\n", "\r"], "\n", $csv_string);
    $len = strlen($data);
    
    for ($i = 0; $i < $len; $i++) {
        $char = $data[$i];
        
        if ($char === '"') {
            if ($in_quotes && $i + 1 < $len && $data[$i + 1] === '"') {
                $current_cell .= '"';
                $i++;
            } else {
                $in_quotes = !$in_quotes;
            }
        } elseif ($char === ',' && !$in_quotes) {
            $current_row[] = trim($current_cell);
            $current_cell = '';
        } elseif ($char === "\n" && !$in_quotes) {
            $current_row[] = trim($current_cell);
            $current_cell = '';
            // Check if row has any non-empty cells
            $has_content = false;
            foreach ($current_row as $c) {
                if ($c !== '') { $has_content = true; break; }
            }
            if ($has_content) {
                $rows[] = $current_row;
            }
            $current_row = [];
        } else {
            $current_cell .= $char;
        }
    }
    
    // Last row
    if (!empty($current_cell) || !empty($current_row)) {
        $current_row[] = trim($current_cell);
        $has_content = false;
        foreach ($current_row as $c) {
            if ($c !== '') { $has_content = true; break; }
        }
        if ($has_content) {
            $rows[] = $current_row;
        }
    }
    
    return $rows;
}

/**
 * Detect changes between old and new price maps
 */
function detect_changes($old_prices, $new_prices, $category_label) {
    $changes = [];
    $new_keys = 0;
    $same_val = 0;
    $sample_new_key = '';
    $sample_old_key = '';

    foreach ($new_prices as $key => $new_val) {
        $old_val = isset($old_prices[$key]) ? $old_prices[$key] : null;

        if ($old_val === null) {
            $new_keys++;
            if ($sample_new_key === '') $sample_new_key = $key;
            continue;
        }

        // Only notify if price existed before AND changed (not first-time load)
        if ($old_val !== $new_val) {
            $old_num = parse_price_number($old_val);
            $new_num = parse_price_number($new_val);

            // Round to 2 decimal places to avoid noise
            if ($old_num !== null && $new_num !== null && round($old_num, 2) !== round($new_num, 2)) {
                $parts = explode('|', $key);
                $city = isset($parts[0]) ? $parts[0] : '';

                // --- CATEGORY OVERRIDE ---
                // If it's a unified tab, the initial category might be generic (like 'LME Futures')
                // We override it based on the key prefix (Settlement, Warehouse, Forex)
                $override_label = $category_label;
                if ($city === 'Settlement') $override_label = 'LME Settlement';
                if ($city === 'Warehouse') $override_label = 'LME Warehouse';
                if ($city === 'Forex') $override_label = 'Forex';

                $changes[] = [
                    'key'       => $key,
                    'category'  => $override_label,
                    'city'      => $city,
                    'item'      => implode(' ', array_slice($parts, 1)),
                    'old_price' => $old_val,
                    'new_price' => $new_val,
                    'direction' => $new_num > $old_num ? 'up' : 'down',
                ];
            } else {
                $same_val++;
            }
        } else {
            $same_val++;
        }
    }

    // Log diagnostics when no changes found — helps debug key/format mismatches
    if (empty($changes)) {
        $total_new = count($new_prices);
        $total_old = count($old_prices);
        // Sample a key from old_prices that is NOT in new_prices
        foreach ($old_prices as $k => $v) {
            if (!isset($new_prices[$k])) { $sample_old_key = $k; break; }
        }
        error_log("[detect_changes] $category_label: new=$total_new old=$total_old new_keys=$new_keys same=$same_val" .
            ($sample_new_key ? " | sample_new_key=$sample_new_key" : '') .
            ($sample_old_key ? " | sample_old_key_not_in_new=$sample_old_key" : ''));
    }

    return $changes;
}

/**
 * Send change notification to all users
 */
function send_spot_price_notification($changes) {
    if (empty($changes)) return ['sent' => 0, 'failed' => 0];
    
    // Group changes by category (Non-Ferrous, Steel, Forex, etc.)
    $by_category = [];
    foreach ($changes as $change) {
        $cat = $change['category'];
        if (!isset($by_category[$cat])) $by_category[$cat] = [];
        $by_category[$cat][] = $change;
    }
    
    $results = ['sent' => 0, 'failed' => 0];

    // Group by category, then by city — one notification per (category, city) pair.
    // Body lists only the distinct item names that changed, ending with "Prices Updated".
    // No prices or arrows — matches competitor style (e.g. "Sponge Scrap HMS Old Scrap TMT 12mm Prices Updated").
    foreach ($by_category as $cat_label => $cat_changes) {
        $by_city = [];
        foreach ($cat_changes as $c) {
            $city = $c['city'] ? $c['city'] : 'Market';
            if (!isset($by_city[$city])) $by_city[$city] = [];
            $by_city[$city][] = $c;
        }

        foreach ($by_city as $city => $city_changes) {
            // Build deduped list of clean item names for this city/category
            $items = [];
            foreach ($city_changes as $ch) {
                $item_display = trim(str_replace($city, '', $ch['item']));
                // Strip leading category prefix (e.g. "General Sponge Scrap" -> "Sponge Scrap")
                $item_display = preg_replace('/^(General|Copper|Brass|Aluminium|Gun Metal|Zinc|Steel|Nickel|Tin|Lead|Nickel Cathode)\s+/i', '', $item_display);
                $item_display = trim($item_display);
                if ($item_display === '') continue;
                if (!in_array($item_display, $items, true)) {
                    $items[] = $item_display;
                }
            }
            if (empty($items)) continue;

            // Title: "{City} Price Update" for city-based, "{Category} Update" otherwise
            $is_city_based = !in_array($city, ['Market', 'Forex', 'Settlement', 'Warehouse'], true);
            if ($is_city_based) {
                $title = ucwords(strtolower($city)) . ' Price Update';
            } else if ($city === 'Forex') {
                $title = 'Forex Update';
            } else if ($city === 'Settlement') {
                $title = 'LME Settlement Update';
            } else if ($city === 'Warehouse') {
                $title = 'LME Warehouse Update';
            } else {
                $title = $cat_label . ' Update';
            }

            // Body: cap items at 8 to keep it readable
            $shown = array_slice($items, 0, 8);
            $more = count($items) - count($shown);
            $body = implode(' ', $shown) . ' Prices Updated';
            if ($more > 0) {
                $body = implode(' ', $shown) . " +{$more} more Prices Updated";
            }
            if (strlen($body) > 180) {
                $body = substr($body, 0, 177) . '...';
            }

            // FCM data payload for deep-linking
            $first_change = $city_changes[0];
            $type = 'price_alert';
            if ($cat_label === 'Forex') $type = 'forex_update';
            if ($cat_label === 'LME Futures') $type = 'futures_update';
            if ($cat_label === 'LME Settlement') $type = 'settlement_update';

            $data = [
                'type'         => $type,
                'category'     => $cat_label,
                'city'         => $first_change['city'],
                'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
            ];

            // Store in DB
            try {
                $changes_json = json_encode($city_changes);
                db_insert(
                    "INSERT INTO notifications (type, title, message, data) VALUES (?, ?, ?, ?)",
                    'ssss',
                    [$type, $title, $body, $changes_json]
                );
            } catch (Exception $e) {
                error_log("Failed to store notification: " . $e->getMessage());
            }

            // Send push to all
            $res = send_push_to_all($title, $body, $data);
            $results['sent'] += $res['sent'];
            $results['failed'] += $res['failed'];
        }
    }

    return $results;
}
/**
 * Ensure the notifications table exists and has required columns
 */
function ensure_notifications_table() {
    // Create notifications table if it doesn't exist
    db_query("CREATE TABLE IF NOT EXISTS notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type VARCHAR(50) NOT NULL,
        title TEXT NOT NULL,
        message TEXT NOT NULL,
        data JSON DEFAULT NULL,
        read_status TINYINT(1) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
}

/**
 * Clean section names for better categorization
 */
function clean_section_name($name) {
    return trim(str_replace([':', '*'], '', $name));
}

/**
 * Check if a string is a numeric price
 * Handles values like "320+", "1,128+", "1208" (the '+' means "and above")
 */
function is_numeric_price($str) {
    if (empty($str)) return false;
    $clean = str_replace([',', ' ', '+'], '', $str);
    return is_numeric($clean);
}

/**
 * Parse price string to float
 * Handles values like "320+", "1,128+", "1208"
 */
function parse_price_number($str) {
    if (empty($str)) return null;
    $clean = str_replace([',', ' ', '+'], '', $str);
    if (is_numeric($clean)) return floatval($clean);
    return null;
}

?>
