<?php
/** Top bar: brand, company switcher, notification bell, role chip, user + logout. */
require_once __DIR__ . '/modules/notifications.php'; // DB-backed notification bell
$__co = current_company();
$__roleLabels = ['admin' => 'Admin', 'supervisor' => 'Supervisor', 'accounts' => 'Accounts', 'hr' => 'HR'];
notifications_sweep($__co);
$__notifItems = notifications_list($__co['id'] ?? '');
$__notifCount = notifications_unread_count($__co['id'] ?? '');
?>
<div class="topbar" id="topbar">
    <button type="button" class="sidebar-toggle-btn" id="sidebarToggleBtn" aria-label="Toggle menu" aria-controls="sidebar" aria-expanded="false"><i class="fa-solid fa-bars"></i></button>
    <div class="brand brand-top"><?php if (!empty($__co['logo'])): ?><img src="<?php echo h($__co['logo']); ?>" style="width:30px;height:30px;flex:0 0 30px;object-fit:cover;border-radius:8px"><?php else: ?><div class="sq">TG</div><?php endif; ?> <span class="brand-top-label">Turbo Group ERP</span></div>
    <form method="post" action="<?php echo h(BASE_URL . '/switch-company.php'); ?>" class="company-switch-form">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="back" value="<?php echo h($_SERVER['REQUEST_URI']); ?>">
      <select class="company-switch" name="company" id="companySwitcher" onchange="this.form.submit()">
        <?php foreach (user_companies() as $co): ?>
        <option value="<?php echo h($co['id']); ?>" <?php echo $co['id'] === $__co['id'] ? 'selected' : ''; ?>><?php echo h($co['name']); ?> (<?php echo h($co['code']); ?>)</option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="company-switch-go" title="Switch company"><i class="fa-solid fa-right-left"></i></button>
    </form>
    <label class="topbar-search" for="topbarSearchInput">
      <i class="fa-solid fa-magnifying-glass"></i>
      <input type="text" id="topbarSearchInput" placeholder="Search anything...">
      <kbd>Ctrl K</kbd>
    </label>
    <div class="spacer"></div>
    <details class="action-menu notif-bell" id="notifBell">
      <summary class="notif-bell-btn" title="Notifications">
        <i class="fa-solid fa-bell"></i>
        <span class="notif-bell-badge" id="notifBellBadge" <?php echo $__notifCount ? '' : 'style="display:none"'; ?>><?php echo $__notifCount > 9 ? '9+' : $__notifCount; ?></span>
      </summary>
      <div class="dropdown-menu notif-bell-panel" id="notifBellPanel">
        <?php if ($__notifCount): ?>
        <div class="notif-bell-actions"><button type="button" class="notif-bell-markall" id="notifMarkAll">Mark all as read</button></div>
        <?php endif; ?>
        <?php foreach ($__notifItems as $__it): ?>
        <a class="notif-bell-item<?php echo $__it['isRead'] ? ' is-read' : ''; ?>" href="<?php echo h($__it['link']); ?>" data-id="<?php echo (int)$__it['id']; ?>">
          <div class="notif-bell-item-top">
            <span class="notif-bell-item-name"><?php echo h($__it['title']); ?></span>
            <span class="notif-bell-item-time"><?php echo h($__it['timeAgo']); ?></span>
            <?php if (!$__it['isRead']): ?><span class="notif-bell-item-dot" aria-hidden="true"></span><?php endif; ?>
          </div>
          <div class="notif-bell-item-sub"><?php echo h($__it['message']); ?></div>
        </a>
        <?php endforeach; ?>
        <?php if (!$__notifItems): ?><div class="notif-bell-empty">No notifications right now.</div><?php endif; ?>
      </div>
    </details>
    <div class="userbox">
      <i class="fa-solid fa-circle-user" style="font-size:18px;color:var(--pp-stone-500)"></i>
      <span><?php echo h(current_user_name()); ?></span>
      <span class="role-chip"><?php echo h(strtoupper($__roleLabels[current_user_role()] ?? '')); ?></span>
      <form method="post" action="<?php echo h(BASE_URL . '/logout.php'); ?>" class="logout-form">
        <?php echo csrf_field(); ?>
        <button type="submit" class="logout-btn" title="Logout"><i class="fa-solid fa-power-off"></i></button>
      </form>
    </div>
</div>
<script>
document.addEventListener('keydown', function (e) {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
    var el = document.getElementById('topbarSearchInput');
    if (el) { e.preventDefault(); el.focus(); }
  }
});
</script>
