<?php
/**
 * E-Way Bill module helpers: record building, validation, validity calculation and the GSP (Whitebooks) API client.
 *
 * Records live in the `ewayBills` collection (table ewaybills; id, companyId, invoiceId, status + JSON `data`).
 * Stored status is one of: pending (draft, no EWB number yet), generated, cancelled.
 * "expired" is derived from validUpto and never stored. Legacy rows saved as `pending-api` read as pending.
 *
 * Modes (setting `ewbConfig`.mode):
 *   demo     - no network call; numbers are issued locally so the whole workflow can be used and tested.
 *   sandbox  - real HTTP calls to the GSP sandbox.
 *   live     - real HTTP calls to the GSP production endpoint.
 */

require_once __DIR__ . '/billing.php';

const EWB_MODES_TRANSPORT = ['1' => 'Road', '2' => 'Rail', '3' => 'Air', '4' => 'Ship'];
const EWB_VEHICLE_TYPES = ['R' => 'Regular', 'O' => 'Over Dimensional Cargo (ODC)'];
const EWB_SUPPLY_SUBTYPES = ['1' => 'Supply', '3' => 'Export', '4' => 'Job Work', '5' => 'For Own Use', '7' => 'Sales Return', '8' => 'Others'];
const EWB_DOC_TYPES = ['INV' => 'Tax Invoice', 'BIL' => 'Bill of Supply', 'CHL' => 'Delivery Challan', 'BOE' => 'Bill of Entry', 'OTH' => 'Others'];
const EWB_UNITS = ['NOS' => 'NOS', 'PCS' => 'PCS', 'KGS' => 'KGS', 'MTS' => 'MTS (tonne)', 'MTR' => 'MTR', 'BOX' => 'BOX', 'SET' => 'SET', 'LTR' => 'LTR'];
const EWB_CANCEL_REASONS = ['1' => 'Duplicate', '2' => 'Data entry mistake', '3' => 'Order cancelled', '4' => 'Others'];
const EWB_VEHICLE_REASONS = ['1' => 'Due to breakdown', '2' => 'Due to transhipment', '3' => 'Others', '4' => 'First time'];
const EWB_STATUS_LABELS = ['pending' => 'PENDING', 'generated' => 'GENERATED', 'cancelled' => 'CANCELLED', 'expired' => 'EXPIRED'];
const EWB_STATUS_BADGES = ['pending' => 'badge-amber', 'generated' => 'badge-green', 'cancelled' => 'badge-red', 'expired' => 'badge-stone'];

/** GST state code => name (also the first two digits of a GSTIN). */
const EWB_STATES = [
    '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
    '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
    '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya',
    '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh',
    '24' => 'Gujarat', '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
    '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman and Nicobar Islands',
    '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh', '97' => 'Other Territory',
];

/* ---------- configuration ---------- */

function ewb_config(): array {
    $d = [
        'mode' => 'demo', 'base_url' => 'https://apisandbox.whitebooks.in', 'api_path' => '/ewaybillapi/v1.03',
        'email' => '', 'username' => '', 'password' => '', 'client_id' => '', 'client_secret' => '', 'ip' => '',
    ];
    $c = setting_get('ewbConfig', []);
    $c = is_array($c) ? array_merge($d, array_intersect_key($c, $d)) : $d;
    if (!in_array($c['mode'], ['demo', 'sandbox', 'live'], true)) $c['mode'] = 'demo';
    if ($c['ip'] === '') $c['ip'] = (string)($_SERVER['SERVER_ADDR'] ?? '127.0.0.1');
    return $c;
}

function ewb_mode_label(): string {
    return ['demo' => 'Demo mode (numbers issued locally, no GSP call)', 'sandbox' => 'Whitebooks GSP sandbox', 'live' => 'Whitebooks GSP live'][ewb_config()['mode']];
}

/** True when real GSP calls are configured (mode is not demo and the credentials are filled in). */
function ewb_api_ready(): bool {
    $c = ewb_config();
    return $c['mode'] !== 'demo' && $c['email'] !== '' && $c['username'] !== '' && $c['password'] !== '' && $c['client_id'] !== '' && $c['client_secret'] !== '';
}

/* ---------- small validators / formatters ---------- */

function ewb_valid_gstin(string $g): bool {
    return (bool)preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', strtoupper(trim($g)));
}
function ewb_valid_pincode(string $p): bool { return (bool)preg_match('/^[1-9][0-9]{5}$/', trim($p)); }
function ewb_clean_vehicle(string $v): string { return strtoupper(preg_replace('/[\s-]+/', '', $v)); }
function ewb_valid_vehicle(string $v): bool {
    $v = ewb_clean_vehicle($v);
    return (bool)preg_match('/^[A-Z]{2}[0-9]{1,2}[A-Z]{0,3}[0-9]{4}$/', $v) || (bool)preg_match('/^TM[0-9A-Z]{6}$/', $v);
}
function ewb_state_from_gstin(string $g): string {
    $c = substr(trim($g), 0, 2);
    return isset(EWB_STATES[$c]) ? $c : '';
}
function ewb_fmt_no(string $n): string { return trim(chunk_split(preg_replace('/\D/', '', $n), 4, ' ')); }
function ewb_dt($s): string { return $s ? date('d M Y, h:i A', strtotime((string)$s)) : '-'; }
function ewb_round($n): float { return round((float)$n, 2); }

/* ---------- record access ---------- */

function ewb_require(string $id, string $back = 'ewaybill'): array {
    $e = $id !== '' ? db_find('ewayBills', $id) : null;
    if (!$e || ($e['companyId'] ?? null) !== (current_company()['id'] ?? '')) {
        flash_error('E-way bill not found');
        redirect(url($back));
    }
    return $e;
}

function ewb_next_id(array $co): string {
    $max = 0;
    foreach (db_all('ewayBills') as $e) {
        if (preg_match('/^EWB-' . preg_quote($co['code'], '/') . '-(\d+)$/', (string)$e['id'], $m)) $max = max($max, (int)$m[1]);
    }
    return 'EWB-' . $co['code'] . '-' . str_pad((string)($max + 1), 3, '0', STR_PAD_LEFT);
}

/** Effective status: pending / generated / cancelled / expired. */
function ewb_status(array $e): string {
    $s = (string)($e['status'] ?? 'pending');
    if ($s === 'pending-api' || $s === '' || $s === 'draft') $s = 'pending';
    if ($s === 'generated' && !empty($e['validUpto']) && strtotime((string)$e['validUpto']) < time()) return 'expired';
    return in_array($s, ['pending', 'generated', 'cancelled'], true) ? $s : 'pending';
}
function ewb_badge(array $e): string {
    $s = ewb_status($e);
    return '<span class="badge-pp ' . EWB_STATUS_BADGES[$s] . '">' . EWB_STATUS_LABELS[$s] . '</span>';
}

/** Invoices of the active company that can still take an e-way bill (none active/pending yet). */
function ewb_open_invoices(): array {
    $usedInvs = [];
    $usedSos = [];
    foreach (db_scoped('ewayBills') as $e) {
        if (in_array(ewb_status($e), ['pending', 'generated'], true)) {
            $invId = $e['invoiceId'] ?? '';
            if ($invId !== '') {
                $usedInvs[$invId] = true;
                $invRow = db_find('invoices', $invId);
                if ($invRow && !empty($invRow['soId'])) $usedSos[$invRow['soId']] = true;
            }
        }
    }
    $l = array_values(array_filter(db_scoped('invoices'), function ($i) use ($usedInvs, $usedSos) {
        if (!empty($usedInvs[$i['id']])) return false;
        if (!empty($i['soId']) && !empty($usedSos[$i['soId']])) return false;
        return true;
    }));
    usort($l, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')));
    return $l;
}

/* ---------- building a record from an invoice ---------- */

function ewb_pincode_from_text(string $t): string {
    return preg_match('/\b([1-9][0-9]{5})\b/', $t, $m) ? $m[1] : '';
}

function ewb_prefill(array $inv, array $co): array {
    $cu = db_find('customers', $inv['customerId'] ?? '') ?: [];
    $so = !empty($inv['soId']) ? (db_find('saleOrders', $inv['soId']) ?: []) : [];
    $taxable = ewb_round($inv['amount'] ?? 0);
    $gst = ewb_round($inv['gst'] ?? 0);
    $rate = $taxable > 0 ? round($gst / $taxable * 100, 2) : (float)($so['gstPct'] ?? 0);
    $fromState = ewb_state_from_gstin((string)($co['gstin'] ?? ''));
    $toGstin = strtoupper((string)($cu['gstin'] ?? ''));
    $toState = ewb_state_from_gstin($toGstin);
    if ($toState === '' && !empty($cu['state'])) {
        foreach (EWB_STATES as $code => $nm) if (strcasecmp($nm, trim((string)$cu['state'])) === 0) $toState = (string)$code;
    }
    $fromAddr = trim((string)($co['address'] ?? ''));
    return [
        'invoiceId' => $inv['id'], 'docType' => 'INV', 'docNo' => ($inv['billNo'] ?? '') ?: $inv['id'], 'docDate' => (string)($inv['date'] ?? today()),
        'supplyType' => 'O', 'subSupplyType' => '1', 'transactionType' => 1,
        'fromName' => (string)($co['name'] ?? ''), 'fromGstin' => strtoupper((string)($co['gstin'] ?? '')), 'fromAddr' => $fromAddr,
        'fromPlace' => preg_match('/,\s*([A-Za-z][A-Za-z .]*?)\s*-\s*[1-9][0-9]{5}\s*$/', $fromAddr, $pm) ? trim($pm[1]) : '', 'fromPincode' => ewb_pincode_from_text($fromAddr), 'fromState' => $fromState,
        'toName' => (string)($cu['name'] ?? ''), 'toGstin' => $toGstin, 'toAddr' => (string)($cu['address'] ?? ''),
        'toPlace' => (string)($cu['city'] ?? ''), 'toPincode' => (string)($cu['pincode'] ?? ''), 'toState' => $toState,
        'itemDesc' => (string)($inv['item'] ?? ''), 'hsn' => (string)($so['hsn'] ?? ''), 'qty' => (float)($inv['qty'] ?? 0), 'unit' => 'NOS',
        'taxableValue' => $taxable, 'gstRate' => $rate,
        'transMode' => '1', 'distance' => '', 'vehicleNo' => '', 'vehicleType' => 'R',
        'transporterName' => '', 'transporterId' => '', 'transDocNo' => '', 'transDocDate' => '',
    ];
}

/** Recalculate the tax split and invoice value from taxable value + GST rate (intra-state CGST+SGST, else IGST). */
function ewb_taxes(array $d): array {
    $tv = ewb_round($d['taxableValue'] ?? 0);
    $tax = ewb_round($tv * (float)($d['gstRate'] ?? 0) / 100);
    $intra = ($d['fromState'] ?? '') !== '' && ($d['fromState'] ?? '') === ($d['toState'] ?? '');
    $cg = $intra ? ewb_round($tax / 2) : 0.0;
    return ['cgst' => $cg, 'sgst' => $intra ? ewb_round($tax - $cg) : 0.0, 'igst' => $intra ? 0.0 : $tax, 'total' => ewb_round($tv + $tax), 'intra' => $intra];
}

/** Normalise POSTed form fields into a record patch. */
function ewb_from_post(): array {
    $g = fn($k) => trim((string)($_POST[$k] ?? ''));
    return [
        'invoiceId' => $g('invoiceId'), 'docType' => $g('docType'), 'docNo' => $g('docNo'), 'docDate' => $g('docDate'),
        'supplyType' => 'O', 'subSupplyType' => $g('subSupplyType'), 'transactionType' => 1,
        'fromName' => $g('fromName'), 'fromGstin' => strtoupper($g('fromGstin')), 'fromAddr' => $g('fromAddr'), 'fromPlace' => $g('fromPlace'),
        'fromPincode' => $g('fromPincode'), 'fromState' => $g('fromState'),
        'toName' => $g('toName'), 'toGstin' => strtoupper($g('toGstin')), 'toAddr' => $g('toAddr'), 'toPlace' => $g('toPlace'),
        'toPincode' => $g('toPincode'), 'toState' => $g('toState'),
        'itemDesc' => $g('itemDesc'), 'hsn' => $g('hsn'), 'qty' => post_num('qty'), 'unit' => $g('unit'),
        'taxableValue' => post_num('taxableValue'), 'gstRate' => post_num('gstRate'),
        'transMode' => $g('transMode'), 'distance' => $g('distance'), 'vehicleNo' => ewb_clean_vehicle($g('vehicleNo')), 'vehicleType' => $g('vehicleType'),
        'transporterName' => $g('transporterName'), 'transporterId' => strtoupper($g('transporterId')), 'transDocNo' => $g('transDocNo'), 'transDocDate' => $g('transDocDate'),
    ];
}

/** Validation for saving a draft (soft) - returns a list of error strings. */
function ewb_validate(array $d): array {
    $err = [];
    $len = function ($v, $label, $max) use (&$err) { if (mb_strlen((string)$v) > $max) $err[] = "$label must be $max characters or fewer"; };
    if (($d['invoiceId'] ?? '') === '' || !db_find('invoices', $d['invoiceId'])) $err[] = 'Please choose a valid invoice';
    if (!isset(EWB_DOC_TYPES[$d['docType'] ?? ''])) $err[] = 'Please choose a document type';
    if (($d['docNo'] ?? '') === '') $err[] = 'Document number is required';
    $len($d['docNo'] ?? '', 'Document number', 40);
    if (!billing_valid_date((string)($d['docDate'] ?? ''))) $err[] = 'Document date is not a valid date';
    if (!isset(EWB_SUPPLY_SUBTYPES[$d['subSupplyType'] ?? ''])) $err[] = 'Please choose a sub supply type';
    foreach (['from' => 'Dispatch from (supplier)', 'to' => 'Bill to / ship to (recipient)'] as $p => $lbl) {
        if (($d[$p . 'Name'] ?? '') === '') $err[] = "$lbl: name is required";
        $len($d[$p . 'Name'] ?? '', "$lbl name", 150); $len($d[$p . 'Addr'] ?? '', "$lbl address", 250); $len($d[$p . 'Place'] ?? '', "$lbl place", 100);
        if (($d[$p . 'Gstin'] ?? '') !== '' && strtoupper($d[$p . 'Gstin']) !== 'URP' && !ewb_valid_gstin($d[$p . 'Gstin'])) $err[] = "$lbl: GSTIN is not valid (use 15 characters, or URP for unregistered)";
        if (($d[$p . 'Pincode'] ?? '') !== '' && !ewb_valid_pincode($d[$p . 'Pincode'])) $err[] = "$lbl: pincode must be 6 digits";
        if (($d[$p . 'State'] ?? '') !== '' && !isset(EWB_STATES[$d[$p . 'State']])) $err[] = "$lbl: please choose a valid state";
    }
    if (($d['itemDesc'] ?? '') === '') $err[] = 'Item description is required';
    $len($d['itemDesc'] ?? '', 'Item description', 100);
    if (($d['hsn'] ?? '') !== '' && !preg_match('/^[0-9]{4,8}$/', (string)$d['hsn'])) $err[] = 'HSN code must be 4 to 8 digits';
    if (!isset(EWB_UNITS[$d['unit'] ?? ''])) $err[] = 'Please choose a unit';
    if ((float)($d['qty'] ?? 0) <= 0) $err[] = 'Quantity must be greater than zero';
    if ((float)($d['taxableValue'] ?? 0) <= 0) $err[] = 'Taxable value must be greater than zero';
    if ((float)($d['gstRate'] ?? 0) < 0 || (float)($d['gstRate'] ?? 0) > 100) $err[] = 'GST rate must be between 0 and 100';
    if (!isset(EWB_MODES_TRANSPORT[$d['transMode'] ?? ''])) $err[] = 'Please choose a mode of transport';
    if (!isset(EWB_VEHICLE_TYPES[$d['vehicleType'] ?? ''])) $err[] = 'Please choose a vehicle type';
    $dist = $d['distance'] ?? '';
    if ($dist !== '' && (!is_numeric($dist) || (float)$dist < 0 || (float)$dist > 4000)) $err[] = 'Distance must be between 0 and 4000 km';
    if (($d['vehicleNo'] ?? '') !== '' && !ewb_valid_vehicle($d['vehicleNo'])) $err[] = 'Vehicle number format is not valid (e.g. TN38AB1234)';
    if (($d['transporterId'] ?? '') !== '' && !ewb_valid_gstin($d['transporterId'])) $err[] = 'Transporter ID must be a valid 15-character GSTIN';
    $len($d['transporterName'] ?? '', 'Transporter name', 100); $len($d['transDocNo'] ?? '', 'Transport document number', 40);
    if (($d['transDocDate'] ?? '') !== '' && !billing_valid_date((string)$d['transDocDate'])) $err[] = 'Transport document date is not a valid date';
    return $err;
}

/** Extra rules that must hold before an EWB number can be requested. */
function ewb_generate_errors(array $e): array {
    $err = [];
    foreach (['from' => 'Supplier', 'to' => 'Recipient'] as $p => $lbl) {
        $g = (string)($e[$p . 'Gstin'] ?? '');
        if ($g === '') $err[] = "$lbl GSTIN is required (enter URP for an unregistered party)";
        if (!ewb_valid_pincode((string)($e[$p . 'Pincode'] ?? ''))) $err[] = "$lbl pincode (6 digits) is required";
        if (($e[$p . 'State'] ?? '') === '') $err[] = "$lbl state is required";
        if (($e[$p . 'Place'] ?? '') === '') $err[] = "$lbl place is required";
        if (($e[$p . 'Addr'] ?? '') === '') $err[] = "$lbl address is required";
    }
    if (($e['hsn'] ?? '') === '') $err[] = 'HSN code is required';
    $dist = (string)($e['distance'] ?? '');
    if ($dist === '' || !is_numeric($dist) || (float)$dist <= 0) $err[] = 'Approximate distance (km) is required';
    if (($e['transMode'] ?? '1') === '1' && ($e['vehicleNo'] ?? '') === '' && ($e['transporterId'] ?? '') === '')
        $err[] = 'Enter a vehicle number, or a transporter ID, for road transport';
    if (($e['transMode'] ?? '1') !== '1' && (($e['transDocNo'] ?? '') === '' || ($e['transDocDate'] ?? '') === ''))
        $err[] = 'Transport document number and date are required for rail, air or ship';
    return $err;
}

/** Validity: 1 day per 200 km (ODC: per 20 km), counted to the end of the day. */
function ewb_validity_until(string $from, float $distance, string $vehicleType): string {
    $per = $vehicleType === 'O' ? 20 : 200;
    $days = max(1, (int)ceil($distance / $per));
    return date('Y-m-d 23:59:59', strtotime($from . ' +' . ($days - 1) . ' days'));
}

/* ---------- GSP (Whitebooks) API client ---------- */

/** @return array{0:int,1:?array,2:string} [http status, decoded json, transport error] */
function ewb_http(string $method, string $url, array $headers, ?array $body = null): array {
    if (!function_exists('curl_init')) return [0, null, 'The PHP cURL extension is not enabled on this server'];
    $h = [];
    foreach ($headers as $k => $v) $h[] = $k . ': ' . $v;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($body !== null) {
        $h[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false) return [$code, null, $err ?: 'No response from the GSP'];
    $j = json_decode((string)$resp, true);
    return [$code, is_array($j) ? $j : null, is_array($j) ? '' : 'Unexpected response from the GSP (HTTP ' . $code . ')'];
}

function ewb_api_headers(array $c, string $gstin): array {
    return ['ip_address' => $c['ip'], 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'gstin' => $gstin];
}

function ewb_api_error_text(?array $j, string $fallback): string {
    if (!$j) return $fallback;
    $m = $j['status_desc'] ?? ($j['message'] ?? ($j['error']['message'] ?? ''));
    if (is_array($m)) $m = json_encode($m);
    $extra = '';
    if (isset($j['error']) && is_array($j['error'])) $extra = ' ' . json_encode($j['error']);
    $t = trim((string)$m . ($m === '' ? $extra : ''));
    return $t !== '' ? $t : $fallback;
}

/** Authenticate with the GSP; returns [ok, message, token]. */
function ewb_api_auth(string $gstin): array {
    $c = ewb_config();
    if (!ewb_api_ready()) return [false, 'API credentials are not configured (see E-Way Bill API settings)', ''];
    $url = rtrim($c['base_url'], '/') . $c['api_path'] . '/authenticate?' . http_build_query(['email' => $c['email'], 'username' => $c['username'], 'password' => $c['password']]);
    [$code, $j, $err] = ewb_http('GET', $url, ewb_api_headers($c, $gstin));
    if ($err !== '') return [false, $err, ''];
    if (($j['status_cd'] ?? '') !== '1') return [false, ewb_api_error_text($j, 'Authentication failed (HTTP ' . $code . ')'), ''];
    $tok = (string)($j['data']['AuthToken'] ?? ($j['data']['authtoken'] ?? ''));
    return [true, 'Authenticated', $tok];
}

function ewb_api_call(string $method, string $path, array $query, ?array $body, string $gstin): array {
    $c = ewb_config();
    [$ok, $msg, $tok] = ewb_api_auth($gstin);
    if (!$ok) return [false, $msg, null];
    $headers = ewb_api_headers($c, $gstin);
    if ($tok !== '') $headers['authtoken'] = $tok;
    $url = rtrim($c['base_url'], '/') . $c['api_path'] . $path . '?' . http_build_query(array_merge(['email' => $c['email']], $query));
    [$code, $j, $err] = ewb_http($method, $url, $headers, $body);
    if ($err !== '') return [false, $err, $j];
    if (($j['status_cd'] ?? '') !== '1') return [false, ewb_api_error_text($j, 'The GSP rejected the request (HTTP ' . $code . ')'), $j];
    return [true, 'OK', $j];
}

function ewb_gsp_date(string $ymd): string { return $ymd !== '' ? date('d/m/Y', strtotime($ymd)) : ''; }

/** GST portal payload (NIC e-way bill schema) for a record. */
function ewb_api_payload(array $e): array {
    $t = ewb_taxes($e);
    $rate = (float)($e['gstRate'] ?? 0);
    $half = $t['intra'] ? round($rate / 2, 3) : 0;
    $p = [
        'supplyType' => 'O', 'subSupplyType' => (string)$e['subSupplyType'], 'subSupplyDesc' => '', 'docType' => $e['docType'],
        'docNo' => $e['docNo'], 'docDate' => ewb_gsp_date($e['docDate']),
        'fromGstin' => $e['fromGstin'], 'fromTrdName' => $e['fromName'], 'fromAddr1' => mb_substr($e['fromAddr'], 0, 120), 'fromAddr2' => mb_substr($e['fromAddr'], 120, 120),
        'fromPlace' => $e['fromPlace'], 'fromPincode' => (int)$e['fromPincode'], 'actFromStateCode' => (int)$e['fromState'], 'fromStateCode' => (int)ewb_state_from_gstin($e['fromGstin']) ?: (int)$e['fromState'],
        'toGstin' => $e['toGstin'], 'toTrdName' => $e['toName'], 'toAddr1' => mb_substr($e['toAddr'], 0, 120), 'toAddr2' => mb_substr($e['toAddr'], 120, 120),
        'toPlace' => $e['toPlace'], 'toPincode' => (int)$e['toPincode'], 'actToStateCode' => (int)$e['toState'], 'toStateCode' => (int)ewb_state_from_gstin($e['toGstin']) ?: (int)$e['toState'],
        'transactionType' => 1, 'totalValue' => ewb_round($e['taxableValue']), 'cgstValue' => $t['cgst'], 'sgstValue' => $t['sgst'], 'igstValue' => $t['igst'], 'cessValue' => 0,
        'totInvValue' => $t['total'], 'transporterId' => $e['transporterId'] ?? '', 'transporterName' => $e['transporterName'] ?? '',
        'transDocNo' => $e['transDocNo'] ?? '', 'transMode' => (string)$e['transMode'], 'transDistance' => (string)(int)round((float)$e['distance']),
        'transDocDate' => ewb_gsp_date($e['transDocDate'] ?? ''), 'vehicleNo' => $e['vehicleNo'] ?? '', 'vehicleType' => $e['vehicleType'],
        'itemList' => [[
            'productName' => mb_substr($e['itemDesc'], 0, 100), 'productDesc' => mb_substr($e['itemDesc'], 0, 100), 'hsnCode' => (int)$e['hsn'],
            'quantity' => (float)$e['qty'], 'qtyUnit' => $e['unit'], 'taxableAmount' => ewb_round($e['taxableValue']),
            'sgstRate' => $half, 'cgstRate' => $half, 'igstRate' => $t['intra'] ? 0 : $rate, 'cessRate' => 0,
        ]],
    ];
    return $p;
}

function ewb_parse_gsp_time($s, string $fallback): string {
    if ($s) {
        foreach (['d/m/Y h:i:s A', 'd/m/Y H:i:s', 'Y-m-d H:i:s', 'd/m/Y'] as $f) {
            $d = DateTime::createFromFormat($f, trim((string)$s));
            if ($d) return $d->format('Y-m-d H:i:s');
        }
    }
    return $fallback;
}

/* ---------- operations (return [ok, message]; they update and save the record) ---------- */

function ewb_op_generate(array &$e): array {
    if (ewb_status($e) !== 'pending') return [false, 'Only a pending e-way bill can be generated'];
    if ($errs = array_merge(ewb_validate($e), ewb_generate_errors($e))) return [false, implode('; ', $errs)];
    $now = date('Y-m-d H:i:s');
    $c = ewb_config();
    if (ewb_api_ready()) {
        [$ok, $msg, $j] = ewb_api_call('POST', '/ewayapi/genewaybill', [], ewb_api_payload($e), $e['fromGstin']);
        $e['apiLog'] = ['at' => $now, 'action' => 'generate', 'ok' => $ok, 'message' => $msg];
        if (!$ok) { db_save('ewayBills', $e); return [false, 'GSP error: ' . $msg]; }
        $d = $j['data'] ?? [];
        $no = preg_replace('/\D/', '', (string)($d['ewayBillNo'] ?? ''));
        if ($no === '') { db_save('ewayBills', $e); return [false, 'The GSP did not return an e-way bill number']; }
        $e['ewbNo'] = $no;
        $e['ewbDate'] = ewb_parse_gsp_time($d['ewayBillDate'] ?? '', $now);
        $e['validUpto'] = ewb_parse_gsp_time($d['validUpto'] ?? '', ewb_validity_until($e['ewbDate'], (float)$e['distance'], $e['vehicleType']));
        $e['generatedVia'] = $c['mode'];
    } else {
        do { $no = (string)random_int(1, 9) . str_pad((string)random_int(0, 99999999999), 11, '0', STR_PAD_LEFT); }
        while (array_filter(db_all('ewayBills'), fn($x) => ($x['ewbNo'] ?? '') === $no));
        $e['ewbNo'] = $no;
        $e['ewbDate'] = $now;
        $e['validUpto'] = ewb_validity_until($now, (float)$e['distance'], $e['vehicleType']);
        $e['generatedVia'] = 'demo';
        $e['apiLog'] = ['at' => $now, 'action' => 'generate', 'ok' => true, 'message' => 'Issued locally (demo mode)'];
    }
    $e['status'] = 'generated';
    if (($e['vehicleNo'] ?? '') !== '') $e['vehicleHistory'] = [['vehicleNo' => $e['vehicleNo'], 'reason' => 'First time', 'remarks' => '', 'at' => $e['ewbDate'], 'place' => $e['fromPlace'] ?? '']];
    db_save('ewayBills', $e);
    return [true, 'E-way bill ' . ewb_fmt_no($e['ewbNo']) . ' generated' . ($e['generatedVia'] === 'demo' ? ' (demo mode)' : '')];
}

function ewb_op_cancel(array &$e, string $reasonCode, string $remarks): array {
    if (!in_array(ewb_status($e), ['generated', 'expired'], true)) return [false, 'Only a generated e-way bill can be cancelled'];
    if (!isset(EWB_CANCEL_REASONS[$reasonCode])) return [false, 'Please choose a cancel reason'];
    if (mb_strlen($remarks) > 100) return [false, 'Remarks must be 100 characters or fewer'];
    if (!empty($e['ewbDate']) && time() - strtotime((string)$e['ewbDate']) > 86400) return [false, 'An e-way bill can be cancelled only within 24 hours of generation'];
    $now = date('Y-m-d H:i:s');
    if (($e['generatedVia'] ?? 'demo') !== 'demo' && ewb_api_ready()) {
        [$ok, $msg] = ewb_api_call('POST', '/ewayapi/canewb', [], ['ewbNo' => (int)$e['ewbNo'], 'cancelRsnCode' => (int)$reasonCode, 'cancelRmrk' => $remarks], $e['fromGstin']);
        $e['apiLog'] = ['at' => $now, 'action' => 'cancel', 'ok' => $ok, 'message' => $msg];
        if (!$ok) { db_save('ewayBills', $e); return [false, 'GSP error: ' . $msg]; }
    } else {
        $e['apiLog'] = ['at' => $now, 'action' => 'cancel', 'ok' => true, 'message' => 'Cancelled locally (demo mode)'];
    }
    $e['status'] = 'cancelled';
    $e['cancelReason'] = EWB_CANCEL_REASONS[$reasonCode];
    $e['cancelRemarks'] = $remarks;
    $e['cancelDate'] = $now;
    db_save('ewayBills', $e);
    return [true, 'E-way bill ' . ewb_fmt_no($e['ewbNo']) . ' cancelled'];
}

/** Part-B update: new vehicle for a generated e-way bill. */
function ewb_op_vehicle(array &$e, string $vehicleNo, string $reasonCode, string $remarks, string $place, string $stateCode): array {
    if (ewb_status($e) !== 'generated') return [false, 'The vehicle can be updated only on a valid (generated, not expired) e-way bill'];
    $vehicleNo = ewb_clean_vehicle($vehicleNo);
    if (!ewb_valid_vehicle($vehicleNo)) return [false, 'Vehicle number format is not valid (e.g. TN38AB1234)'];
    if ($vehicleNo === ($e['vehicleNo'] ?? '')) return [false, 'This is already the vehicle on the e-way bill'];
    if (!isset(EWB_VEHICLE_REASONS[$reasonCode])) return [false, 'Please choose a reason'];
    if ($place === '') return [false, 'Current place (from) is required'];
    if (!isset(EWB_STATES[$stateCode])) return [false, 'Please choose the current state'];
    if (mb_strlen($remarks) > 100 || mb_strlen($place) > 100) return [false, 'Remarks and place must be 100 characters or fewer'];
    if (in_array($reasonCode, ['3'], true) && $remarks === '') return [false, 'Remarks are required when the reason is Others'];
    $now = date('Y-m-d H:i:s');
    if (($e['generatedVia'] ?? 'demo') !== 'demo' && ewb_api_ready()) {
        [$ok, $msg, $j] = ewb_api_call('POST', '/ewayapi/vehewb', [], [
            'ewbNo' => (int)$e['ewbNo'], 'vehicleNo' => $vehicleNo, 'fromPlace' => $place, 'fromState' => (int)$stateCode, 'reasonCode' => (string)$reasonCode,
            'reasonRem' => $remarks, 'transDocNo' => $e['transDocNo'] ?? '', 'transDocDate' => ewb_gsp_date($e['transDocDate'] ?? ''),
            'transMode' => (string)$e['transMode'], 'vehicleType' => $e['vehicleType'],
        ], $e['fromGstin']);
        $e['apiLog'] = ['at' => $now, 'action' => 'vehicle', 'ok' => $ok, 'message' => $msg];
        if (!$ok) { db_save('ewayBills', $e); return [false, 'GSP error: ' . $msg]; }
        if (!empty($j['data']['validUpto'])) $e['validUpto'] = ewb_parse_gsp_time($j['data']['validUpto'], (string)$e['validUpto']);
    } else {
        $e['apiLog'] = ['at' => $now, 'action' => 'vehicle', 'ok' => true, 'message' => 'Updated locally (demo mode)'];
    }
    $e['vehicleNo'] = $vehicleNo;
    $e['vehicleHistory'] = array_merge($e['vehicleHistory'] ?? [], [['vehicleNo' => $vehicleNo, 'reason' => EWB_VEHICLE_REASONS[$reasonCode], 'remarks' => $remarks, 'at' => $now, 'place' => $place]]);
    db_save('ewayBills', $e);
    return [true, 'Vehicle updated to ' . $vehicleNo];
}
