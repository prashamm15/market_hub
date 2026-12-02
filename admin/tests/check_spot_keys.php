<?php
/**
 * Checks the PHP port of the app's sheet parsers against the shared fixtures.
 *
 *   php admin/tests/check_spot_keys.php
 *
 * The Dart side is checked against the same files by test/spot_change_keys_test.dart.
 * Exit code 0 = both agree. See admin/api/spot_change_tracker.php for why this matters.
 */
require_once __DIR__ . '/../api/spot_change_tracker.php';

$dir = __DIR__ . '/../../test/fixtures';
$cases = [
    'Non-Ferrous' => ['spot_nonferrous', 'spot_nf_keys'],
    'Steel'       => ['spot_ferrous', 'spot_ferrous_keys'],
];

$failed = 0;
foreach ($cases as $label => [$file, $fn]) {
    $got = [];
    foreach ($fn((string)file_get_contents("$dir/$file.csv")) as $k => $_) {
        $got[spot_norm_key($k)] = true;
    }
    $got = array_keys($got);
    sort($got, SORT_STRING);

    $want = array_values(array_filter(
        array_map('trim', explode("\n", (string)file_get_contents("$dir/$file.keys.txt"))),
        fn($l) => $l !== ''
    ));
    sort($want, SORT_STRING);

    if ($got === $want) {
        echo "PASS  $label (" . count($got) . " keys)\n";
    } else {
        $failed++;
        echo "FAIL  $label\n";
        foreach (array_diff($want, $got) as $k) echo "   missing: $k\n";
        foreach (array_diff($got, $want) as $k) echo "   extra:   $k\n";
    }
}
exit($failed ? 1 : 0);
