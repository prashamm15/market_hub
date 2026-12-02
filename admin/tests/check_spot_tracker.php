<?php
/**
 * Behaviour test for the change-time tracker (no network: the sheet download is replaced
 * by a test double and files go to a temporary folder).
 *
 *   php admin/tests/check_spot_tracker.php
 */
$tmp = sys_get_temp_dir() . '/spot_tracker_test_' . getmypid();
@mkdir($tmp, 0777, true);
define('SPOT_TRACKER_DIR', $tmp);

$fixtures = __DIR__ . '/../../test/fixtures';
$GLOBALS['CSV'] = [
    'nf' => (string)file_get_contents("$fixtures/spot_nonferrous.csv"),
    'fe' => (string)file_get_contents("$fixtures/spot_ferrous.csv"),
];

// Test double for the Google download: which sheet is asked for decides the CSV.
function spot_fetch_csv($sheetId, $gid) {
    return $GLOBALS['CSV'][$gid === '0' ? 'fe' : 'nf'];
}

require_once __DIR__ . '/../api/spot_change_tracker.php';

$fail = 0;
function check($label, $ok) {
    global $fail;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n";
    if (!$ok) $fail++;
}
function times() { return spot_tracker_read(SPOT_TRACKER_DIR . '/spot_price_times.json'); }

$KEY  = 'DELHI|COPPER|CABLE SCRAP';
$KEY2 = 'MUMBAI|GENERAL|ALUMINIUM SCRAP';

// 1. first sight
check('first refresh runs', spot_tracker_refresh(0) === true);
$t1 = times();
check('every Non-Ferrous and Steel key is stamped', count($t1['non_ferrous']) === 13 && count($t1['ferrous']) === 5);
$first = $t1['non_ferrous'][$KEY];

// 2. throttle
check('a refresh inside the minimum age is skipped', spot_tracker_refresh(60) === false);

// 3. one price changes, one item is new, one disappears
sleep(1);
$csv = $GLOBALS['CSV']['nf'];
$csv = str_replace('CABLE SCRAP,1100+,1200', 'CABLE SCRAP,1110+,1200', $csv);               // price change
$csv = str_replace('ALUMINIUM SCRAP,180', 'ALUMINIUM SCRAP,180', $csv);                      // unchanged
$csv = str_replace('PITAL BARTAN,765', 'PITAL BARTAN2,765', $csv);                           // old item gone, new one appears
$GLOBALS['CSV']['nf'] = $csv;
spot_tracker_refresh(0);
$t2 = times();
check('the changed price is re-stamped later', $t2['non_ferrous'][$KEY] > $first);
check('an unchanged price keeps its time', $t2['non_ferrous'][$KEY2] === $first);
check('a removed item is dropped', !isset($t2['non_ferrous']['DELHI|BRASS|PITAL BARTAN']));
check('a new item is stamped', isset($t2['non_ferrous']['DELHI|BRASS|PITAL BARTAN2']));

// 4. a bad download (error page / empty sheet) must change nothing
$before = times();
sleep(1);
$GLOBALS['CSV']['nf'] = "Name,Price\r\nONLY,1\r\n";
spot_tracker_refresh(0);
check('a truncated sheet does not wipe or re-stamp anything', times() === $before);

// 5. recovery after the bad download does not look like "everything changed"
$GLOBALS['CSV']['nf'] = $csv;
spot_tracker_refresh(0);
$t3 = times();
check('after recovery nothing is falsely re-stamped', $t3['non_ferrous'][$KEY] === $t2['non_ferrous'][$KEY]
    && $t3['non_ferrous'][$KEY2] === $first);

// cleanup
foreach (glob("$tmp/*") ?: [] as $f) @unlink($f);
@rmdir($tmp);
exit($fail ? 1 : 0);
