<?php
/**
 * Central error handling: any uncaught exception/error is logged and shown as a friendly page
 * (never a blank screen or a stack trace). Loaded by includes/bootstrap.php.
 */

function app_render_error(Throwable $e): void {
    error_log(sprintf('Uncaught %s: %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
    while (ob_get_level() > 0) ob_end_clean();
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    $home = function_exists('url') && function_exists('is_logged_in') && is_logged_in() ? url('dashboard') : BASE_URL . '/login.php';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Something went wrong | Turbo Group ERP</title>'
       . '<link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css" rel="stylesheet">'
       . '<link href="' . htmlspecialchars(BASE_URL . '/assets/css/style.css') . '" rel="stylesheet"></head>'
       . '<body style="padding:48px"><div class="card-pp" style="max-width:560px;margin:0 auto">'
       . '<h4>Something went wrong</h4><p>The request could not be completed. The problem has been logged; please go back and try again.</p>'
       . '<a class="btn btn-pp" href="' . htmlspecialchars($home) . '" style="text-decoration:none">Back to dashboard</a></div></body></html>';
    exit;
}

set_exception_handler('app_render_error');
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (!(error_reporting() & $no)) return false;
    // warnings/notices are logged (display_errors is off) but do not stop the page
    error_log("PHP [$no] $msg in $file:$line");
    return true;
});
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log("Fatal: {$err['message']} in {$err['file']}:{$err['line']}");
    }
});
