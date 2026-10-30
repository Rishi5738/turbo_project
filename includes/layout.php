<?php
/**
 * Page layout. Every protected page does:
 *
 *   require_once __DIR__ . '/../includes/bootstrap.php';
 *   ... handle POST / redirects first ...
 *   layout_start('saleorders');      // login + access check, then topbar + sidebar + <main>
 *   ... page HTML ...
 *   layout_end();
 */

function layout_start(string $view, ?string $title = null): void {
    require_login();
    if (!can_access_view($view)) {
        flash_error('You do not have access to that page.');
        redirect(url('dashboard'));
    }
    $GLOBALS['layout_view'] = $view;
    $GLOBALS['layout_title'] = $title;
    include __DIR__ . '/header.php';
    echo '<div id="appShell" style="display:block">';
    include __DIR__ . '/navbar.php';
    include __DIR__ . '/sidebar.php';

    // Resolve the current page's nav icon (same icon shown for it in the sidebar) so the page-head
    // banner can get a matching icon badge automatically (see footer.php), without per-page markup.
    $__activeId = active_nav_id($view);
    $__pageIcon = 'fa-circle';
    foreach (nav_for_role(current_user_role()) as $__sec) {
        foreach ($__sec['items'] as $__it) {
            if ($__it['id'] === $__activeId) { $__pageIcon = $__it['icon']; break 2; }
        }
    }
    echo '<div class="main-content" id="mainContent" data-page-icon="' . h($__pageIcon) . '">';
    flash_render();
}

function layout_end(): void {
    echo '</div></div>';
    include __DIR__ . '/footer.php';
}
