<?php
/**
 * Copy this file to secrets.php (same folder) and fill it in.
 * secrets.php is git-ignored; never commit it.
 *
 * cron_secret: a long random string (40+ characters). The Google Apps Script
 * in each sheet sends it with every webhook call, and cron jobs / the FCM
 * status page must send it as ?key=... . Generate one with:
 *     php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"
 */
return [
    'cron_secret' => 'PUT_A_LONG_RANDOM_STRING_HERE',
];
