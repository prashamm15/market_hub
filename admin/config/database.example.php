<?php
/**
 * Market Hub Admin - Database Configuration (TEMPLATE)
 *
 * Copy this file to database.php (same folder) and fill in your own values.
 * database.php is git-ignored; never commit it.
 *
 * Create the database and a dedicated MySQL user in your hosting panel
 * (cPanel > MySQL Databases), grant the user ALL PRIVILEGES on the database,
 * then import admin/database/schema.sql and the files in admin/database/migrations/.
 * Hosting panels usually prefix names, e.g. "account_markethub".
 */

// Prevent direct access
if (!defined('ADMIN_PANEL')) {
    die('Direct access not allowed');
}

// Database credentials
define('DB_HOST', 'localhost');
define('DB_NAME', 'your_database_name');
define('DB_USER', 'your_database_user');
define('DB_PASS', 'your_database_password');

