<?php
/** Site root: go to the dashboard when signed in, otherwise to the login page. */
require_once __DIR__ . '/includes/bootstrap.php';
redirect(is_logged_in() ? url('dashboard') : BASE_URL . '/login.php');
