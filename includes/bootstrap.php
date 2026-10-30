<?php
/**
 * Single include for every entry point:  require_once __DIR__ . '/../includes/bootstrap.php';
 * Loads config, database, data layer, helpers, UI/chart helpers, navigation, auth guards and the page layout.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/errors.php';
if (file_exists(__DIR__ . '/../vendor/autoload.php')) require_once __DIR__ . '/../vendor/autoload.php'; // Dompdf (pdf_stream() in ui.php)
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/charts.php';
require_once __DIR__ . '/nav.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/layout.php';

/*
 * Access gate for every page under /pages/: runs before any page code (including POST handlers),
 * so a role without access to a screen can neither open nor submit to it.
 */
if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/pages/')) {
    require_login();
    if (!can_access_view(basename($_SERVER['SCRIPT_NAME'], '.php'))) {
        flash_error('You do not have access to that page.');
        redirect(url('dashboard'));
    }
}
