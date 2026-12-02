<?php
/**
 * Records when each spot price last changed.
 *
 * Included by spot_price_monitor.php just before it saves its cache. Kept in
 * its own file so the monitor itself needs only a one-line hook, and so a
 * failure in here can never stop notifications from being sent.
 *
 * Output: spot_changed_at.json  { "<sheet>": { "<price key>": "<ISO time>" } }
 * Read by spot_changed_at.php, which the app calls.
 */

if (!function_exists('spot_track_changes')) {

    function spot_number($value) {
        $clean = preg_replace('/[^0-9.\-]/', '', (string)$value);
        return ($clean === '' || !is_numeric($clean)) ? null : (float)$clean;
    }

    /**
     * Stamp every price in $new_prices that differs from $old_prices (same
     * 2-decimal rounding the monitor uses to ignore noise). A price with no
     * stamp yet gets the time it was first seen: the best available answer
     * for history from before this tracking existed.
     */
    function spot_record_changed_at(&$stamps, $sheet, $old_prices, $new_prices) {
        $now = gmdate('c');
        if (!isset($stamps[$sheet]) || !is_array($stamps[$sheet])) {
            $stamps[$sheet] = [];
        }
        foreach ($new_prices as $k => $new_val) {
            $has_stamp = isset($stamps[$sheet][$k]);
            if (!array_key_exists($k, $old_prices)) {
                if (!$has_stamp) $stamps[$sheet][$k] = $now;
                continue;
            }
            $old_val = $old_prices[$k];
            if ($old_val !== $new_val) {
                $o = spot_number($old_val);
                $n = spot_number($new_val);
                $differs = ($o !== null && $n !== null) ? round($o, 2) !== round($n, 2) : true;
                if ($differs || !$has_stamp) $stamps[$sheet][$k] = $now;
            } elseif (!$has_stamp) {
                $stamps[$sheet][$k] = $now;
            }
        }
        // Drop stamps for prices that no longer exist so the file cannot grow forever.
        foreach (array_keys($stamps[$sheet]) as $k) {
            if (!array_key_exists($k, $new_prices)) unset($stamps[$sheet][$k]);
        }
    }

    function spot_track_changes($old_cache, $new_cache) {
        $file = __DIR__ . '/spot_changed_at.json';
        $stamps = [];
        if (file_exists($file)) {
            $decoded = json_decode((string)file_get_contents($file), true);
            if (is_array($decoded)) $stamps = $decoded;
        }

        foreach ($new_cache as $sheet => $prices) {
            if (!is_array($prices)) continue;
            $old = (isset($old_cache[$sheet]) && is_array($old_cache[$sheet])) ? $old_cache[$sheet] : [];
            spot_record_changed_at($stamps, $sheet, $old, $prices);
        }

        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, json_encode($stamps), LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
    }
}
