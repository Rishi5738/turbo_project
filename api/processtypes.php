<?php
/**
 * Process Types JSON API.
 * GET  ?id=<id>  -> single process type
 * GET  (no id)   -> list (scoped to active company), mirrors pages/machinemaster.php
 *
 * No DELETE here: pages/machinemaster.php never offers one either.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$id = get('id');
if ($id !== '') {
    $pt = db_find('processTypes', $id);
    if (!$pt || ($pt['companyId'] ?? null) !== (current_company()['id'] ?? '')) json_error('Process type not found.', 404);
    json_response(['processType' => $pt]);
}
json_response(['processTypes' => db_scoped('processTypes')]);
