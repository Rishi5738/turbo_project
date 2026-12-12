<?php
/**
 * Reminder Master JSON API.
 * GET -> Sale Orders due within the configured reminder window, mirrors pages/remindermaster.php's
 *        own list exactly (core_so_reminders_list(), same rule the notification bell's sweep uses).
 *
 * No POST here: the reminder-days setting itself is still saved by pages/remindermaster.php directly (Phase 2).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$reminderDays = (int)setting_get('soReminderDays', 15);
$rows = array_map(function ($r) {
    return [
        'soId' => $r['so']['id'] ?? '',
        'item' => $r['so']['item'] ?? '',
        'customerName' => $r['cust']['name'] ?? '',
        'dueDate' => $r['dueDate'],
        'daysLeft' => $r['daysLeft'],
    ];
}, core_so_reminders_list());

json_response(['rows' => $rows, 'reminderDays' => $reminderDays]);
