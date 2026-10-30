<?php
/** Accounts module helpers (ledger, journal, expenses, statements). */

function accounts_heads(): array {
    $heads = db_scoped('accountHeads');
    if (!$heads) {
        $cid = current_company()['id'] ?? '';
        if ($cid) {
            $defaults = [
                ['name' => 'Cash in Hand', 'type' => 'asset'],
                ['name' => 'Bank', 'type' => 'asset'],
                ['name' => 'General Expenses', 'type' => 'expense'],
                ['name' => 'Purchases', 'type' => 'expense'],
                ['name' => 'Sales', 'type' => 'income'],
                ['name' => 'Accounts Receivable', 'type' => 'asset'],
                ['name' => 'Accounts Payable', 'type' => 'liability'],
            ];
            foreach ($defaults as $d) {
                db_save('accountHeads', [
                    'id' => uid('ACC'),
                    'companyId' => $cid,
                    'name' => $d['name'],
                    'type' => $d['type'],
                    'openingBalance' => 0,
                    'openingBalanceType' => 'debit'
                ]);
            }
            $heads = db_scoped('accountHeads');
        }
    }
    return $heads;
}
function accounts_head(?string $id): ?array { return $id ? db_find('accountHeads', $id) : null; }
function accounts_journal(): array { return db_scoped('journalEntries'); }
function accounts_expenses(): array { return db_scoped('expenses'); }

function accounts_opening_signed(array $h): float {
    $ob = (float)($h['openingBalance'] ?? 0);
    return ($h['openingBalanceType'] ?? '') === 'credit' ? -$ob : $ob;
}

/** Stable sort by date, ascending or descending. */
function accounts_sort_date(array $rows, bool $desc = false): array {
    usort($rows, fn($a, $b) => ($desc ? strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) : strcmp((string)($a['date'] ?? ''), (string)($b['date'] ?? ''))) ?: ($desc ? strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')) : strnatcasecmp((string)($a['id'] ?? ''), (string)($b['id'] ?? ''))));
    return $rows;
}

/** "Rs 1,000 Dr" style label of a signed balance. */
function accounts_bal_label(float $n): string { return inr(abs($n)) . ' ' . ($n >= 0 ? 'Dr' : 'Cr'); }

function accounts_statement(string $type, string $entityId, string $from, string $to): array {
    $empty = ['opening' => 0, 'rows' => [], 'closing' => 0];
    $all = []; $opening = 0;
    if ($type === 'account') {
        $acc = accounts_head($entityId);
        if (!$acc) return $empty;
        $entries = array_filter(accounts_journal(), fn($j) => ($j['accountId'] ?? '') === $entityId);
        foreach (accounts_sort_date(array_values($entries)) as $j) {
            $amt = (float)($j['amount'] ?? 0);
            $dr = ($j['drCr'] ?? '') === 'debit';
            $all[] = ['date' => $j['date'] ?? '', 'desc' => ($j['narration'] ?? '') ?: $acc['name'], 'debit' => $dr ? $amt : 0, 'credit' => $dr ? 0 : $amt];
        }
        $opening = accounts_opening_signed($acc);
    } elseif ($type === 'customer') {
        $cust = db_find('customers', $entityId);
        if (!$cust) return $empty;
        foreach (db_all('invoices') as $i) if (($i['customerId'] ?? '') === $entityId) {
            $all[] = ['date' => $i['date'] ?? '', 'desc' => 'Invoice ' . (($i['billNo'] ?? '') ?: $i['id']), 'debit' => (float)($i['amount'] ?? 0) + (float)($i['gst'] ?? 0), 'credit' => 0];
        }
        foreach (db_all('paymentReceipts') as $p) if (($p['customerId'] ?? '') === $entityId) {
            $all[] = ['date' => $p['date'] ?? '', 'desc' => 'Payment Receipt ' . $p['id'], 'debit' => 0, 'credit' => (float)($p['amount'] ?? 0)];
        }
        $all = accounts_sort_date($all);
        $opening = (float)($cust['openingBalance'] ?? 0);
    } elseif ($type === 'vendor') {
        $vend = db_find('vendors', $entityId);
        if (!$vend) return $empty;
        foreach (db_all('purchaseOrders') as $p) if (($p['vendorId'] ?? '') === $entityId) {
            $all[] = ['date' => $p['orderDate'] ?? '', 'desc' => 'Purchase Order ' . $p['id'], 'debit' => 0, 'credit' => (float)($p['qty'] ?? 0) * (float)($p['rate'] ?? 0)];
        }
        $all = accounts_sort_date($all);
        $opening = (float)($vend['openingBalance'] ?? 0);
    } else return $empty;

    foreach ($all as $t) if ($t['date'] < $from) $opening += $t['debit'] - $t['credit'];
    $running = $opening; $rows = [];
    foreach ($all as $t) if ($t['date'] >= $from && $t['date'] <= $to) {
        $running += $t['debit'] - $t['credit'];
        $t['balance'] = $running; $rows[] = $t;
    }
    return ['opening' => $opening, 'rows' => $rows, 'closing' => $rows ? end($rows)['balance'] : $opening];
}

/** Ledger tab data: running-balance rows for one account. */
function accounts_ledger_rows(?array $acc, string $accountId): array {
    $entries = array_values(array_filter(accounts_journal(), fn($j) => ($j['accountId'] ?? '') === $accountId));
    $running = $acc ? accounts_opening_signed($acc) : 0;
    $rows = [];
    foreach (accounts_sort_date($entries) as $j) {
        $running += ($j['drCr'] ?? '') === 'debit' ? (float)$j['amount'] : -(float)$j['amount'];
        $j['running'] = $running; $rows[] = $j;
    }
    return $rows;
}

const ACCOUNTS_MAX_AMOUNT = 9999999999.99;

/** Validates a posted amount; returns [value, error|null]. Zero allowed only when $allowZero. */
function accounts_amount(string $key, bool $allowZero = false): array {
    $raw = trim(post($key));
    if ($raw === '' && $allowZero) return [0.0, null];
    if (!is_numeric($raw)) return [0.0, 'Amount must be a valid number'];
    $v = (float)$raw;
    if (!is_finite($v)) return [0.0, 'Amount is too large'];
    if ($v < 0 || (!$allowZero && $v <= 0)) return [0.0, $allowZero ? 'Amount cannot be negative' : 'Amount must be greater than zero'];
    if ($v > ACCOUNTS_MAX_AMOUNT) return [0.0, 'Amount is too large (max 9,999,999,999.99)'];
    return [round($v, 2), null];
}

/** Valid Y-m-d date or ''. */
function accounts_date(string $s): string {
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : '';
}

/** Account head belonging to the active company (optionally of given types), else null. */
function accounts_company_head(string $id, array $types = []): ?array {
    $h = accounts_head($id);
    if (!$h || ($h['companyId'] ?? '') !== current_company()['id']) return null;
    if ($types && !in_array($h['type'] ?? '', $types, true)) return null;
    return $h;
}

/** Account head matched by name for the active company, creating it (with the given type) if missing. */
function accounts_find_or_create_head(string $name, string $type): array {
    foreach (accounts_heads() as $h) {
        if (strcasecmp((string)($h['name'] ?? ''), $name) === 0) return $h;
    }
    $h = ['id' => uid('ACC'), 'companyId' => current_company()['id'], 'name' => $name, 'type' => $type, 'openingBalance' => 0, 'openingBalanceType' => 'debit'];
    return db_save('accountHeads', $h);
}

/** Removes any journalEntries tagged refType/refId (e.g. when their source record is deleted). */
function accounts_remove_entries(string $refType, string $refId): void {
    foreach (array_filter(db_where('journalEntries', 'refId', $refId), fn($j) => ($j['refType'] ?? '') === $refType) as $j) {
        db_delete('journalEntries', $j['id']);
    }
}

/**
 * Replaces all journalEntries tagged refType/refId with a fresh set built from $entries - each one
 * ['accountName' => string, 'accountType' => string, 'drCr' => 'debit'|'credit', 'amount' => float].
 * Always deletes any existing tagged entries first, then inserts the new set, so repeated calls
 * (create, then edit) never duplicate postings and naturally absorb a changed entry count (e.g. a
 * GST line appearing/disappearing). Entries with amount <= 0 are skipped; passing an empty/all-zero
 * $entries list just clears any existing postings for this ref.
 */
function accounts_sync_entries(string $refType, string $refId, string $date, string $narration, array $entries): void {
    $co = current_company();
    accounts_remove_entries($refType, $refId);
    foreach ($entries as $e) {
        $amt = round((float)($e['amount'] ?? 0), 2);
        if ($amt <= 0) continue;
        $head = accounts_find_or_create_head((string)$e['accountName'], (string)$e['accountType']);
        db_save('journalEntries', [
            'id' => uid('JE'), 'companyId' => $co['id'], 'date' => $date ?: today(), 'accountId' => $head['id'],
            'drCr' => $e['drCr'], 'amount' => $amt, 'narration' => $narration, 'refType' => $refType, 'refId' => $refId,
        ]);
    }
}
