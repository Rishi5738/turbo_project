<?php
/**
 * Polled by the site-wide notifier in includes/footer.php (every page, any tab) so a beep +
 * toast fires the moment someone punches in/out on the device, wherever the user is browsing.
 * GET ?since=<last seen biometric_punches.id> -> JSON { lastId, events: [{name,direction,time}] }
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/biometric.php';

header('Content-Type: application/json');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'not logged in']);
    exit;
}

$companyIds = array_column(user_companies(), 'id');
$currentMaxId = bio_max_notification_id($companyIds);

// baseline=1: first-ever load just needs "where are we now", not a replay of punch history.
if (($_GET['baseline'] ?? '') === '1') {
    echo json_encode(['lastId' => $currentMaxId, 'events' => []]);
    exit;
}

$since = (int)($_GET['since'] ?? 0);
$events = bio_notifications_since($since, $companyIds);
$lastId = $events ? end($events)['id'] : $since;

echo json_encode(['lastId' => $lastId, 'events' => $events]);
