<?php
/** Shared page head: doctype, meta, third-party CSS and the app stylesheet. */
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo h(($GLOBALS['layout_title'] ?? null) ? $GLOBALS['layout_title'] . ' | ' : ''); ?>Turbo Group ERP | Process Management System</title>
<link href="<?php echo h(asset('vendor/bootstrap.min.css')); ?>" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link href="<?php echo h(asset('css/style.css')); ?>?v=<?php echo filemtime(APP_ROOT . '/assets/css/style.css'); ?>" rel="stylesheet">
<script>window.APP_BASE_URL = <?= json_encode(BASE_URL) ?>; window.CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;</script>
<!-- Loaded here (not footer.php, with every other shared script) because several pages' own inline
     scripts call ppClientPaginate() as soon as they run, and those inline scripts are output before
     footer.php's own <script> tags - loading it down there left window.ppClientPaginate undefined at
     the moment those pages needed it, throwing before their fetch() ever ran (e.g. pages/payments.php
     stuck forever on "Loading payments…", never reaching its own .catch()). Side-effect-free to load
     this early: it only defines window.ppClientPaginate, never touches the DOM until a page's own
     script calls it. -->
<script src="<?= h(asset('js/table-paginate.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/table-paginate.js') ?>"></script>
</head>
<body>
