<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (is_post()) csrf_verify();
$_SESSION = [];
session_destroy();
redirect(BASE_URL . '/login.php');
