<?php
/**
 * Records WHEN EACH SPOT PRICE LAST CHANGED, in the same terms the app uses.
 *
 * Why this reads the sheets itself: the Apps Script webhook sends the monitor a
 * differently shaped copy of the sheet, so keys built from it never line up with
 * the rows the app shows. This tracker therefore downloads the very same public
 * CSV export the app reads and builds its keys with a PHP port of the app's own
 * parsing rules:
 *   - Non-Ferrous: lib/data/models/market/non_ferrous_sheet_data.dart  -> "CITY|Section|Item"
 *   - Steel:       GoogleSheetsService._parseFerrousSheet               -> "CATEGORY|City"
 * test/spot_change_keys_test.dart and admin/tests/check_spot_keys.php run both
 * implementations against one shared fixture, so the two cannot drift apart silently.
 *
 * Refreshed (a) from spot_price_monitor.php on every sheet edit, through
 * spot_track_changes() (one hook line in the monitor), and (b) at most every 20s
 * when the app asks for the times (spot_changed_at.php).
 *
 * Files written next to this one:
 *   spot_price_times.json      { sheet: { KEY: "ISO time of last change" } }
 *   spot_price_snapshot.json   { sheet: { KEY: "price text" }, _meta: { at: unix } }
 */

if (!function_exists('spot_track_changes')) {

    /** Where the two JSON files and the lock live. Defaults to this folder. */
    function spot_tracker_dir() {
        return defined('SPOT_TRACKER_DIR') ? SPOT_TRACKER_DIR : __DIR__;
    }

    function spot_tracker_sheets() {
        return [
            'non_ferrous' => ['id' => '1VrCzC-sDcri5hO_TWfpHGx3ua7iaScLAtf-CFwQYBsI', 'gid' => '365100361'],
            'ferrous'     => ['id' => '1MGL9LrQn0M3WiHZYWnuGNukgqglezk3zWkzak2OXwg4', 'gid' => '0'],
        ];
    }

    // Dart's String.spot_trim() and RegExp \s treat non-breaking spaces (common in pasted sheet text)
    // as whitespace; PHP's spot_trim() does not. Use this everywhere the app would trim.
    function spot_trim($s) {
        return preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', (string)$s);
    }

    // ── Key normalisation (the app does the same before looking a key up) ────────
    function spot_norm_key($key) {
        $key = spot_trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', (string)$key));
        return mb_strtoupper($key, 'UTF-8');
    }

    // ── Helpers mirroring the Dart parsers ───────────────────────────────────────
    function spot_clean($v) {                       // _clean(): drop * and :, trim
        return spot_trim(str_replace(['*', ':'], '', (string)$v));
    }

    function spot_title_case($s) {                  // _titleCase(): per space-separated word
        if ($s === '') return $s;
        $words = explode(' ', $s);
        foreach ($words as $i => $w) {
            if ($w === '') continue;
            $words[$i] = mb_strtoupper(mb_substr($w, 0, 1, 'UTF-8'), 'UTF-8')
                       . mb_strtolower(mb_substr($w, 1, null, 'UTF-8'), 'UTF-8');
        }
        return implode(' ', $words);
    }

    /** Dart's double.tryParse(cleaned) on a string already reduced to [0-9.-]. */
    function spot_dart_parses_number($cleaned) {
        return $cleaned !== '' && preg_match('/^-?(\d+\.?\d*|\.\d+)$/', $cleaned) === 1;
    }

    /** _parsePrice() in non_ferrous_sheet_data.dart: is there a numeric price in this cell? */
    function spot_nf_has_price($val) {
        if ($val === '') return false;
        $cleaned = preg_replace('/[^0-9.\-]/', '', $val);
        return spot_dart_parses_number($cleaned);
    }

    /**
     * The csv package turns numeric-looking cells into numbers and the app then calls
     * toString(), so "007" becomes "7" and "12.50" becomes "12.5". Reproduce that so a
     * numeric item name yields the same text on both sides.
     */
    function spot_dart_cell_text($v) {
        $v = (string)$v;
        if (preg_match('/^-?\d+$/', $v)) {
            $neg = $v[0] === '-';
            $digits = ltrim($neg ? substr($v, 1) : $v, '0');
            if ($digits === '') $digits = '0';
            return ($neg && $digits !== '0' ? '-' : '') . $digits;
        }
        if (preg_match('/^-?\d*\.\d+$/', $v)) {
            $f = (float)$v;
            $s = (string)$f;
            if (strpos($s, '.') === false && strpos($s, 'E') === false) $s .= '.0';
            return $s;
        }
        return $v;
    }

    /** Rows as the csv package returns them (multi-line quoted cells supported). */
    function spot_csv_rows($csv) {
        $csv = (string)$csv;
        if (strncmp($csv, "\xEF\xBB\xBF", 3) === 0) $csv = substr($csv, 3);
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $csv);
        rewind($fh);
        $rows = [];
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            $row = [];
            foreach ($r as $cell) $row[] = spot_dart_cell_text($cell === null ? '' : $cell);
            $rows[] = $row;
        }
        fclose($fh);
        return $rows;
    }

    function spot_safe_get($row, $i) {              // _safeGet()
        return $i < count($row) ? spot_trim((string)$row[$i]) : '';
    }

    function spot_is_empty_after_col3($row) {       // _isEmptyAfterCol3()
        for ($i = 4; $i < count($row) && $i < 10; $i++) {
            if (spot_trim((string)$row[$i]) !== '') return false;
        }
        return true;
    }

    // ── Non-Ferrous: port of NonFerrousSheetData.fromCsv ─────────────────────────
    /** @return array "CITY|Section|Item" => price text (all unnormalised) */
    function spot_nf_keys($csv) {
        $rows = spot_csv_rows($csv);
        if (!$rows) return [];

        $cities = [
            ['DELHI', 0, 1, 2], ['MUMBAI', 4, 5, null], ['HYDERABAD', 7, 8, null], ['AHMEDABAD', 10, 11, null],
            ['PUNE', 13, 14, null], ['CHENNAI', 16, 17, null], ['JODHPUR', 19, 20, null], ['KOLKATA', 22, 23, null],
            ['JAMNAGAR', 25, 26, null], ['JAGADHRI', 28, 29, null], ['MORADABAD', 31, 32, null],
            ['HATHRAS', 34, 35, null], ['JALANDHAR', 37, 38, null], ['BME', 40, 41, null],
        ];
        $known = array_flip(['COPPER', 'BRASS', 'ALUMINIUM', 'GUN METAL', 'ZINC', 'STEEL', 'NICKEL', 'TIN', 'LEAD',
                             'NICKEL CATHODE', 'BME MINOR METAL', 'MUMBAI MINOR METAL & FERRO']);
        $bottomHeaders = array_flip(['BRASS', 'GUN METAL', 'LEAD', 'NICKEL CATHODE', 'ALUMINIUM', 'ZINC', 'TIN']);

        $bottomStart = count($rows);
        for ($i = 25; $i < count($rows); $i++) {
            $row = $rows[$i];
            if (count($row) > 0) {
                $first = spot_clean($row[0]);
                if (isset($bottomHeaders[mb_strtoupper($first, 'UTF-8')]) && spot_is_empty_after_col3($row)) {
                    $bottomStart = $i;
                    break;
                }
            }
        }

        $out = [];

        foreach ($cities as $cfg) {
            [$city, $nameCol, $p1Col, $p2Col] = $cfg;
            $currentHeader = 'General';
            $hasItems = false;
            $pending = [];                         // items of the current section: [name, rawText]

            $flush = function () use (&$pending, &$out, $city, &$currentHeader) {
                foreach ($pending as [$name, $text]) {
                    $out[$city . '|' . spot_title_case($currentHeader) . '|' . $name] = $text;
                }
                $pending = [];
            };

            for ($i = 1; $i < $bottomStart; $i++) {
                $row = $rows[$i];
                $rawName = spot_safe_get($row, $nameCol);
                if ($rawName === '') continue;

                $rawP1 = spot_safe_get($row, $p1Col);
                $rawP2 = $p2Col !== null ? spot_safe_get($row, $p2Col) : '';
                $has1 = spot_nf_has_price($rawP1);
                $has2 = $rawP2 !== '' && spot_nf_has_price($rawP2);

                $cleanedName = mb_strtoupper(spot_clean($rawName), 'UTF-8');
                $isHeader = isset($known[$cleanedName]) && !$has1 && !$has2;

                if ($isHeader) {
                    $flush();
                    $currentHeader = spot_clean($rawName);
                } elseif ($has1 || $has2) {
                    $pending[] = [spot_clean($rawName), $rawP1 . '|' . $rawP2];
                }
                // a name without any price is a sub-heading in the app and has no price to track
            }
            $flush();
        }

        // Delhi-only sections from the bottom of the sheet
        $section = null;
        $items = [];
        for ($i = $bottomStart; $i < count($rows); $i++) {
            $row = $rows[$i];
            $first = spot_clean(count($row) > 0 ? $row[0] : '');
            if ($first === '') continue;

            if (isset($bottomHeaders[mb_strtoupper($first, 'UTF-8')]) && spot_is_empty_after_col3($row)) {
                if ($section !== null) {
                    foreach ($items as [$n, $t]) $out['DELHI|' . $section . '|' . $n] = $t;
                }
                $section = spot_title_case($first);
                $items = [];
            } elseif ($section !== null) {
                $rawP1 = spot_safe_get($row, 1);
                $rawP2 = spot_safe_get($row, 2);
                if ($first !== '' && (spot_nf_has_price($rawP1) || spot_nf_has_price($rawP2))) {
                    $items[] = [$first, $rawP1 . '|' . $rawP2];
                }
            }
        }
        if ($section !== null) {
            foreach ($items as [$n, $t]) $out['DELHI|' . $section . '|' . $n] = $t;
        }

        return $out;
    }

    // ── Steel: port of GoogleSheetsService._parseFerrousSheet ────────────────────
    /** The app's own CSV reader for this sheet (_parseCsvToSheetData): empty rows are dropped. */
    function spot_ferrous_rows($csv) {
        $data = str_replace(["\r\n", "\r"], "\n", (string)$csv);
        $rows = [];
        $row = [];
        $cell = '';
        $inQuotes = false;
        $n = strlen($data);
        for ($i = 0; $i < $n; $i++) {
            $c = $data[$i];
            if ($c === '"') {
                if ($inQuotes && $i + 1 < $n && $data[$i + 1] === '"') { $cell .= '"'; $i++; }
                else $inQuotes = !$inQuotes;
            } elseif ($c === ',' && !$inQuotes) {
                $row[] = spot_trim($cell); $cell = '';
            } elseif ($c === "\n" && !$inQuotes) {
                $row[] = spot_trim($cell);
                if (count(array_filter($row, fn($x) => $x !== '')) > 0) $rows[] = $row;
                $row = []; $cell = '';
            } else {
                $cell .= $c;
            }
        }
        if (count($row) > 0 || $cell !== '') {
            if ($cell !== '') $row[] = spot_trim($cell);
            if (count(array_filter($row, fn($x) => $x !== '')) > 0) $rows[] = $row;
        }
        return $rows;
    }

    /** _parseSinglePrice(): is there a number in a Steel price cell? */
    function spot_ferrous_has_price($s) {
        if ($s === '') return false;
        $c = spot_trim(str_replace([',', ' ', '+', 'Rs', '₹', '*', '"'], '', $s));
        if (strpos($c, '/') !== false) {
            $parts = explode('/', $c);
            $c = spot_trim($parts[0]);
        }
        return $c !== '' && preg_match('/^[-+]?(\d+\.?\d*|\.\d+)([eE][-+]?\d+)?$/', $c) === 1;
    }

    /** @return array "CATEGORY|City" => price text */
    function spot_ferrous_keys($csv) {
        $rows = spot_ferrous_rows($csv);
        if (count($rows) < 1) return [];
        $headers = $rows[0];
        $data = array_slice($rows, 1);

        $blocks = [];
        foreach ($headers as $i => $h) {
            $h = mb_strtoupper(spot_trim($h), 'UTF-8');
            if ($h !== '' && !in_array($h, ['APP', 'WHATSAPP', 'STEEL TRADE'], true)) $blocks[$h] = $i;
        }

        $out = [];
        foreach ($blocks as $category => $start) {
            foreach ($data as $row) {
                if ($start + 1 < count($row)) {
                    $city = spot_trim($row[$start]);
                    $price = spot_trim($row[$start + 1]);
                    if ($city !== '' && $price !== '' && spot_ferrous_has_price($price)) {
                        $out[$category . '|' . $city] = $price;
                    }
                }
            }
        }
        return $out;
    }

    // ── Fetching ─────────────────────────────────────────────────────────────────
    if (!function_exists('spot_fetch_csv')) {
    function spot_fetch_csv($sheetId, $gid) {
        if (!function_exists('curl_init')) return null;
        $url = 'https://docs.google.com/spreadsheets/d/' . $sheetId . '/export?format=csv&gid=' . $gid . '&t=' . time();
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; MarketHub/1.0)',
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $code !== 200 || strlen($body) < 100) return null;
        if (stripos(ltrim($body), '<!doctype') === 0 || stripos(ltrim($body), '<html') === 0) return null; // login/error page
        return $body;
    }
    }

    // ── Refresh ──────────────────────────────────────────────────────────────────
    function spot_tracker_read($file) {
        if (!is_file($file)) return [];
        $d = json_decode((string)file_get_contents($file), true);
        return is_array($d) ? $d : [];
    }

    function spot_tracker_write($file, $data) {
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
    }

    /**
     * Download the sheets, compare with the last snapshot and stamp what changed.
     * $minAge: skip if the last refresh was more recent than this many seconds.
     * Returns true if it actually refreshed.
     */
    function spot_tracker_refresh($minAge = 20) {
        $dir = spot_tracker_dir();
        $lockFh = @fopen($dir . '/spot_tracker.lock', 'c');
        if (!$lockFh) return false;
        if (!flock($lockFh, LOCK_EX | LOCK_NB)) { fclose($lockFh); return false; }   // someone else is refreshing

        $refreshed = false;
        try {
            $snapFile = $dir . '/spot_price_snapshot.json';
            $timesFile = $dir . '/spot_price_times.json';
            $snap = spot_tracker_read($snapFile);
            $times = spot_tracker_read($timesFile);

            $last = (int)($snap['_meta']['at'] ?? 0);
            if (time() - $last < $minAge) return false;

            $now = gmdate('c');
            foreach (spot_tracker_sheets() as $name => $cfg) {
                $csv = spot_fetch_csv($cfg['id'], $cfg['gid']);
                if ($csv === null) continue;

                $raw = $name === 'ferrous' ? spot_ferrous_keys($csv) : spot_nf_keys($csv);
                $cur = [];
                foreach ($raw as $k => $v) $cur[spot_norm_key($k)] = $v;

                $old = (isset($snap[$name]) && is_array($snap[$name])) ? $snap[$name] : null;
                // An error page or half-loaded sheet must not look like "everything changed".
                if (count($cur) < 5 || ($old !== null && count($cur) < 0.5 * count($old))) continue;

                $st = (isset($times[$name]) && is_array($times[$name])) ? $times[$name] : [];
                foreach ($cur as $k => $v) {
                    if (!isset($st[$k])) {
                        $st[$k] = $now;                                   // first time we see it
                    } elseif ($old !== null && (!array_key_exists($k, $old) || $old[$k] !== $v)) {
                        $st[$k] = $now;                                   // price text changed
                    }
                }
                foreach (array_keys($st) as $k) if (!array_key_exists($k, $cur)) unset($st[$k]);

                $snap[$name] = $cur;
                $times[$name] = $st;
                $refreshed = true;
            }

            $snap['_meta'] = ['at' => time()];
            spot_tracker_write($snapFile, $snap);
            if ($refreshed) spot_tracker_write($timesFile, $times);
        } finally {
            flock($lockFh, LOCK_UN);
            fclose($lockFh);
        }
        return $refreshed;
    }

    /**
     * Called by spot_price_monitor.php on every sheet edit. The arguments (the monitor's
     * own cache) are ignored on purpose: see the header comment.
     */
    function spot_track_changes($old_cache = null, $new_cache = null) {
        spot_tracker_refresh(2);
    }
}
