<?php
/**
 * Job Cards JSON API.
 * GET    ?id=<id>  -> single job card (with current stage name + computed progress)
 * GET    (no id)   -> list (scoped to active company), same shape
 * POST             -> create (JSON or form body), mirrors pages/jobcardform.php exactly
 * DELETE ?id=<id>  -> delete job card and release linked sale order or material supply
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function jobcards_api_shape(array $j): array {
    $stageNames = stages();
    $cur = (int)($j['currentStage'] ?? 0);
    $so = db_find('saleOrders', $j['soId'] ?? '');
    $ms = $so ? null : db_find('materialSupplies', $j['materialSupplyId'] ?? '');
    // A job card sourced from a Material Supply entry that was itself auto-synced from a Sale Order
    // still belongs to that same order - mirrors pages/jobcards.php's own $orderSo resolution exactly,
    // so the list's grouping/customer name/order dates never drift from the page that used to compute them.
    $orderSo = $so ?: (($ms && !empty($ms['soId'])) ? db_find('saleOrders', $ms['soId']) : null);
    return [
        'id' => $j['id'],
        'soId' => $j['soId'] ?? '',
        'materialSupplyId' => $j['materialSupplyId'] ?? '',
        'hasSo' => $so !== null,
        'msId' => $ms['id'] ?? '',
        'orderSoId' => $orderSo['id'] ?? '',
        'orderDate' => $orderSo['orderDate'] ?? '',
        'dueDate' => $orderSo['dueDate'] ?? '',
        'item' => $j['item'] ?? '',
        'qty' => $j['qty'] ?? 0,
        'currentStage' => $cur,
        'currentStageName' => $stageNames[$cur] ?? '',
        'isDone' => production_jc_is_done($j),
        'stageStatus' => $j['stageStatus'] ?? '',
        'customerName' => $orderSo ? (production_customer_name($orderSo) ?: '-') : ($ms ? production_ms_party_name($ms) : '-'),
        'assignedTo' => $j['assignedTo'] ?? '',
        'createdDate' => $j['createdDate'] ?? '',
        'stages' => array_map(fn($s) => ['name' => $s, 'status' => $j['stages'][$s]['status'] ?? 'pending'], $stageNames),
    ];
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $j = db_find('jobCards', $id);
        if (!$j || ($j['companyId'] ?? null) !== ($co['id'] ?? '')) json_error('Job card not found.', 404);
        json_response(['jobCard' => jobcards_api_shape($j)]);
    }
    $list = array_map('jobcards_api_shape', db_scoped('jobCards'));
    json_response(['jobCards' => $list]);
}

if ($method === 'POST') {
    csrf_verify_api();
    if (!can_access_view('jobcards')) json_error('You do not have access to that page.', 403);
    if (($co['type'] ?? '') !== 'forging') json_error('Job cards are only available for forging companies', 400);

    $in = json_body();
    if (!$in) $in = $_POST;
    $soId = trim((string)($in['jcSO'] ?? ''));

    $allSos = db_scoped('saleOrders');
    $so = null;
    foreach ($allSos as $s) if ($s['id'] === $soId) { $so = $s; break; }
    if (!$so) json_error('Please select a sale order', 400);

    try {
        $assignedTo = trim((string)($in['assignedTo'] ?? ''));
        // Creates every job card this Sale Order still needs in one step: one per not-yet-used
        // "company"-type line, and, for any line already supplied via a Customer-sourced Material
        // Supply entry, one per that entry's own still-unused material line instead - never blended
        // into a single card, since one entry can carry several distinct materials.
        $ids = db_tx(fn() => production_create_jobcards_for_so_order($co, $so, $assignedTo));
        $cards = array_map(fn($id) => jobcards_api_shape(db_find('jobCards', $id)), $ids);
        json_response(['jobCard' => $cards[0], 'jobCards' => $cards], 201);
    } catch (RuntimeException $ex) {
        json_error($ex->getMessage(), 400);
    } catch (Throwable $ex) {
        json_error('Could not create job card. Please try again.', 500);
    }
}

if ($method === 'DELETE') {
    csrf_verify_api();
    if (!can_access_view('jobcards')) json_error('You do not have access to that page.', 403);
    if (($co['type'] ?? '') !== 'forging') json_error('Job cards are only available for forging companies', 400);

    $id = get('id');
    if ($id === '') {
        $in = json_body();
        $id = (string)($in['id'] ?? '');
    }
    if ($id === '') json_error('Job card id required.', 400);

    if (!production_jobcard($id)) json_error('Job card not found.', 404);

    try {
        db_tx(function () use ($id) { production_delete_jobcard($id); });
        json_response(['ok' => true, 'deletedId' => $id]);
    } catch (Throwable $ex) {
        json_error('Could not delete job card. Please try again.', 500);
    }
}

json_error('Method not allowed', 405);
