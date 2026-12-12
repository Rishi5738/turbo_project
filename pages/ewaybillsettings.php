<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/ewaybill.php';
require_login();

if (current_user_role() !== 'admin') {
    flash_error('Only an administrator can change the e-way bill API settings.');
    redirect(url('ewaybill'));
}

$co = current_company();
$cfg = ewb_config();
$saved = setting_get('ewbConfig', []);
$saved = is_array($saved) ? $saved : [];

if (is_post()) {
    csrf_verify();
    $g = fn($k) => trim((string)($_POST[$k] ?? ''));
    $new = [
        'mode' => $g('mode'), 'base_url' => rtrim($g('base_url'), '/'), 'api_path' => '/' . trim($g('api_path'), '/'),
        'email' => $g('email'), 'username' => $g('username'), 'ip' => $g('ip'),
        // secrets: leave the box empty to keep what is already saved
        'password' => $g('password') !== '' ? $g('password') : (string)($saved['password'] ?? ''),
        'client_id' => $g('client_id') !== '' ? $g('client_id') : (string)($saved['client_id'] ?? ''),
        'client_secret' => $g('client_secret') !== '' ? $g('client_secret') : (string)($saved['client_secret'] ?? ''),
    ];
    $errs = [];
    if (!in_array($new['mode'], ['demo', 'sandbox', 'live'], true)) $errs[] = 'Please choose a mode';
    if ($new['mode'] !== 'demo') {
        if (!preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?$#', $new['base_url'])) $errs[] = 'API base URL must start with https:// (e.g. https://apisandbox.whitebooks.in)';
        if ($new['email'] === '' || !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) $errs[] = 'A valid GSP account email is required';
        foreach (['username' => 'E-way bill portal username', 'password' => 'E-way bill portal password', 'client_id' => 'Client ID', 'client_secret' => 'Client secret'] as $k => $lbl)
            if ($new[$k] === '') $errs[] = "$lbl is required";
    }
    foreach ($new as $k => $v) if (mb_strlen((string)$v) > 250) $errs[] = 'A value is too long (' . $k . ')';
    if ($errs) {
        foreach ($errs as $m) flash_error($m);
        $cfg = array_merge($cfg, $new);
    } else {
        setting_set('ewbConfig', $new);
        if (post('action') === 'test') {
            $cfg = ewb_config();
            [$ok, $msg] = ewb_api_auth(strtoupper((string)($co['gstin'] ?? '')));
            $ok ? flash_success('Settings saved. Connection test: authenticated with the GSP') : flash_error('Settings saved, but the connection test failed: ' . $msg);
        } else {
            flash_success('E-way bill API settings saved');
        }
        redirect(url('ewaybillsettings'));
    }
}

layout_start('ewaybill');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h(url('ewaybill')) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>E-Way Bill API Settings</h3><div class="desc"><?= h($co['name']) ?> &middot; <?= h(ewb_mode_label()) ?></div></div>
      </div>
    </div>
    <div class="card-pp mb-3" style="background:rgba(245, 158, 11, .12);border-color:rgba(245, 158, 11, .4)"><div style="font-size:12.5px;color:#FBBF24">
      <b>Demo</b> issues numbers locally (no internet call). <b>Sandbox / Live</b> send the bill to the Whitebooks GSP; you need a GSP account with your e-way bill portal API username and password enabled for GSTIN <b><?= h($co['gstin'] ?? '') ?></b>.
      Credentials are stored in this system's database and are shared by all companies.
    </div></div>
    <div class="card-pp">
      <form method="post" action="<?= h(url('ewaybillsettings')) ?>" autocomplete="off">
        <?= csrf_field() ?>
        <div class="row g-3">
          <div class="col-4"><label class="form-label">MODE *</label><select class="form-select" name="mode"><?= options_html(['demo' => 'Demo (no GSP call)', 'sandbox' => 'Sandbox (GSP test)', 'live' => 'Live (GSP production)'], $cfg['mode']) ?></select></div>
          <div class="col-4"><label class="form-label">API BASE URL</label><input class="form-control mono" name="base_url" value="<?= h($cfg['base_url']) ?>" placeholder="https://apisandbox.whitebooks.in"></div>
          <div class="col-4"><label class="form-label">API PATH</label><input class="form-control mono" name="api_path" value="<?= h($cfg['api_path']) ?>"></div>
          <div class="col-4"><label class="form-label">GSP ACCOUNT EMAIL</label><input class="form-control" name="email" value="<?= h($cfg['email']) ?>"></div>
          <div class="col-4"><label class="form-label">E-WAY BILL PORTAL USERNAME</label><input class="form-control" name="username" value="<?= h($cfg['username']) ?>"></div>
          <div class="col-4"><label class="form-label">E-WAY BILL PORTAL PASSWORD</label><input type="password" class="form-control" name="password" value="" placeholder="<?= $cfg['password'] !== '' ? '•••••••• (saved - leave blank to keep)' : '' ?>" autocomplete="new-password"></div>
          <div class="col-4"><label class="form-label">CLIENT ID</label><input type="password" class="form-control" name="client_id" value="" placeholder="<?= $cfg['client_id'] !== '' ? '•••••••• (saved - leave blank to keep)' : '' ?>" autocomplete="new-password"></div>
          <div class="col-4"><label class="form-label">CLIENT SECRET</label><input type="password" class="form-control" name="client_secret" value="" placeholder="<?= $cfg['client_secret'] !== '' ? '•••••••• (saved - leave blank to keep)' : '' ?>" autocomplete="new-password"></div>
          <div class="col-4"><label class="form-label">WHITELISTED SERVER IP</label><input class="form-control mono" name="ip" value="<?= h(($saved['ip'] ?? '') !== '' ? $saved['ip'] : '') ?>" placeholder="<?= h($cfg['ip']) ?>"></div>
        </div>
        <div class="d-flex gap-2 mt-4">
          <button class="btn btn-pp" type="submit" name="action" value="save">Save Settings</button>
          <button class="btn-soft" type="submit" name="action" value="test"><i class="fa-solid fa-plug me-1"></i>Save &amp; Test Connection</button>
          <a class="btn-soft" href="<?= h(url('ewaybill')) ?>" style="text-decoration:none">Cancel</a>
        </div>
      </form>
    </div>
<?php layout_end();
