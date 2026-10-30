<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
require_login();

layout_start('settings');
$companies = user_companies();
$p = paginate($companies);
?>
    <div class="page-head"><div><h3>Company Settings</h3><div class="desc">Manage profile details for each company — logo, GSTIN, address, contact info</div></div></div>
    <div class="card-pp card-flush">
      <table class="pp-table company-table">
        <thead><tr><th style="width:4%">S.No</th><th>Logo</th><th>Company Name</th><th>Code</th><th>GSTIN</th><th>Phone</th><th>Email</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($p['rows'] as $i => $c): ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
            <td><?php if (!empty($c['logo'])): ?><img class="company-logo" src="<?= h($c['logo']) ?>" alt=""><?php else: ?><div class="company-logo company-logo-fallback" style="background:<?= h(($c['color'] ?? '') ?: '#78716c') ?>"><?= h($c['code']) ?></div><?php endif; ?></td>
            <td>
              <div style="font-weight:700"><?= h($c['name']) ?></div>
              <?php if (!empty($c['tagline'])): ?><div style="font-size:11px;color:var(--pp-stone-500);margin-top:2px"><?= h($c['tagline']) ?></div><?php endif; ?>
            </td>
            <td class="mono"><?= h($c['code']) ?></td>
            <td class="mono"><?= h($c['gstin'] ?? '') ?></td>
            <td class="mono"><?= h(($c['phone'] ?? '') ?: '-') ?></td>
            <td><?= h(($c['email'] ?? '') ?: '-') ?></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View', 'icon' => 'fa-eye', 'href' => url('companydetail', ['id' => $c['id']])],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('companyeditform', ['companyEditId' => $c['id']])],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; if (!$p['rows']): ?>
          <tr><td colspan="8"><?= empty_state('No companies') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= pager_html($p) ?>
    </div>
<?php layout_end();
