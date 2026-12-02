<?php
/**
 * Monitor Wrapper - Routes old specific monitor calls to the unified spot_price_monitor.php
 */
// The shared secret must be supplied by the caller (?key=...). It is never stored in this file.
require_once __DIR__ . '/spot_price_monitor.php';
