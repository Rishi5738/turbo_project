<?php
/**
 * Data layer. Maps the ERP "collections" (saleOrders, invoices, employees ...) onto MySQL tables.
 *
 * Every table stores the promoted, queryable columns (id, companyId, status, dates, amounts ...)
 * plus a `data` LONGTEXT holding the record's complete JSON, so nested fields (job-card stages,
 * invoice lines, attachments ...) are never lost. Records are plain associative arrays.
 *
 *   $orders = db_scoped('saleOrders');          // rows for the active company
 *   $so     = db_find('saleOrders', $id);       // one record or null
 *   db_save('saleOrders', $so);                 // insert or update (needs ['id'])
 *   db_delete('saleOrders', $id);
 *   $n = counter_next('so');                    // 1007, 1008 ... (persisted)
 *
 * Companies and users have their own helpers (companies(), company(), users()).
 */

/** collection name => table. */
const ERP_COLLECTIONS = [
    'customers'         => 'customers',
    'vendors'           => 'vendors',
    'vendorMaterials'   => 'vendormaterials',
    'accountHeads'      => 'accountheads',
    'machines'          => 'machines',
    'rawMaterials'      => 'rawmaterials',
    'finishedInventory' => 'finishedinventory',
    'tools'             => 'tools',
    'processTypes'      => 'processtypes',
    'components'        => 'components',
    'reminders'         => 'reminders',
    'materialSupplies'  => 'materialsupplies',
    'journalEntries'    => 'journalentries',
    'expenses'          => 'expenses',
    'saleOrders'        => 'saleorders',
    'purchaseOrders'    => 'purchaseorders',
    'grn'               => 'grn',
    'msGrn'             => 'msgrn',
    'msReturns'         => 'msreturns',
    'stockTransactions' => 'stocktransactions',
    'jobCards'          => 'jobcards',
    'plasticBatches'    => 'plasticbatches',
    'outsourcePOs'      => 'outsourcepos',
    'returns'           => 'returns',
    'debitNotes'        => 'debitnotes',
    'scrapEntries'      => 'scrapentries',
    'reworkEntries'     => 'reworkentries',
    'assetCategories'   => 'assetcategories',
    'assets'            => 'assets',
    'invoices'          => 'invoices',
    'deliveryChallans'  => 'deliverychallans',
    'paymentReceipts'   => 'paymentreceipts',
    'vendorPayments'    => 'vendorpayments',
    'ewayBills'         => 'ewaybills',
    'shiftPatterns'     => 'shiftpatterns',
    'employees'         => 'employees',
    'attendance'        => 'attendance',
    'salarySlips'       => 'salaryslips',
    'advances'          => 'advances',
    'inspections'       => 'inspections',
];

/** Column metadata for a table: name => ['type','nullable','hasDefault','maxLen'] */
function erp_columns(PDO $pdo, string $table): array {
    static $cache = [];
    if (!isset($cache[$table])) {
        $stmt = $pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_MAXIMUM_LENGTH
                               FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        $cols = [];
        foreach ($stmt->fetchAll() as $r) {
            $cols[$r['COLUMN_NAME']] = [
                'type'       => strtolower($r['DATA_TYPE']),
                'nullable'   => $r['IS_NULLABLE'] === 'YES',
                'hasDefault' => $r['COLUMN_DEFAULT'] !== null,
                'maxLen'     => $r['CHARACTER_MAXIMUM_LENGTH'] !== null ? (int)$r['CHARACTER_MAXIMUM_LENGTH'] : null,
            ];
        }
        $cache[$table] = $cols;
    }
    return $cache[$table];
}

function erp_is_numeric_type(string $t): bool {
    return in_array($t, ['int', 'bigint', 'smallint', 'tinyint', 'mediumint', 'decimal', 'float', 'double'], true);
}

/** Turn a DB row back into the record array. */
function erp_row_to_object(array $row, array $cols): array {
    if (!empty($row['data'])) {
        $obj = json_decode($row['data'], true);
        if (is_array($obj)) {
            $obj['id'] = $row['id'];
            return $obj;
        }
    }
    $obj = [];
    foreach ($row as $name => $val) {
        if ($name === 'data' || $val === null) continue;
        $obj[$name] = erp_is_numeric_type($cols[$name]['type'] ?? '') ? $val + 0 : $val;
    }
    return $obj;
}

/** Value for one promoted column, coerced to what the column can hold. */
function erp_column_value(array $obj, string $name, array $meta) {
    $v = $obj[$name] ?? null;
    if (is_bool($v)) $v = (int)$v;
    if (is_array($v)) $v = json_encode($v);
    $type = $meta['type'];

    if ($v !== null) {
        if (erp_is_numeric_type($type)) {
            $v = is_numeric($v) ? $v + 0 : null;
        } elseif ($type === 'date' || $type === 'datetime' || $type === 'timestamp') {
            $v = preg_match('/^\d{4}-\d{2}-\d{2}/', (string)$v) ? substr((string)$v, 0, $type === 'date' ? 10 : 19) : null;
        } elseif ($meta['maxLen'] !== null && strlen((string)$v) > $meta['maxLen']) {
            $v = substr((string)$v, 0, $meta['maxLen']);
        }
    }

    if ($v === null && !$meta['nullable'] && !$meta['hasDefault']) {
        $v = erp_is_numeric_type($type) ? 0 : ($type === 'date' ? date('Y-m-d') : '');
    }
    return $v;
}

function erp_table(string $coll): string {
    if (!isset(ERP_COLLECTIONS[$coll])) {
        throw new InvalidArgumentException("Unknown collection '$coll'");
    }
    return ERP_COLLECTIONS[$coll];
}

/** Per-request cache of loaded collections; cleared for a collection whenever it is written. */
function &erp_cache(): array {
    static $cache = [];
    return $cache;
}

function erp_cache_forget(string $coll): void {
    $cache = &erp_cache();
    unset($cache[$coll]);
}

/** Extract the primary sorting date or timestamp for a record. */
function erp_record_sort_date(string $coll, array $r): string {
    switch ($coll) {
        case 'saleOrders':
            return (string)($r['orderDate'] ?? $r['createdDate'] ?? $r['date'] ?? '');
        case 'purchaseOrders':
            return (string)($r['orderDate'] ?? $r['expectedDate'] ?? $r['date'] ?? '');
        case 'jobCards':
        case 'plasticBatches':
            return (string)($r['createdDate'] ?? $r['date'] ?? '');
        case 'outsourcePOs':
            return (string)($r['sentDate'] ?? $r['date'] ?? '');
        case 'assets':
            return (string)($r['purchaseDate'] ?? $r['createdDate'] ?? $r['date'] ?? '');
        case 'employees':
            return (string)($r['doj'] ?? $r['createdDate'] ?? $r['date'] ?? '');
        case 'salarySlips':
            return (string)($r['month'] ?? $r['date'] ?? '');
        case 'reminders':
            return (string)($r['reminderDate'] ?? $r['date'] ?? $r['expectedDate'] ?? '');
        case 'ewayBills':
            return (string)($r['date'] ?? $r['ewayBillDate'] ?? $r['createdAt'] ?? '');
        case 'customers':
            return (string)($r['createdDate'] ?? $r['date'] ?? '');
        case 'invoices':
        case 'deliveryChallans':
        case 'paymentReceipts':
        case 'materialSupplies':
        case 'returns':
        case 'debitNotes':
        case 'scrapEntries':
        case 'reworkEntries':
        case 'expenses':
        case 'journalEntries':
        case 'advances':
        case 'attendance':
        default:
            return (string)($r['date'] ?? $r['createdDate'] ?? $r['createdAt'] ?? '');
    }
}

/** Compare two records in descending order (latest date/timestamp first, tie-breaking on ID descending). */
function erp_compare_records_descending(string $coll, array $a, array $b): int {
    $dateA = erp_record_sort_date($coll, $a);
    $dateB = erp_record_sort_date($coll, $b);

    if ($dateA !== '' && $dateB !== '') {
        $cmp = strcmp($dateB, $dateA);
        if ($cmp !== 0) return $cmp;
    } elseif ($dateB !== '' && $dateA === '') {
        return 1;
    } elseif ($dateA !== '' && $dateB === '') {
        return -1;
    }

    $idA = (string)($a['id'] ?? '');
    $idB = (string)($b['id'] ?? '');
    if ($idA !== '' || $idB !== '') {
        $cmpId = strnatcasecmp($idB, $idA);
        if ($cmpId !== 0) return $cmpId;
    }

    return 0;
}

/** Sort an array of records in descending order (latest first). */
function erp_sort_descending(string $coll, array $records): array {
    usort($records, fn($a, $b) => erp_compare_records_descending($coll, $a, $b));
    return array_values($records);
}

/** All records of a collection (all companies), sorted in descending order (newest records first). */
function db_all(string $coll): array {
    $cache = &erp_cache();
    if (!isset($cache[$coll])) {
        $pdo = get_pdo();
        $table = erp_table($coll);
        $cols = erp_columns($pdo, $table);
        $records = array_map(
            fn($row) => erp_row_to_object($row, $cols),
            $pdo->query("SELECT * FROM `$table`")->fetchAll()
        );
        $cache[$coll] = erp_sort_descending($coll, $records);
    }
    return $cache[$coll];
}

/** Records belonging to the active company (matches companyId). */
function db_scoped(string $coll): array {
    $cid = current_company()['id'] ?? '';
    return array_values(array_filter(db_all($coll), fn($r) => ($r['companyId'] ?? null) === $cid));
}

function db_find(string $coll, ?string $id): ?array {
    if ($id === null || $id === '') return null;
    foreach (db_all($coll) as $r) {
        if ((string)$r['id'] === (string)$id) return $r;
    }
    return null;
}

/** Records where $field === $value (all companies). */
function db_where(string $coll, string $field, $value): array {
    return array_values(array_filter(db_all($coll), fn($r) => ($r[$field] ?? null) == $value));
}

/** Insert or update a record. $rec must contain 'id'. */
function db_save(string $coll, array $rec): array {
    if (!isset($rec['id']) || $rec['id'] === '') {
        throw new InvalidArgumentException("db_save($coll): record has no id");
    }
    $pdo = get_pdo();
    $table = erp_table($coll);
    $cols = erp_columns($pdo, $table);
    $names = ['id'];
    $values = [(string)$rec['id']];
    foreach ($cols as $name => $meta) {
        if ($name === 'id' || $name === 'data') continue;
        $names[] = $name;
        $values[] = erp_column_value($rec, $name, $meta);
    }
    if (isset($cols['data'])) {
        $names[] = 'data';
        $values[] = json_encode($rec, JSON_INVALID_UTF8_SUBSTITUTE);
    }
    $quoted = array_map(fn($n) => "`$n`", $names);
    $updates = array_map(fn($n) => "$n = VALUES($n)", array_slice($quoted, 1));
    $sql = "INSERT INTO `$table` (" . implode(', ', $quoted) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')'
         . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
    $pdo->prepare($sql)->execute($values);
    erp_cache_forget($coll);
    return $rec;
}

function db_delete(string $coll, string $id): void {
    $table = erp_table($coll);
    get_pdo()->prepare("DELETE FROM `$table` WHERE id = ?")->execute([$id]);
    erp_cache_forget($coll);
}

/** Run $fn inside a transaction; commits on success, rolls back and rethrows on error. */
function db_tx(callable $fn) {
    $pdo = get_pdo();
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* ---------- app settings (counters, departments, custom option lists, STAGES) ---------- */

function setting_get(string $key, $default = null) {
    $stmt = get_pdo()->prepare('SELECT data FROM appsettings WHERE id = ?');
    $stmt->execute([$key]);
    $data = $stmt->fetchColumn();
    if ($data === false) return $default;
    $decoded = json_decode((string)$data, true);
    return (is_array($decoded) && array_key_exists('value', $decoded)) ? $decoded['value'] : $default;
}

function setting_set(string $key, $value): void {
    get_pdo()->prepare('INSERT INTO appsettings (id, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)')
        ->execute([$key, json_encode(['id' => $key, 'value' => $value], JSON_INVALID_UTF8_SUBSTITUTE)]);
}

/**
 * Next sequence number for a counter key: so, po, jc, jcSTF, inv, dc, pr, dn, rtn, opo.
 * Increments and persists atomically; returns the new value (e.g. 1007).
 */
function counter_next(string $key): int {
    return (int)db_tx(function () use ($key) {
        $pdo = get_pdo();
        $stmt = $pdo->prepare('SELECT data FROM appsettings WHERE id = ? FOR UPDATE');
        $stmt->execute(['counters']);
        $raw = $stmt->fetchColumn();
        $counters = $raw !== false ? (json_decode((string)$raw, true)['value'] ?? []) : [];
        $counters[$key] = (int)($counters[$key] ?? 0) + 1;
        setting_set('counters', $counters);
        return $counters[$key];
    });
}

/** Stage names for forging job cards, in order. */
function stages(): array {
    return setting_get('STAGES', ['Allocation', 'Cutting', 'Forging', 'Machining', 'Final Inspection', 'Dispatch']);
}

/** Whether a job card has genuinely dispatched real quantity via the "Finished Goods Stock -
 *  Dispatch" skip shortcut (see includes/modules/production.php: production_dispatch_stock_reachable())
 *  while its own currentStage pointer never actually advanced through the stages before Dispatch to
 *  get there. Lives here, dependency-free, rather than in the production module itself, so every
 *  module's own stage-track/stage-label rendering (production.php, sales.php, core.php) can honor it
 *  without pulling in the full production module just for this one check. Canonical definition - the
 *  production module's own production_jc_dispatched_via_skip() simply delegates to it. */
function jc_dispatched_via_skip(array $jc): bool {
    $allStages = stages();
    $lastIdx = count($allStages) - 1;
    if ((int)($jc['currentStage'] ?? 0) >= $lastIdx) return false;
    $dispatched = 0.0;
    foreach ($jc['stages']['Dispatch']['entries'] ?? [] as $e) $dispatched += (float)($e['qtyProduced'] ?? 0);
    return $dispatched > 0;
}

/** The stage name to actually display for a job card - normally just its currentStage, but corrected
 *  to 'Dispatch' once it's done, or has genuinely dispatched via the stock-skip shortcut
 *  (jc_dispatched_via_skip()), so list/summary views don't keep showing a stage (e.g. "Allocation")
 *  the job card never really needed to walk through. */
function jc_display_stage_name(array $jc): string {
    if ((($jc['stages']['Dispatch']['status'] ?? '') === 'done') || jc_dispatched_via_skip($jc)) return 'Dispatch';
    $allStages = stages();
    return $allStages[(int)($jc['currentStage'] ?? 0)] ?? '';
}

/* ---------- companies & users ---------- */

function companies(): array {
    static $rows = null;
    if ($rows === null) $rows = get_pdo()->query('SELECT * FROM companies ORDER BY code')->fetchAll();
    return $rows;
}

function company(?string $id): ?array {
    foreach (companies() as $c) if ($c['id'] === $id) return $c;
    return null;
}

/** Companies the signed-in user may switch between. */
function user_companies(): array {
    $out = [];
    foreach ($_SESSION['companyIds'] ?? [] as $id) {
        if ($c = company($id)) $out[] = $c;
    }
    return $out;
}

/** The active company (session-selected, falling back to the user's first). */
function current_company(): array {
    $list = user_companies() ?: companies();
    $sel = $_SESSION['companyId'] ?? null;
    foreach ($list as $c) if ($c['id'] === $sel) return $c;
    return $list[0] ?? ['id' => '', 'code' => 'TG', 'name' => 'Turbo Group', 'type' => ''];
}

/** Users without password hashes (admin screens only). */
function users(): array {
    $rows = get_pdo()->query('SELECT id, name, username, role, companyIds FROM users ORDER BY name')->fetchAll();
    foreach ($rows as &$r) $r['companyIds'] = $r['companyIds'] !== '' ? explode(',', $r['companyIds']) : [];
    return $rows;
}
