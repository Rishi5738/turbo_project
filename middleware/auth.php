<?php
/**
 * Session guards. Loaded by includes/bootstrap.php.
 *
 *   require_login();   // any signed-in user, else redirect to login.php
 *   require_role('admin', 'accounts');
 *   can_access_view('invoices')   // is this page inside the user's sidebar?
 */

function current_user_id(): ?string {
    return $_SESSION['userId'] ?? null;
}

function current_user_role(): ?string {
    return $_SESSION['role'] ?? null;
}

function current_user_name(): string {
    return $_SESSION['userName'] ?? '';
}

function is_logged_in(): bool {
    return !empty($_SESSION['userId']);
}

function require_login(): void {
    if (!is_logged_in()) {
        redirect(BASE_URL . '/login.php');
    }
}

/** Only the listed roles may continue; others are sent to the dashboard with a message. */
function require_role(string ...$roles): void {
    require_login();
    if (!in_array(current_user_role(), $roles, true)) {
        flash('error', 'You do not have access to that page.');
        redirect(url('dashboard'));
    }
}

/** Which sidebar item a page belongs to (so child pages inherit their parent's access + highlight). */
function active_nav_id(string $view): string {
    if (str_starts_with($view, 'saleorder')) return 'saleorders';
    if (str_starts_with($view, 'purchaseorder') || str_starts_with($view, 'po')) return 'purchaseorders';
    if (str_starts_with($view, 'customer')) return 'customers';
    if (str_starts_with($view, 'invoice') || $view === 'editbillnoform') return 'invoices';
    if (str_starts_with($view, 'vendorpayment')) return 'vendorpayments';
    if (str_starts_with($view, 'payment')) return 'payments';
    if (str_starts_with($view, 'jobcard')) return 'jobcards';
    if (str_starts_with($view, 'materialsupply')) return 'materialsupply';
    if (str_starts_with($view, 'asset')) return 'assets';
    if (str_starts_with($view, 'expense')) return 'expenses';
    if (str_starts_with($view, 'emp')) return 'employees';
    if (str_starts_with($view, 'ewaybill')) return 'ewaybill';
    if (str_starts_with($view, 'shift')) return 'shifts';
    if (str_starts_with($view, 'salary')) return 'salary';
    if (str_starts_with($view, 'return') || str_starts_with($view, 'debitnote')) return 'returns';
    if (str_starts_with($view, 'dc')) return 'dc';
    if (in_array($view, ['finishedform', 'toolform', 'rawmaterialdetail', 'finisheditemdetail', 'tooldetail'], true)) return 'inventory';
    if ($view === 'materialform') return 'materials';
    if (in_array($view, ['journalentryform', 'accountheadform', 'openingbalanceform'], true)) return 'ledger';
    if (in_array($view, ['advanceform', 'repayadvanceform'], true)) return 'attendance';
    if (str_starts_with($view, 'report') && $view !== 'reports') return 'reportmaster';
    if ($view === 'outsourcepoform') return 'outsourcepo';
    if ($view === 'vendorform') return 'vendors';
    if ($view === 'componentform') return 'components';
    if ($view === 'reminderform') return 'reminders';
    if ($view === 'completereworkform') return 'rework';
    if ($view === 'companyeditform' || $view === 'companydetail') return 'settings';
    if (str_starts_with($view, 'machine') || $view === 'processtypeform') return 'machinemaster';
    return $view;
}

/** Views every signed-in role may open regardless of the sidebar (linked from other screens). */
const SHARED_VIEWS = ['dashboard', 'customers', 'vendors', 'components', 'readyfordispatch', 'recorddispatchform'];

function can_access_view(string $view): bool {
    $role = current_user_role();
    $nav = active_nav_id($view);
    if ($role === 'admin' || in_array($view, SHARED_VIEWS, true) || in_array($nav, SHARED_VIEWS, true)) return true;
    foreach (nav_for_role($role) as $sec) {
        foreach ($sec['items'] as $it) {
            if ($it['id'] === $nav) return true;
        }
    }
    return false;
}
