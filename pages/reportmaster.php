<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
require_login();
layout_start('reportmaster');
$isForge = (current_company()['type'] ?? '') === 'forging';
?>
    <div class="page-head"><div><h3>Report Master</h3><div class="desc"><?= h(current_company()['name']) ?> &middot; all production &amp; quality reports in one place</div></div></div>
    <div class="card-pp">
      <?= core_report_cards($isForge) ?>
    </div>
<?php layout_end();
