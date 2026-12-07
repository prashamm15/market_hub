<?php
/**
 * The monitor must only build its Non-Ferrous cache from the FOR APP tab.
 * Run:  php admin/tests/check_for_app_guard.php
 *
 * Pulls looks_like_for_app_sheet() and its CSV reader out of spot_price_monitor.php (running that file
 * would talk to the database and send real pushes) and checks it against the real FOR APP fixture and
 * against the shapes of the other tabs of that spreadsheet.
 */
$src = file_get_contents(__DIR__ . '/../api/spot_price_monitor.php');
foreach (['looks_like_for_app_sheet', 'str_getcsv_multiline'] as $fn) {
    if (!preg_match('/function ' . $fn . '\(.*?\r?\n\}\r?\n/s', $src, $m)) { echo "FAIL: $fn not found\n"; exit(1); }
    eval($m[0]);
}

$fails = 0;
function check($label, $ok) { global $fails; echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n"; if (!$ok) $fails++; }

// The real FOR APP tab: 43 columns, a city name above each block of three columns.
$head = array_fill(0, 43, '');
foreach ([0 => 'DELHI', 4 => 'MUMBAI', 7 => 'HYDERABAD', 10 => 'AHMEDABAD', 13 => 'PUNE', 16 => 'CHENNAI',
          19 => 'JODHPUR', 22 => 'KOLKATA', 25 => 'JAMNAGAR', 28 => 'JAGADHRI', 31 => 'MORADABAD',
          34 => 'HATHRAS', 37 => 'JALANDHAR', 40 => 'BME (BOMBAY METAL EXCHANGE)'] as $col => $name) $head[$col] = $name;
$rows = [$head];
for ($i = 0; $i < 60; $i++) { $r = array_fill(0, 43, ''); $r[0] = 'COPPER SCRAP ' . $i; $r[1] = (string)(1100 + $i) . '+'; $rows[] = $r; }
$forApp = implode("\n", array_map(function ($r) { return implode(',', $r); }, $rows));
check('the FOR APP tab is accepted', looks_like_for_app_sheet($forApp));

// A tab laid out like DELHI (the WhatsApp message tab): city only in column A, text elsewhere.
$rows = [['DELHI', 'PLUS', ', December 4, 2026', '', '', '1.6 MM: ']];
for ($i = 0; $i < 40; $i++) $rows[] = ['*COPPER* SCRAP', '', '', '1150', '1142'];
$tab = implode("\n", array_map(function ($r) { return implode(',', $r); }, $rows));
check('a DELHI-style tab is ignored', !looks_like_for_app_sheet($tab));

// A tab laid out like "Other Rate": MUMBAI in column A (would be read as Delhi without the guard).
$rows = [['MUMBAI', 'DATE', '*(05 DEC)*', '', '', '', '', 'CHENNAI', '', '', '', '', '', 'KOLKATA']];
for ($i = 0; $i < 40; $i++) $rows[] = ['COPPER ARM', '1180+', 'MUMBAI', '1165+'];
$tab = implode("\n", array_map(function ($r) { return implode(',', $r); }, $rows));
check('an Other-Rate-style tab is ignored', !looks_like_for_app_sheet($tab));

check('empty data is ignored', !looks_like_for_app_sheet(''));
check('a header-only sheet is ignored', !looks_like_for_app_sheet(strtok($forApp, "\n")));

echo $fails ? "\n$fails FAILED\n" : "\nAll passed\n";
exit($fails ? 1 : 0);
