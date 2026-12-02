<?php
/**
 * Shared secret for the cron / Google Apps Script webhook endpoints
 * (spot_price_monitor.php, fcm_status.php).
 *
 * It is NOT stored in the code. Set it either as the environment variable
 * MARKETHUB_CRON_SECRET, or in admin/config/secrets.php (copy
 * secrets.example.php; that file is git-ignored). If neither is set, every
 * request is refused.
 */
function cron_secret() {
    static $secret = null;
    if ($secret !== null) return $secret;

    $secret = '';
    $env = getenv('MARKETHUB_CRON_SECRET');
    if ($env !== false && $env !== '') {
        $secret = $env;
        return $secret;
    }

    $file = __DIR__ . '/../config/secrets.php';
    if (is_file($file)) {
        $cfg = require $file;
        if (is_array($cfg) && !empty($cfg['cron_secret'])) {
            $secret = (string)$cfg['cron_secret'];
        }
    }
    return $secret;
}

function cron_secret_matches($given) {
    $secret = cron_secret();
    return $secret !== '' && is_string($given) && hash_equals($secret, $given);
}
