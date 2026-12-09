<?php
/**
 * Market Hub API - Update the push (FCM) token of the logged-in device
 * POST /api/update-fcm-token.php      body: {"fcm_token": "..."}   header: Authorization: Bearer <auth token>
 *
 * Why this exists: the app used to send its push token only at login/registration. When Firebase later
 * issues a new token for the phone (app data cleared, restore, periodic rotation) the server kept pushing
 * to the dead one, Firebase answered UNREGISTERED, the server cleared it, and that phone received no
 * notifications until its owner logged out and in again.
 *
 * This changes ONLY users.fcm_token. users.device_token (the session) is left alone, so the phone stays
 * logged in.
 */
define('ADMIN_PANEL', true);
require_once 'config.php';

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_error('Method not allowed', 405);
}

$user = verify_auth();

$data = get_json_input();
$token = trim(isset($data['fcm_token']) ? (string)$data['fcm_token'] : '');

// FCM registration tokens are long and made of letters, digits and : _ -
if (strlen($token) < 100 || strlen($token) > 4096 || !preg_match('/^[A-Za-z0-9:_\-]+$/', $token)) {
    api_error('Invalid token');
}

try {
    db_query('UPDATE users SET fcm_token = ? WHERE id = ?', 'si', [$token, $user['id']]);
    api_success(['message' => 'Push token updated']);
} catch (Exception $e) {
    error_log('update-fcm-token: ' . $e->getMessage());
    api_error('Could not update the token', 500);
}
