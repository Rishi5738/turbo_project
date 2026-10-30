# Turboproject — Modules & Form Field Reference

This document explains every backend module in [includes/modules/](../includes/modules/) and every input
field on every form page in [pages/](../pages/). It's meant as a working reference for understanding what
the system does and what each field on screen is actually for.

## Contents

1. [Backend Modules](#backend-modules)
   - [accounts.php](#accountsphp) · [billing.php](#billingphp) · [biometric.php](#biometricphp) · [core.php](#corephp) · [ewaybill.php](#ewaybillphp)
   - [hrms.php](#hrmsphp) · [production.php](#productionphp) · [purchasing.php](#purchasingphp) · [sales.php](#salesphp) · [stock.php](#stockphp)
2. [Forms — Accounts & Finance](#forms--accounts--finance)
3. [Forms — Sales & Billing](#forms--sales--billing)
4. [Forms — Purchasing](#forms--purchasing)
5. [Forms — Production](#forms--production)
6. [Forms — HR / Payroll](#forms--hr--payroll)
7. [Forms — Stock & Assets](#forms--stock--assets)
8. [Forms — Compliance & Settings](#forms--compliance--settings)

---

## Backend Modules

The 10 files in `includes/modules/` are shared PHP function libraries — not pages themselves — that the
pages in `pages/` call into. Each one owns one business domain.

### accounts.php

**Purpose:** Provides the ledger/bookkeeping backbone of the ERP — account heads (chart of accounts), journal entries, expenses, and party statements (for accounts, customers, and vendors) with running balances.

**Key functions/responsibilities:**
- `accounts_heads()` — returns all chart-of-accounts entries ("account heads") for the active company.
- `accounts_head(?id)` — looks up a single account head by id.
- `accounts_journal()` — returns all journal entries scoped to the active company.
- `accounts_expenses()` — returns all expense records scoped to the active company.
- `accounts_opening_signed(head)` — converts an account's opening balance into a signed number (credit balances become negative).
- `accounts_sort_date(rows, desc)` — sorts a list of rows by date, ascending or descending.
- `accounts_bal_label(n)` — formats a signed balance as a currency string with "Dr"/"Cr" suffix.
- `accounts_statement(type, entityId, from, to)` — builds a full ledger statement (opening balance, dated transaction rows, running balance, closing balance) for an account head, customer (based on invoices minus payments), or vendor (based on purchase orders) within a date range.
- `accounts_ledger_rows(acc, accountId)` — builds the running-balance ledger view (all journal entries for one account, in date order, each row tagged with a running total).
- `accounts_amount(key, allowZero)` — validates a posted money amount from a form (numeric, non-negative, within max limit, rounds to 2 decimals) and returns the value plus an error message if invalid.
- `accounts_date(s)` — validates that a string is a real calendar date in Y-m-d format, else returns empty string.
- `accounts_company_head(id, types)` — looks up an account head but only returns it if it belongs to the current company and (optionally) matches one of the allowed account types.

**Notes:** Reads/writes tables `accountHeads`, `journalEntries`, `expenses`, plus reads `customers`, `vendors`, `invoices`, `paymentReceipts`, `purchaseOrders`. Enforces company-level data isolation via `accounts_company_head`/`current_company()`. Amounts are capped at 9,999,999,999.99 and rounded to 2 decimals. Debit/credit sign convention: debit increases balance, credit decreases it.

### billing.php

**Purpose:** Central helper module for the invoicing/billing workflow — building and printing customer invoices (including a formal Indian GST "Tax Invoice" layout), tracking payment status, and managing customer debtor/reminder data.

**Key functions/responsibilities:**
- `billing_customer(id)` — looks up a customer record by id.
- `billing_require(coll, id, backView)` — fetches an invoice or payment record, and if missing or not belonging to the current company, flashes an error and redirects (access guard).
- `billing_back_view(default, v)` — validates a "go back to" page name against a whitelist to prevent unsafe redirects.
- `billing_money(n)` — rounds a number to 2 decimal places to avoid floating-point drift.
- `billing_status_for(total, paid)` — determines invoice status (paid / partial-paid / unpaid) from total and amount paid.
- `billing_valid_date(d)` — checks a string is a valid real Y-m-d date.
- `billing_status_badge(status)` / `billing_status_label(status)` — map an invoice status to a CSS badge class / display label.
- `billing_reminders_for(type, partyId)` — returns follow-up reminders for a party (customer/vendor), newest first.
- `billing_debtors()` — lists customers of the active company who currently owe money, largest balance first.
- `billing_last_payment_text(customerId)` / `billing_last_reminder_text(customerId)` — human-readable "last payment received" / "last reminder sent" text for a customer.
- `billing_next_inv_number()` — previews what the next invoice number will be, without incrementing the counter.
- `billing_invoice_html(inv)` — renders the on-screen HTML "invoice card" preview (subtotal, GST, total, paid, balance due).
- `billing_gstin_state_code(gstin)` / `billing_gstin_pan(gstin)` — extract state code / PAN embedded in a GSTIN.
- `billing_num_words_3(n, ones, tens)` — spells out a number 0-999 in English words.
- `billing_num_words_indian(n)` — converts a whole number into words using the Indian numbering system (Crore/Lakh/Thousand).
- `billing_amount_in_words(amount)` — formats a rupee amount as the standard "INR ... Only" wording on tax invoices.
- `billing_invoice_print(inv)` — generates and outputs (then exits) a full printable Tax Invoice HTML page styled like a traditional Tally GST invoice, including CGST/SGST vs IGST tax split, linked e-way bill/delivery challan details, and signatory block.

**Notes:** Reads `customers`, `invoices`, `paymentReceipts`, `saleOrders`, `ewayBills`, `deliveryChallans`, and settings counters; depends on `ewaybill.php` for state names/number formatting. Tax split rule: same state → CGST+SGST; different state → IGST (same logic recurs in ewaybill.php). Invoice status thresholds drive dashboards and debtor reports.

### biometric.php

**Purpose:** Converts raw fingerprint/attendance punches pushed by physical eSSL biometric scanners into employee attendance records, and manages the registry of connected biometric devices.

**Key functions/responsibilities:**
- `bio_find_employee(bioUserId)` — finds the employee whose biometric device ID matches a punch's user id.
- `bio_ingest_punch(deviceSn, bioUserId, time, verify, state)` — records one device punch (deduplicated), links it to an employee if known, triggers attendance rebuild.
- `bio_reprocess_unmatched(emp)` — retroactively matches an employee's previously "orphaned" punches once their biometric ID is assigned, and rebuilds those attendance days.
- `bio_devices()` — lists all registered biometric devices with a live "online/offline" status flag.
- `bio_device_find(id)` — looks up one device by id.
- `bio_device_seen(sn)` — called every time a device contacts the server; auto-registers new devices or updates last-seen time.
- `bio_device_save(id, name, sn, ip, port, location, companyId)` — creates or updates a device record from the admin UI.
- `bio_device_delete(id)` — deletes a device record.
- `bio_push_employee_to_device(emp)` — queues a command telling every device to enroll/update an employee's name and PIN.
- `bio_sync_biometric_users()` — pushes all mapped employees to every device (bulk re-enroll).
- `bio_sync_attendance()` — rebuilds attendance for all stored punches and re-matches unmatched ones, as a safety re-sync.
- `bio_set_directions_for_day(empId, date, firstPunchTime, lastPunchTime)` — tags a day's first punch as "in" and the qualifying last punch as "out".
- `bio_notifications_since(sinceId, companyIds)` — fetches recent punch-in/out events for a live "just punched in/out" toast.
- `bio_max_notification_id(companyIds)` — gets the highest punch id currently visible, so a newly opened tab doesn't replay old notifications.
- `bio_rebuild_attendance_day(empId, date)` — recalculates one employee's attendance for one day (first punch = in, qualifying last punch = out, hours worked, overtime), and saves the attendance row.

**Notes:** Reads/writes `biometric_punches`, `biometric_devices`, `biometric_commands`, plus `attendance`/`employees`. Talks to eSSL-style devices via the ADMS protocol (device push receiver `api/adms/cdata.php`, command queue polled via `api/adms/getrequest.php`). Business rules: punches within 60 seconds are treated as an accidental double-tap; overtime is hours beyond the company's configured shift length.

### core.php

**Purpose:** Grab-bag of shared helpers for the dashboard, production reports, job-card/production-batch summaries, and company profile settings/validation.

**Key functions/responsibilities:**
- `core_ordinal(n)` — formats a number as an ordinal string (1st, 2nd, 3rd, …).
- `core_report_list()` — returns the fixed list of four available production reports (Cycle Time, Tool-Based, Inspection, Tool Life) with metadata.
- `core_report_cards(isForge)` — renders the HTML card grid linking to those reports, hiding forging-only reports for non-forging companies.
- `core_stage_track(jc)` — renders the visual progress-stage tracker for a job card's production stages.
- `core_jc_mini_list(list)` — renders a condensed list of job cards with their stage tracker, for dashboard widgets.
- `core_pb_mini_list(list)` — renders a condensed list of production batches with a progress bar toward their target quantity.
- `core_dashboard_period()` — resolves the dashboard's Daily/Monthly/Yearly filter from GET params.
- `core_dashboard_metrics($period)` — computes "good units produced" totals for the dashboard chart, bucketed by day (or by month for a Yearly filter) and restricted to the selected period.
- `core_machining_entries()` — collects every Machining-stage production entry across the active company's job cards.
- `core_inspection_params(name)` — returns relevant inspection checklist parameters based on material/item name.
- `core_num(v)` — formats a number the way JavaScript would (drops trailing ".0").
- `core_guard(view)` — checks the user is logged in and has permission to view a page, before that page processes any form submission.
- `core_company_validate(in)` — validates company profile form input (field length limits, required name, GSTIN/email/phone format) and returns error messages.
- `core_forge_only(view)` — like `core_guard`, but also blocks access to forging-only reports for non-forging companies.

**Notes:** Reads `jobCards` and `plasticBatches` (company-scoped) to build dashboards/reports; distinguishes business type via `current_company()['type']` ("forging" vs plastic/other). `core_guard`/`core_forge_only` implement page-level access control and must run before any POST handling.

### ewaybill.php

**Purpose:** Manages GST "E-Way Bill" records required for transporting goods in India — building bill data from an invoice, validating it, calculating legal validity periods, and integrating with the Whitebooks GSP API to generate/cancel e-way bills or update vehicle details with the government portal.

**Key functions/responsibilities:**
- `ewb_config()` — loads e-way bill API settings (mode: demo/sandbox/live, credentials, base URL).
- `ewb_mode_label()` — human-readable description of the current operating mode.
- `ewb_api_ready()` — checks whether real GSP API credentials are fully configured.
- `ewb_valid_gstin/pincode/vehicle(...)` — validate GSTIN, pincode, vehicle number formats.
- `ewb_clean_vehicle(v)` — normalizes a vehicle number string.
- `ewb_state_from_gstin(g)` — extracts the GST state code from a GSTIN.
- `ewb_fmt_no(n)` / `ewb_dt(s)` / `ewb_round(n)` — formatting helpers.
- `ewb_require(id, back)` — fetches an e-way bill record, ensuring it belongs to the current company.
- `ewb_next_id(co)` — generates the next sequential e-way bill record id.
- `ewb_status(e)` / `ewb_badge(e)` — computes/renders effective status (pending/generated/cancelled/expired — expiry is derived, not stored).
- `ewb_open_invoices()` — lists invoices without an active/pending e-way bill.
- `ewb_pincode_from_text(t)` — extracts a 6-digit pincode from free-text address.
- `ewb_prefill(inv, co)` — auto-fills a new e-way bill's fields from an invoice and company/customer data.
- `ewb_taxes(d)` — computes CGST/SGST (same state) or IGST (different state) and total value.
- `ewb_from_post()` / `ewb_validate(d)` — normalize submitted fields and validate all fields required to save a draft.
- `ewb_generate_errors(e)` — stricter rules required before requesting an official e-way bill number.
- `ewb_validity_until(from, distance, vehicleType)` — computes legal validity expiry (1 day per 200km, or per 20km for over-dimensional cargo).
- `ewb_http/ewb_api_headers/ewb_api_error_text/ewb_api_auth/ewb_api_call` — low-level cURL client and auth/call wrappers for the GSP API.
- `ewb_gsp_date(ymd)` / `ewb_api_payload(e)` / `ewb_parse_gsp_time(s, fallback)` — build/parse the government NIC schema payload.
- `ewb_op_generate(e)` — main "Generate E-Way Bill" action (real API call or local fake number in demo mode).
- `ewb_op_cancel(e, reasonCode, remarks)` — cancels a generated e-way bill; only allowed within 24 hours of generation.
- `ewb_op_vehicle(e, vehicleNo, reasonCode, remarks, place, stateCode)` — updates vehicle/transport details ("Part-B update").

**Notes:** Reads/writes `ewayBills`, reads `invoices`, `customers`, `saleOrders`. Calls the external Whitebooks GSP API, with a "demo mode" bypassing the real network call. Rules: validity 1 day/200km (20km for ODC); cancellation only within 24 hours; same tax-split logic as billing.php.

### hrms.php

**Purpose:** Shared helper library for the HRMS module — supports employee records, attendance, shift patterns, advances, and salary slips, plus file-upload/validation utilities.

**Key functions/responsibilities:**
- `hrms_num(key, default)` — reads a POST number field, falling back to a default.
- `hrms_emp(id)` / `hrms_emp_any(id)` — look up an employee, company-scoped or not.
- `hrms_shift(id)` — looks up a shift pattern record.
- `hrms_departments()` — returns the department list (custom setting or built-in default).
- `hrms_export_buttons(idPrefix)` — CSV/PDF export buttons that resubmit the current page's filters.
- `hrms_n(n)` / `hrms_fix1(n)` — number formatting helpers.
- `hrms_read_attachments(field)` — validates/reads uploaded files into base64 attachment records.
- `hrms_file_size_label(bytes)` — human-readable file size.
- `hrms_num_or0(s)` — safe numeric cast.
- `hrms_valid_date(s)` / `hrms_valid_time(s)` — validate date/time strings.
- `hrms_dependents(empId)` — gathers an employee's attendance, salary slips, and advances (with outstanding balance) — used before deleting an employee.

**Notes:** Reads/writes `employees`, `attendance`, `salarySlips`, `advances`, `shiftPatterns`. Enforces per-company isolation; 2MB per-file upload limit with an extension whitelist (max 10 files).

### production.php

**Purpose:** Core manufacturing-floor module covering job cards (the multi-stage workflow: Allocation → Cutting → Forging → Machining → Final Inspection → Dispatch), machine assignment, scrap logging, and dispatch tracking.

**Key functions/responsibilities:**
- `production_jobcard(id)` — fetches a job card scoped to the current company.
- `production_machine_name(id)` / `production_machine_ids()` — resolve/read machine id(s).
- `production_machine_multi/picker/machining_options/machine_options/machine_pick_options/machine_group` — build the various machine-selection UI widgets.
- `production_customer_name(so)` — gets the customer name linked to a sale order.
- `production_component_for(jc, so)` — finds the component/part matching a job card's sale-order item.
- `production_stage_track(jc)` — renders the visual stage-progress tracker.
- `production_complete_stage(&jc, stage)` — marks a stage "done" and advances to the next stage (core workflow logic).
- `production_tags(key)` — splits a comma-separated POST field into a clean array.
- `production_ordinal(n)` / `production_op_label(n)` — format operation numbers as ordinals.
- `production_op_numbers()` — configurable list of machining operation numbers.
- `production_ops_text(e)` — formats operator name(s) for display.
- `production_stage_machines(stage)` / `production_logged_machines()` / `production_logged_machine_select` — machines valid for a given stage.
- `production_entry_fields(stage, machines, e, jc)` — generates the full input form for logging a stage entry, incl. auto-computed rejected qty at Final Inspection.
- `production_entry_from_post(stage, e)` — builds/updates a stage entry from submitted data.
- `production_entry_view(e, stage, closeUrl)` — read-only detail card for one logged entry.
- `production_stage_entries(jc, stage, entries, tab)` — table of all logged entries for a stage.
- `production_stage_report(jc, stage)` — builds CSV export data for a stage's entries.
- `production_scrap_form_fields(stage, suggestedQty, v)` — renders the scrap-logging form.
- `production_fi_rejected_suggested_scrap(jc)` — how many rejected pieces still need a scrap entry.
- `production_rfd_rows()` — job cards past Final Inspection, ready for dispatch.
- `production_valid_date(d)` — validates a date is real and within 2000–2100.
- `production_check_numbers/check_text` — generic field validators.
- `production_entry_errors(stage, machines)` — full validation of a stage-entry submission, enforcing Passed+Rejected+Rework ≤ Qty Checked at Final Inspection.
- `production_fi_passed(jc)` / `production_dispatched_qty(jc)` — sum totals passed / dispatched.
- `production_guard(view)` — access-control check before POST handling.

**Notes:** Reads/writes `jobCards`, `machines`, `saleOrders`, `customers`, `components`, `processTypes`, `scrapEntries`. Stage sequence is fixed and enforced; machine selections validated against allowed machines per stage.

### purchasing.php

**Purpose:** Handles procurement — vendors, purchase orders, raw materials, and "material supply" (job-work material sent to/received from vendors or customers) — including a printable Tally-style Purchase Order.

**Key functions/responsibilities:**
- `purchasing_vendor(id)` / `purchasing_vendor_name(id)` / `purchasing_customer(id)` — lookups.
- `purchasing_require(coll, id, listView, label)` — fetch scoped record or redirect with error.
- `purchasing_id(legacyName)` — reads a record id from `?id=` or a legacy parameter.
- `purchasing_back_url(default)` — safe "back" link from a whitelisted page name.
- `purchasing_po_badge(status)` — status badge CSS class.
- `purchasing_export_buttons()` — CSV/PDF export links.
- `purchasing_raw_materials(companyId)` — raw materials sorted in natural insertion order.
- `purchasing_po_count(vendorId)` — counts purchase orders raised to a vendor.
- `purchasing_yield(m)` — yield % of a material-supply job.
- `purchasing_date_ok/num_error/len_error/first_error` — validators.
- `purchasing_company_vendor(id)` / `purchasing_company_customer(id)` — fetch only if belonging to the active company.
- `ms_custom_sources()` / `ms_source_options()` — custom "Material Supply" source types.
- `purchasing_po_print(p)` — outputs a full Tally-style printable Purchase Order.

**Notes:** Reads/writes `vendors`, `customers`, `rawMaterials`, `purchaseOrders`; reuses billing.php helpers for the printed PO (GSTIN state code, amount-in-words). Enforces company-scoping throughout.

### sales.php

**Purpose:** Manages the sales side — customers, sale orders, delivery challans (dispatch proof documents), and their printable/exportable representations.

**Key functions/responsibilities:**
- `sales_param/sales_find_scoped/sales_customer/sales_num` — lookup/read helpers.
- `sales_so_status_badge(s)` / `sales_invoice_status_badge(i)` — status badges.
- `sales_stage_track_html(jc)` — production-stage tracker on the sale-order 360 view.
- `sales_pb_mini_list(list)` — mini progress list for production batches.
- `sales_payments_for_so(soId)` — payment receipts received against a sale order (via its invoices).
- `sales_next_customer_id()` / `sales_next_so_id()` — generate next sequential ids.
- `sales_payment_terms_options()` / `sales_customer_type_options()` / `editable_option_lists()` / `managed_select_attrs(key)` — editable dropdown option list infrastructure.
- `sales_item_options()` — deduplicated pool of sellable item names.
- `sales_so_print_html(s, cust)` — printable Sale Order document.
- `sales_dc_document_html(d)` / `sales_dc_print(d)` — Delivery Challan HTML view and full printable version.
- `sales_customer_deps(custId)` / `sales_so_deps(soId)` — count records that would be orphaned/affected by a delete.
- `sales_valid_date(d)` / `sales_check_num/check_lengths` — validators.

**Notes:** Reads/writes `customers`, `saleOrders`, `invoices`, `paymentReceipts`, `jobCards`, `plasticBatches`, `components`, `finishedInventory`. GST defaults to 18% unless overridden. Dependency-count functions exist because several relations have no DB-level cascade protection.

### stock.php

**Purpose:** Inventory/stock management — raw materials, finished goods, tools, and company assets — including stock-level status logic, file attachment handling, and safe database-save helpers.

**Key functions/responsibilities:**
- `stock_asset_shops()` — editable list of shop/location names for assets.
- `stock_own(coll, id)` — fetch a record only if it belongs to the active company.
- `stock_req_id(...names)` — read a record id from POST/GET.
- `stock_n/stock_in/stock_truthy` — number formatting/truthiness helpers.
- `stock_raw_state(r)` / `stock_fin_state(f)` / `stock_tool_state(t)` — compute stock status (`low`/`high`/`life`/`ok`).
- `stock_life_pct(t)` — % of a tool's rated life used.
- `stock_state_badge(s)` / `stock_state_text(s)` — render status badge/label.
- `stock_read_uploads(field)` — validate/read multiple uploaded files into base64 attachments.
- `stock_stream_attachment(att, inline)` — decode and stream a stored attachment back to the browser safely (whitelisted extensions inline, others forced download).
- `stock_num/stock_text/stock_date` — field validators.
- `stock_post_overflow()` — detects a submission that exceeded PHP's `post_max_size`.
- `stock_packet_limit()` — queries the DB's `max_allowed_packet` to compute a safe per-record size limit.
- `stock_try_save(coll, rec)` — saves a record without ever fatally crashing, pre-checking size and catching `PDOException`.

**Notes:** Depends on sales.php for `managed_select_attrs()`. Enforces a 2MB per-file upload cap and extension whitelist; attachment streaming forces safe MIME/extension mapping with `nosniff` headers.

---

## Forms — Accounts & Finance

### accountheadform.php
**Purpose:** Creates a new ledger account head (chart-of-accounts entry).

| Field | Label | Type | Purpose |
|---|---|---|---|
| ahName | ACCOUNT NAME * | text | Name of the new account (e.g. "Rent Expense"); max 150 chars. |
| ahType | TYPE * | select | Classifies the account: asset/liability/income/expense (default expense). |

AJAX submit to `/api/accountheads.php`; create-only (no edit mode, no hidden id field).

### journalentryform.php
**Purpose:** Creates or edits a manual double-entry journal (ledger) entry against a chart-of-accounts head.

| Field | Label | Type | Purpose |
|---|---|---|---|
| id | (hidden) | hidden | Present only when editing; tells JS to PUT instead of POST. |
| jeDate | DATE | date | Date the entry is posted on. |
| jeAccount | ACCOUNT * | select | Ledger account head affected; options from `accounts_heads()`. |
| jeDrCr | TYPE * | select | Debit or Credit against the chosen account. |
| jeAmount | AMOUNT (₹) * | number | Monetary amount of the entry. |
| jeNarration | NARRATION | text | Free-text reason for the entry, max 500 chars. |

Entries auto-posted from other modules (`refType` set, e.g. from an invoice) can't be opened here. Submits as JSON to `/api/journalentries.php`.

### openingbalanceform.php
**Purpose:** Sets or updates the opening balance (amount + Dr/Cr type) for a specific ledger account head.

| Field | Label | Type | Purpose |
|---|---|---|---|
| obAccountId | (hidden) | hidden | Which account head's opening balance is being set. |
| obAmount | OPENING BALANCE (₹) | number | The opening balance amount. |
| obType | TYPE | select | Debit or Credit. |

Traditional server-rendered POST-back (no AJAX). Account name shown read-only for context.

### expenseform.php
**Purpose:** Records or edits a business expense against an expense category and a paid-from cash/bank account.

| Field | Label | Type | Purpose |
|---|---|---|---|
| id | (hidden) | hidden | Present only when editing. |
| expDate | DATE * | date | Date the expense was incurred. |
| expCategory | CATEGORY * | select | Expense account (type=`expense`); supports inline "quick add" of a new category. |
| expAmount | AMOUNT (₹) * | number | Amount of the expense. |
| expPaidFrom | PAID FROM * | select | Cash/Bank account it was paid from (type=`asset`). |
| expNarration | NARRATION | text | e.g. "Diesel for delivery vehicle". |

AJAX submit to `/api/expenses.php`.

### advanceform.php
**Purpose:** Records a salary advance payment given to an employee.

| Field | Label | Type | Purpose |
|---|---|---|---|
| empId | EMPLOYEE * | select | Employee receiving the advance. |
| date | DATE | date | Defaults to today. |
| amount | AMOUNT (₹) * | number | Defaults to 5000. |
| reason | REASON | text | e.g. "Medical emergency". |

Create-only; AJAX submit to `/api/advances.php`.

### repayadvanceform.php
**Purpose:** Records a (full or partial) repayment against an employee's existing cash advance.

| Field | Label | Type | Purpose |
|---|---|---|---|
| amount | REPAYMENT AMOUNT (₹) | number | Prefilled with the outstanding balance (advance − already repaid); reduce for a partial repayment. |

The advance id comes from the URL query param, not a form field. Submits as `{action:'repay'}` to `api/advances.php`.

### paymentform.php
**Purpose:** Records (or edits) a payment receipt against a customer invoice.

| Field | Label | Type | Purpose |
|---|---|---|---|
| id | (hidden) | hidden | Present only when editing. |
| invoiceId | SELECT INVOICE | select | Invoice this payment applies to; only shows invoices with an outstanding balance. |
| amount | AMOUNT (₹) | number | Amount received, applied against the invoice balance. |
| mode | MODE | select | NEFT / UPI / Cash / Cheque. |
| refNo | REFERENCE NO. | text | Bank/transaction reference for reconciliation. |

When editing, the invoice's paid amount is temporarily reduced by the old payment amount so it stays selectable.

### editbillnoform.php
**Purpose:** Edits the human-readable Bill No. (invoice number) of an existing invoice.

| Field | Label | Type | Purpose |
|---|---|---|---|
| id | (hidden) | hidden | Invoice being edited. |
| back / detailId | (hidden) | hidden | Where to return to after saving. |
| billNo | BILL NO. * | text | New bill number; required, ≤40 chars, must not collide with another invoice. |

Traditional server-rendered POST (no JS/fetch), unlike most other forms.

### reminderform.php
**Purpose:** Logs a follow-up reminder/call note against an outstanding customer or vendor balance.

| Field | Label | Type | Purpose |
|---|---|---|---|
| remFormType | (hidden) | hidden | "debtor" (customer) or "creditor" (vendor). |
| remFormPartyId | (hidden) | hidden | Customer/vendor id. |
| remFormAmount | (hidden) | hidden | Outstanding amount passed in, prefills the visible amount field. |
| remFormReturnView | (hidden) | hidden | Page to return to after saving. |
| remDate | REMINDER DATE | date | Defaults to today. |
| remAmount | AMOUNT (₹) | number | Editable, prefilled from remFormAmount. |
| remNote | NOTE | textarea | e.g. "Called and reminded, promised payment by 25th". |

AJAX submit to `/api/reminders.php`.

### salaryform.php
**Purpose:** Generates (or edits) a monthly salary slip for an employee, including overtime.

| Field | Label | Type | Purpose |
|---|---|---|---|
| empId | EMPLOYEE | select | Which employee. |
| month | MONTH | month | Payroll month covered. |
| otHrs | OT HOURS (this month) | number | Overtime hours; combined with salary, shift hours, and OT multiplier to compute OT amount. |

When editing, OT hours are back-calculated from the stored `otAmount`. AJAX submit to `api/salary.php`.

---

## Forms — Sales & Billing

### customerform.php
**Purpose:** Creates or edits a customer master record (contact, addresses, GST/PAN, credit terms, balances).

| Field | Label | Type | Purpose |
|---|---|---|---|
| id | (hidden) | hidden | Present only when editing. |
| custName | CUSTOMER / COMPANY NAME * | text | Required, must be unique. |
| custType | TYPE | select | From a managed/editable list. |
| custPhone | PHONE * | text | Primary contact number. |
| custContact | CONTACT PERSON | text | Contact person's name. |
| custEmail | EMAIL | email | Validated as proper email if filled. |
| custAltPhone | ALTERNATE PHONE | text | Secondary phone. |
| custGstin | GSTIN | text | Used for invoicing/tax documents. |
| custPan | PAN | text | Customer's tax ID. |
| custPaymentTerms | PAYMENT TERMS | select | From a managed list. |
| custBillAddr | BILLING ADDRESS | textarea | Used on invoices. |
| custCity / custState / custPincode | CITY / STATE / PINCODE | text | Parts of the billing address. |
| custSameShip | Shipping address same as billing | checkbox | When checked, automatically copies billing address into shipping address. When unchecked, allows entering shipping address separately. |
| custShipAddr | SHIPPING ADDRESS | textarea | Shipping address; auto-synced with billing address when "same as billing" is checked, or entered separately when unchecked. |
| custCreditLimit | CREDIT LIMIT (₹) | number | Max credit allowed. |
| custCreditPeriod | CREDIT PERIOD (Days) | number | Days allowed to pay after invoicing. |
| custOpeningBalance | OPENING BALANCE (₹) | number | Reference-only starting balance; doesn't affect outstanding. |
| custClosingBalance | CLOSING BALANCE (₹) | number | Current amount owed; becomes the customer's Outstanding (delta applied on edit). Cannot exceed Opening Balance. |
| custNotes | NOTES | textarea | Free-text notes. |

AJAX submit (POST/PUT) to `/api/customers.php`. Server duplicates all client-side validation (required, length, email format, numeric ranges, duplicate-name check).

### saleorderform.php
**Purpose:** Creates or edits a customer Sale Order (item, pricing, delivery/payment terms, optional bill attachment).

| Field | Label | Type | Purpose |
|---|---|---|---|
| id | (hidden) | hidden | Present only when editing. |
| soCustomer | CUSTOMER * | select | Customer placing the order. |
| soClientPO | CLIENT PO NUMBER | text | Customer's own PO reference. |
| soItemSel / soItemInput | ITEM / PRODUCT DESCRIPTION * | multi-select chip picker (hidden `soItemInput` carries the value) | One or more items/products from a managed reusable list, with inline add/rename/delete. |
| soHsn | HSN CODE | text | For GST invoicing. |
| soDrawing | DRAWING NO. / SPEC REFERENCE | text | Optional technical reference. |
| soQty | QTY (Pcs) * | number | Quantity ordered. |
| soRate | RATE (₹/Pc) * | number | Price per piece. |
| soGstPct | GST % | number | GST rate applied. |
| soAdvance | ADVANCE RECEIVED (₹) | number | Advance already received. |
| soOrderDate | ORDER DATE | date | Defaults to today. |
| soDueDate | DELIVERY DUE DATE | date | Defaults to today. |
| soPriority | PRIORITY | select | High / Medium / Low (default Medium). |
| soReminderDate | REMINDER DATE | date | Defaults to 15 days before due date if blank. |
| soPaymentTermsInput | PAYMENT TERMS | select (managed list) | Payment terms for the order. |
| soDeliveryTerms | DELIVERY TERMS | text | e.g. "Ex-works / FOR destination". |
| soInstructions | SPECIAL INSTRUCTIONS | textarea | Packing/QC/delivery notes. |
| soBill | (bill upload) | file | Optional PDF/JPG/PNG ≤2MB of the SO bill; sent as base64 JSON. |
| removeBillCopy | "Remove" checkbox | checkbox | Flags the existing bill attachment for removal on save. |

JS builds a JSON payload (file converted to base64) and POSTs/PUTs to `api/saleorders.php`.

### invoiceform.php
**Purpose:** Generates a new sales invoice against a sale order.

| Field | Label | Type | Purpose |
|---|---|---|---|
| soId | SALE ORDER | select | Which sale order the invoice bills against. |
| billNo | BILL NO. * | text | Pre-filled as `INV-<companyCode>-<nextNumber>`, editable. |
| date | BILL DATE | date | Invoice date. |
| qty | QTY BILLED | number | Quantity being billed. |
| rate | RATE | number | Unit rate for the invoice line. |
| gstPct | GST % | number | GST % applied to compute tax. |

AJAX POST to `/api/invoices.php`.

### dcform.php
**Purpose:** Creates or edits a Delivery Challan (dispatch document) against a previously created invoice.

| Field | Label | Type | Purpose |
|---|---|---|---|
| id | (hidden) | hidden | Present only when editing. |
| dcInvoice | INVOICE | select | Invoice this delivery is against; carries item/qty/rate/HSN as data-attributes. |
| (readonly, no name) | QUANTITY / PRICE / HSN CODE | text (readonly) | Auto-filled display from the selected invoice — not independently editable, not submitted. |
| dcVehicle | VEHICLE NO | text | Transport vehicle number. |
| dcDriver | DRIVER NAME | text | Driver's name. |

Selecting an invoice auto-fills the readonly display fields via JS. Only `dcInvoice`, `dcVehicle`, `dcDriver` are actually submitted.

### returnform.php
**Purpose:** Creates or edits a purchase Return / Debit Note against a purchase order.

| Field | Label | Type | Purpose |
|---|---|---|---|
| rtnPO | PURCHASE ORDER | select | Which PO the return relates to. |
| rtnQty | QTY RETURNED (Kg) | number | Quantity returned to the vendor. |
| rtnAmount | DEBIT AMOUNT (₹) | number | Value to debit the vendor (drives the generated debit note). |
| rtnReason | REASON | text | e.g. "Dia out of tolerance". |

POST creates a return and generates a debit note; PUT edits an existing one.

---

## Forms — Purchasing

### vendorform.php
**Purpose:** Creates or edits a vendor/supplier record.

| Field | Label | Type | Purpose |
|---|---|---|---|
| vendorName | VENDOR NAME * | text | Required. |
| vendorPhone | PHONE * | text | Required, expected 10-digit mobile. |
| vendorMaterial | MATERIAL / SERVICE SUPPLIED | text | e.g. "Steel Round Bars". |
| vendorContact | CONTACT PERSON | text | Optional; required if filled in via the PO form's Vendor Details section. |
| vendorEmail | EMAIL | email | Optional here; validated format if provided. |
| vendorAltPhone | ALTERNATE PHONE | text | Optional 10-digit mobile number. |
| vendorGstin | GSTIN | text | 15-digit GST registration number. |
| vendorPan | PAN | text | 10-character PAN (e.g. ABCDE1234F). |
| vendorOpeningBalance | OPENING BALANCE (₹) | number | Seeds the vendor's ledger balance. |
| vendorAddress | ADDRESS | text | Vendor's address. |
| vendorCity | CITY | text | Optional here; required if filled in via the PO form's Vendor Details section. |
| vendorState | STATE | text | Optional here; required if filled in via the PO form's Vendor Details section. |
| vendorPincode | PINCODE | text | 6-digit pincode. |
| vendorTerms | TERMS & CONDITIONS | textarea | Default terms, pre-filled onto future POs. |

`pages/purchaseorderform.php` also has its own "Vendor Details" section (Contact Person*, Email*, Alternate Phone, GSTIN*, PAN, Address*, City*, State*, Pincode* — required fields marked *) that auto-fills from the selected vendor's record and writes any edits back to that same `vendors` row via `api/purchaseorders.php` (`purchaseorders_api_validate_vendor_details()`) — it is not a per-PO snapshot.

Traditional PHP form (no JS/fetch) — the one exception among purchasing forms.

### purchaseorderform.php
**Purpose:** Creates or edits a purchase order sent to a vendor.

| Field | Label | Type | Purpose |
|---|---|---|---|
| poVendor | VENDOR * | select | Vendor being ordered from; supports inline "quick add new vendor". |
| poLineItem[] | ITEM / MATERIAL * | per-line select (auto-styled dropdown via select.js), options from Material Master | Item(s)/material(s) being purchased; each row's select value is the chosen `rawMaterials` record's id. Selecting a material auto-fills the Unit column from its `data-unit`; the server re-derives the item name from that record so it never drifts from Material Master. |
| poQty | QTY (Kg) * | number | Quantity ordered. |
| poRate | RATE (₹/Kg) * | number | Price per Kg agreed with vendor. |
| poOrderDate | ORDER DATE | date | Date placed. |
| poExpectedDate | EXPECTED DATE | date | Expected delivery. |
| poStatus | STATUS | select | Sent / Partial / Received. |
| poPaymentTerms | MODE/TERMS OF PAYMENT | text | e.g. "30 Days". |
| poReferenceNo | REFERENCE NO. | text | External reference. |
| poOtherReferences | OTHER REFERENCES | text | Additional reference info. |
| poDispatchedThrough | DISPATCHED THROUGH | text | Transport mode. |
| poDestination | DESTINATION | text | Delivery destination. |
| poTerms | TERMS & CONDITIONS | textarea | Printed on the PO; defaults to vendor's stored terms when creating new. |

### materials.php
**Purpose:** Material Master — the authoritative list page for `rawMaterials` records (same table/collection Inventory's "Raw Material" tab and Purchase Orders' Item/Material dropdown both read from). Lives in the sidebar directly above Purchase Orders. Inventory's raw tab no longer has an "Add Raw Material" button — materials are added/edited here instead.

### materialform.php
**Purpose:** Creates or edits a Material Master (`rawMaterials`) record.

| Field | Label | Type | Purpose |
|---|---|---|---|
| name | MATERIAL NAME * | text | e.g. "Steel Round Bar 40mm". Free text — this is the authoritative source for PO/Inventory dropdowns. |
| unit | UNIT * | text | e.g. "Kg". |
| currentStock | CURRENT STOCK * | number | Quantity on hand. |
| reorderLevel | LOW STOCK LEVEL * | number | Low-stock alert threshold. |
| highStockLevel | HIGH STOCK LEVEL | number | Overstock alert threshold. |
| dailyAvg | DAILY AVG CONSUMPTION | number | Used to estimate days-of-stock-remaining. |

### materialsupplyform.php
**Purpose:** Records (or edits) a material supply transaction — raw material received from a vendor/customer plus resulting in-process/finished quantities.

| Field | Label | Type | Purpose |
|---|---|---|---|
| msSource | SOURCE * | select | Vendor, Customer, or custom source; supports quick-add. |
| msPartyVendor | VENDOR (if source is Vendor) | select | Relevant when SOURCE = Vendor. |
| msPartyCustomer | CUSTOMER (if source is Customer) | select | Relevant when SOURCE = Customer (e.g. job-work). |
| msMaterial | MATERIAL * | text | e.g. "Steel Round Bar 40mm". |
| msUnit | UNIT | text | Defaults to "Kg". |
| msDate | DATE | date | Date received. |
| msSuppliedQty | MATERIAL SUPPLY QTY * | number | Total quantity supplied. |
| msProductQty | PRODUCT QTY | number | Quantity converted to in-process product so far. |
| msFinishedQty | FINISHED GOODS QTY | number | Quantity converted to finished goods so far. |
| msRemarks | REMARKS | text | Free-text notes. |

### outsourcepoform.php
**Purpose:** Creates a new outsourced recycling purchase order — material sent to a recycle vendor at an agreed rate.

| Field | Label | Type | Purpose |
|---|---|---|---|
| opoVendor | RECYCLE VENDOR | select | Vendors filtered to ones whose material field contains "recycl". |
| opoQty | QTY SENT (Kg) | number | Quantity sent for recycling. |
| opoRate | RATE (₹/Kg) | number | Agreed rate per Kg. |

### componentform.php
**Purpose:** Creates or edits a customer-specific component/part master record (drawing, material, dimensions).

| Field | Label | Type | Purpose |
|---|---|---|---|
| cmpName | COMPONENT / PART NAME * | text | Required, max 150 chars. |
| cmpCustomer | CUSTOMER * | select | Required — customer this component belongs to. |
| cmpDrawing | DRAWING NO. | text | Engineering drawing number/revision. |
| cmpMaterial | MATERIAL | text | e.g. "Steel Round Bar 40mm". |
| cmpDiameter / cmpLength / cmpWeight | DIAMETER (mm) / LENGTH (mm) / WEIGHT (Kg) | number | Physical dimensions, 0–99999999. |
| cmpTolerance | TOLERANCE | text | e.g. "±0.05mm". |
| cmpRemarks | SPECIFICATION / REMARKS | textarea | Additional specification notes, max 5000 chars. |

Standard server POST (not AJAX) — server validates and re-renders on error.

---

## Forms — Production

### jobcardform.php
**Purpose:** Creates a new production job card (forging companies only), linked to a sale order.

| Field | Label | Type | Purpose |
|---|---|---|---|
| jcSO | SALE ORDER * | select | Sale order this job card is created for; shows order id, item, qty, customer. |

Restricted to forging-type companies. JS-intercepted submit to `/api/jobcards.php`.

### productionbatchform.php
**Purpose:** Creates a new plastic-molding production batch linked to a sale order.

| Field | Label | Type | Purpose |
|---|---|---|---|
| pbSO | SALE ORDER | select | Sale order this batch fulfills. |
| pbBom | BOM (Kg per Pc) | number | Kg of raw material consumed per piece produced, used to plan/track material usage. |

Only available for "plastic"-type companies; server auto-generates batch id and sets target quantity from the SO's quantity.

### processtypeform.php
**Purpose:** Creates or edits a "process type" (manufacturing operation category, e.g. CNC Polish) used in machine/cycle-time setup.

| Field | Label | Type | Purpose |
|---|---|---|---|
| ptId | (hidden) | hidden | Present when editing. |
| ptName | PROCESS TYPE NAME * | text | Must be unique, ≤150 chars. |
| ptExpected | EXPECTED / HOUR (Pcs) | number | Baseline expected output/hour, used as the baseline for the Cycle Time Report. |

Plain server-rendered POST.

### machineform.php
**Purpose:** Adds or edits a machine record in the machine master list.

| Field | Label | Type | Purpose |
|---|---|---|---|
| mId | (hidden) | hidden | Present when editing. |
| mName | MACHINE NAME * | text | Required, must be unique within the company (case-insensitive). |
| mType | TYPE * | select | Machine category, from `CORE_MACHINE_TYPES`. |
| mStatus | STATUS | select | Running or Idle. |
| mOpNo | DEFAULT OPERATION NO. (Machining only) | select | Default operation sequence number, only meaningful when type = Machining. |

Traditional POST-back; re-renders with entered values on validation error.

### recorddispatchform.php
**Purpose:** Records the dispatch of finished goods for a job card that has cleared Final Inspection.

| Field | Label | Type | Purpose |
|---|---|---|---|
| dispatchJcId | (hidden) | hidden | Job card being dispatched. |
| (readonly displays) | CUSTOMER NAME / PRODUCT NAME / DRAWING NUMBER | text (readonly) | Context only, derived from the linked sale order/component. |
| rdPartName | PART NAME | text | Editable, defaults from the component or last inspection entry. |
| rdDate | DATE | date | Dispatch date. |
| rdMachine | MACHINE | select | From machines that have logged production. |
| rdQty | QTY DISPATCHED | number | Defaults to qty available (passed Final Inspection minus already dispatched). |
| rdVehicle | VEHICLE NO. * | text | Required. |
| rdDriver | DRIVER NAME | text | Driver's name. |

Plain server POST; validates qty > 0 and appends a Dispatch stage entry.

### completereworkform.php
**Purpose:** Finalizes a rework entry — records recovered/scrapped units and routes recovered quantity back into the originating production record.

| Field | Label | Type | Purpose |
|---|---|---|---|
| reworkCompleteId | (hidden) | hidden | Rework entry being completed. |
| rcQtyRecovered | QTY RECOVERED (OK) | number | Added back into production; capped at the qty originally sent for rework. |
| rcQtyScrapped | QTY SCRAPPED (Not Recoverable) | number | Defaults to 0. |
| rcNotes | COMPLETION NOTES | text | Optional notes on the outcome. |

Server validates recovered+scrapped ≤ original qty, then appends an inspection/finishing entry to the job card or plastic batch inside a DB transaction, guarding against double-completion.

---

## Forms — HR / Payroll

### empform.php
**Purpose:** Creates or edits an employee master record, including payroll bank details and attachments.

| Field | Label | Type | Purpose |
|---|---|---|---|
| name | NAME * | text | Employee's full name. |
| dept | DEPARTMENT | select | From `hrms_departments()`, editable list. |
| desig | DESIGNATION | text | e.g. "CNC Operator". |
| shift | SHIFT | select | From `shiftPatterns`, shows start/end time. |
| phone | PHONE | text | Contact number. |
| doj | DATE OF JOINING | date | Join date. |
| salary | MONTHLY SALARY (₹) | number | Used for payroll. |
| bioId | BIOMETRIC DEVICE USER ID | text | Matches attendance punches to this employee. |
| bankName / bankBranch / bankAcc / bankIfsc / bankHolder | BANK NAME / BRANCH / ACCOUNT NUMBER / IFSC CODE / ACCOUNT HOLDER NAME | text | Payroll bank details; holder name defaults to employee name if blank. |
| attachments[] | Attachments (ID Proof, Certificates, Photos etc.) | file (multiple) | ≤2MB each; added on top of any existing files when editing. |

Files sent as base64 JSON (not multipart) via `/api/employees.php`.

### shiftform.php
**Purpose:** Creates or edits a work shift pattern used for scheduling attendance.

| Field | Label | Type | Purpose |
|---|---|---|---|
| name | SHIFT NAME | text | e.g. "General 12hr". |
| start | START TIME | time | Defaults to 08:00. |
| end | END TIME | time | Defaults to 20:00. |
| hours | DURATION (hrs) | number | Defaults to 12; used elsewhere for salary/OT calculations as the standard shift length. |

*(See also [advanceform.php](#forms--accounts--finance), [repayadvanceform.php](#forms--accounts--finance), and [salaryform.php](#forms--accounts--finance) above — all HR-adjacent but grouped under Accounts & Finance since they're money-movement forms.)*

---

## Forms — Stock & Assets

### finishedform.php
**Purpose:** Creates or edits a finished-goods inventory item, including stock levels.

| Field | Label | Type | Purpose |
|---|---|---|---|
| name | PRODUCT NAME * | text | Product name. |
| unit | UNIT * | text | e.g. "Pcs". |
| currentStock | CURRENT STOCK * | number | On-hand quantity. |
| lowStockLevel | LOW STOCK LEVEL | number | Low-stock alert threshold. |
| highStockLevel | HIGH STOCK LEVEL | number | Overstock alert threshold. |

### toolform.php
**Purpose:** Creates or edits a cutting/machine tool item, tracking stock levels and tool-life usage.

| Field | Label | Type | Purpose |
|---|---|---|---|
| name | TOOL NAME * | text | e.g. "Carbide Insert CNMG120408". |
| category | CATEGORY | select | From `STOCK_TOOL_CATEGORIES`. |
| machineType | MACHINE TYPE | select | CNC / VMC / General (default General). |
| unit | UNIT | text | Defaults to "Pcs". |
| currentStock | CURRENT STOCK * | number | On-hand quantity. |
| lowStockLevel | LOW STOCK LEVEL * | number | Low-stock threshold. |
| highStockLevel | HIGH STOCK LEVEL | number | Reorder/max-stock threshold. |
| ratedLifeHours | RATED LIFE (Hours) | number | Expected life before replacement is due. |
| usedLifeHours | USED LIFE (Hours) | number | Hours already used, tracked against rated life. |

### assetcategoryform.php
**Purpose:** Creates a new category used to classify fixed assets.

| Field | Label | Type | Purpose |
|---|---|---|---|
| name | CATEGORY NAME | text | e.g. "Safety Equipment". |

### assetform.php
**Purpose:** Creates or edits a fixed/company asset record (machinery, equipment) including assignment, dates, value, and attachments.

| Field | Label | Type | Purpose |
|---|---|---|---|
| name | ASSET NAME * | text | e.g. "CNC-02". |
| categoryId | CATEGORY | select | From `assetCategories`, with inline quick-add. |
| shop | SHOP | select | Location group the asset sits in. |
| location | LOCATION | text | e.g. "Bay 3". |
| value | VALUE (₹) | number | Defaults to 100000. |
| status | STATUS | select | Active / Under Maintenance / Retired. |
| assignedTo | ASSIGNED TO | select | Active employee, or "Unassigned". |
| purchaseDate | PURCHASE DATE | date | Defaults to today. |
| warrantyExpiry | WARRANTY EXPIRY | date | Warranty end date. |
| amcDueDate | AMC / SERVICE DUE DATE | date | Next AMC/service due date. |
| billCopy | (Machine Bill Copy upload) | file | Purchase bill, PDF/image ≤2MB, tagged "bill". |
| remove[] | "Remove" checkbox (bill copy) | checkbox | Marks existing bill-copy attachment for removal. |
| attachments[] | (Attachments upload) | file (multiple) | Additional files (warranty card, photos), ≤2MB each. |
| remove[] | "Remove" checkbox (per attachment) | checkbox | Marks a specific existing attachment for removal. |

Uploading a new bill copy auto-replaces the old one even without checking "Remove".

---

## Forms — Compliance & Settings

### ewaybillform.php
**Purpose:** Creates or edits a GST E-Way Bill linked to a specific sales invoice.

| Field | Label | Type | Purpose |
|---|---|---|---|
| invoiceId | INVOICE * | select | Step 1: pick an open invoice (no active e-way bill yet). |
| id | (hidden) | hidden | E-way bill's record id, when editing. |
| docType / docNo / docDate | DOCUMENT TYPE / NO. / DATE | select / text / date | Source document reference. |
| subSupplyType | SUB SUPPLY TYPE * | select | Sub-category of the supply transaction. |
| fromName / fromGstin / fromAddr / fromPlace / fromPincode / fromState | Bill From / Dispatch From fields * | text/select | Supplier details, prefilled from company info. |
| toName / toGstin / toAddr / toPlace / toPincode / toState | Bill To / Ship To fields * | text/select | Recipient details, prefilled from the invoice/customer. |
| itemDesc / hsn | PRODUCT / DESCRIPTION, HSN CODE * | text | Goods being transported. |
| qty / unit | QUANTITY / UNIT * | number/select | Shipped quantity and unit. |
| taxableValue / gstRate | TAXABLE VALUE / GST RATE * | number | Drives an auto-calculated Total Invoice Value field. |
| transMode | MODE * | select | Road/rail/air/ship. |
| distance | APPROX. DISTANCE (KM) * | number | Determines validity period (1 day/200km). |
| vehicleNo / vehicleType | VEHICLE NO. / TYPE | text/select | Vehicle registration and regular/over-dimensional type. |
| transporterName / transporterId | TRANSPORTER NAME / ID (GSTIN) | text | Transport agent details. |
| transDocNo / transDocDate | TRANSPORT DOC NO. / DATE | text/date | Required for rail/air/ship. |
| submit | (hidden button value) | hidden | "Save" vs "Save & Generate" — whether to just save as pending or also call the government API. |

Two-step flow: pick invoice → full form pre-filled via `ewb_prefill()`. Only "pending" e-way bills can be edited.

### companyeditform.php
**Purpose:** Edits an existing company's profile (multi-company system).

| Field | Label | Type | Purpose |
|---|---|---|---|
| companyId | (hidden) | hidden | Identifies which company record to update. |
| companyLogo | COMPANY LOGO | file | PNG/JPG/GIF/WEBP ≤2MB, stored as base64. |
| editCompanyName | COMPANY NAME | text | Display name. |
| (disabled, no name) | CODE | text (disabled) | Immutable short code, shown but never submitted. |
| editCompanyContact | CONTACT PERSON | text | Owner/chief executive contact. |
| editCompanyGstin | GSTIN | text | Uppercased server-side. |
| editCompanyPhone | PHONE | text | Contact number. |
| editCompanyEmail | EMAIL | email | Contact email. |
| editCompanyAddress | ADDRESS | textarea | Postal address. |
| editCompanyTagline | TAGLINE / BUSINESS LINE | text | e.g. "Manufacturers of Steel Forgings & CNC Machining". |

Standard multipart POST back to the same page; live logo preview via JS before submit.
