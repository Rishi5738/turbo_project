<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
core_guard('settings');

$c = null;
foreach (user_companies() as $uc) if ($uc['id'] === get('id')) $c = $uc;
if (!$c) {
    flash_error('Company not found');
    redirect(url('settings'));
}
layout_start('settings');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h(url('settings')) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3><?= h($c['name']) ?></h3><div class="desc"><?= h(($c['tagline'] ?? '') ?: 'Company profile') ?></div></div>
      </div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(url('companyeditform', ['companyEditId' => $c['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit</a></div>
    </div>
    <div class="card-pp">
      <div class="d-flex align-items-center gap-3 mb-3">
        <?php if (!empty($c['logo'])): ?><img class="company-logo" src="<?= h($c['logo']) ?>" alt="" style="width:72px;height:72px"><?php else: ?><div class="company-logo company-logo-fallback" style="width:72px;height:72px;font-size:18px;background:<?= h(($c['color'] ?? '') ?: '#78716c') ?>"><?= h($c['code']) ?></div><?php endif; ?>
      </div>
      <div class="row g-3" style="font-size:13px">
        <div class="col-6"><b>Company Name:</b> <?= h($c['name']) ?></div>
        <div class="col-6"><b>Code:</b> <span class="mono"><?= h($c['code']) ?></span></div>
        <div class="col-6"><b>Contact Person:</b> <?= h(($c['contactPerson'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>GSTIN:</b> <span class="mono"><?= h(($c['gstin'] ?? '') ?: '-') ?></span></div>
        <div class="col-6"><b>Phone:</b> <?= h(($c['phone'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Email:</b> <?= h(($c['email'] ?? '') ?: '-') ?></div>
        <div class="col-12"><b>Address:</b> <?= nl2br(h(($c['address'] ?? '') ?: '-')) ?></div>
      </div>
    </div>
<?php layout_end();
