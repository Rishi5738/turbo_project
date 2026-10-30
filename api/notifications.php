<?php
/**
 * Notification bell JSON API, backed by the `notifications` table (database/notifications_migration.sql).
 * GET  -> { count, items: [ { id, type, title, message, link, isRead, createdAt } ] }
 *         Runs notifications_sweep() first, so a poll always reflects the live state of records
 *         (same generator includes/navbar.php uses for first paint, so they never disagree).
 * POST { action: 'mark_read', id } -> marks one notification read, returns the new unread count.
 * POST { action: 'mark_all' }      -> marks every notification for this company read.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/notifications.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();
$companyId = (string)($co['id'] ?? '');

if ($method === 'GET') {
    notifications_sweep($co);
    json_response(['count' => notifications_unread_count($companyId), 'items' => notifications_list($companyId)]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = json_body();
    $action = (string)($in['action'] ?? '');

    if ($action === 'mark_read') {
        $id = (int)($in['id'] ?? 0);
        if ($id <= 0) json_error('Missing notification id.', 400);
        notifications_mark_read($companyId, $id);
        json_response(['ok' => true, 'count' => notifications_unread_count($companyId)]);
    }

    if ($action === 'mark_all') {
        notifications_mark_all_read($companyId);
        json_response(['ok' => true, 'count' => 0]);
    }

    json_error('Unknown action.', 400);
}

json_error('Method not allowed', 405);
