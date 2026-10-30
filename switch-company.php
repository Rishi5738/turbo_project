<?php
/** POST: switch the active company, then return to the list page the user was on. */
require_once __DIR__ . '/includes/bootstrap.php';
require_login();
if (is_post()) {
    csrf_verify();
    $id = post('company');
    if (in_array($id, $_SESSION['companyIds'] ?? [], true)) {
        $_SESSION['companyId'] = $id;
    }
    $back = post('back');
    // only return to a page inside this app; drop the query string (record ids belong to the old company)
    if ($back !== '' && str_starts_with($back, BASE_URL . '/pages/')) {
        redirect(strtok($back, '?'));
    }
}
redirect(url('dashboard'));
