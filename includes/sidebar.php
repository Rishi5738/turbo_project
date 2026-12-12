<?php
/** Sidebar navigation for the signed-in role. */
$__active = active_nav_id($GLOBALS['layout_view'] ?? 'dashboard');
$__co = current_company();
?>
<div class="sidebar" id="sidebar">
<button type="button" class="sidebar-close-btn" id="sidebarCloseBtn" aria-label="Close menu"><i class="fa-solid fa-xmark"></i></button>
<div class="sidebar-embers">
  <span style="left:18%;animation-delay:0s"></span>
  <span style="left:32%;animation-delay:1.2s"></span>
  <span style="left:10%;animation-delay:2.4s"></span>
  <span style="left:24%;animation-delay:3.6s"></span>
</div>
<div class="sidebar-brand"><?php if (!empty($__co['logo'])): ?><img src="<?php echo h($__co['logo']); ?>" style="width:30px;height:30px;flex:0 0 30px;object-fit:cover;border-radius:8px"><?php else: ?><div class="sq">TG</div><?php endif; ?><div class="brand-text"><span class="name"><?php echo h($__co['name'] ?? 'Turbo Group ERP'); ?></span><?php if (!empty($__co['code'])): ?><span class="code">(<?php echo h($__co['code']); ?>)</span><?php endif; ?></div></div>
<?php foreach (nav_for_role(current_user_role()) as $sec):
    $items = array_filter($sec['items'], function ($it) use ($__co) {
        if (!empty($it['onlyForge']) && $__co['type'] !== 'forging') return false;
        if (!empty($it['onlyPlastic']) && $__co['type'] !== 'plastic') return false;
        return true;
    });
    if (!$items) continue;
    $__hasActive = false;
    foreach ($items as $it) { if ($__active === $it['id']) { $__hasActive = true; break; } } ?>
<div class="nav-group" data-section="<?php echo h($sec['section']); ?>"<?php echo $__hasActive ? ' data-has-active="1"' : ''; ?>>
<button type="button" class="nav-section"><span><?php echo h($sec['section']); ?></span><i class="fa-solid fa-chevron-down nav-section-caret"></i></button>
<div class="nav-group-items">
<?php foreach ($items as $it):
        $badge = '';
        if ($it['id'] === 'inventory') {
            $low = count(array_filter(db_scoped('rawMaterials'), fn($r) => ($r['currentStock'] ?? 0) <= ($r['reorderLevel'] ?? 0)));
            if ($low) $badge = '<span class="nav-badge">' . $low . '</span>';
        } ?>
<a class="nav-item <?php echo $__active === $it['id'] ? 'active' : ''; ?>" href="<?php echo h(url($it['id'])); ?>"><i class="fa-solid <?php echo h($it['icon']); ?>"></i><?php echo h($it['label']); ?><?php echo $badge; ?></a>
<?php endforeach; ?>
</div>
</div>
<?php endforeach; ?>
</div>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<script>
(function () {
  var sidebar = document.getElementById('sidebar');
  if (!sidebar) return;

  // Mobile off-canvas toggle: the hamburger button lives in navbar.php, the sidebar and its
  // backdrop are here. Below the 820px breakpoint, .sidebar sits translateX(-100%) off-screen
  // (see style.css) until .open is added. Closes on backdrop click, nav-item click, or Escape so
  // picking a page or tapping outside always dismisses it rather than leaving it stuck open.
  var toggleBtn = document.getElementById('sidebarToggleBtn');
  var backdrop = document.getElementById('sidebarBackdrop');
  function openSidebar() {
    sidebar.classList.add('open');
    if (backdrop) backdrop.classList.add('show');
    if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'true');
    document.body.classList.add('sidebar-locked');
  }
  function closeSidebar() {
    sidebar.classList.remove('open');
    if (backdrop) backdrop.classList.remove('show');
    if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
    document.body.classList.remove('sidebar-locked');
  }
  if (toggleBtn) {
    toggleBtn.addEventListener('click', function () {
      if (sidebar.classList.contains('open')) closeSidebar(); else openSidebar();
    });
  }
  var closeBtn = document.getElementById('sidebarCloseBtn');
  if (closeBtn) closeBtn.addEventListener('click', closeSidebar);
  if (backdrop) backdrop.addEventListener('click', closeSidebar);
  sidebar.addEventListener('click', function (e) {
    if (e.target.closest('.nav-item')) closeSidebar();
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeSidebar();
  });
  window.addEventListener('resize', function () {
    if (window.innerWidth > 820) closeSidebar();
  });

  // Collapsible nav sections: each .nav-group's collapsed/expanded state persists across page loads
  // (full navigations, not an SPA) via localStorage, keyed by section name. The section containing the
  // current page's active nav item is always force-expanded, regardless of its stored state, so a user
  // never lands on a page whose own nav item is hidden under a collapsed section.
  var COLLAPSE_KEY = 'sidebarCollapsedSections';
  function loadCollapsed() {
    try { return JSON.parse(localStorage.getItem(COLLAPSE_KEY) || '{}'); } catch (e) { return {}; }
  }
  function saveCollapsed(map) {
    try { localStorage.setItem(COLLAPSE_KEY, JSON.stringify(map)); } catch (e) {}
  }
  var collapsedMap = loadCollapsed();
  sidebar.querySelectorAll('.nav-group').forEach(function (group) {
    var name = group.getAttribute('data-section');
    if (group.hasAttribute('data-has-active')) return;
    if (collapsedMap[name]) group.classList.add('collapsed');
  });
  sidebar.addEventListener('click', function (e) {
    var header = e.target.closest('.nav-section');
    if (!header) return;
    var group = header.closest('.nav-group');
    if (!group) return;
    group.classList.toggle('collapsed');
    var name = group.getAttribute('data-section');
    var map = loadCollapsed();
    if (group.classList.contains('collapsed')) map[name] = true; else delete map[name];
    saveCollapsed(map);
  });

  var KEY = 'sidebarScrollTop';
  var isRestoring = true;

  function restoreScroll() {
    try {
      var saved = sessionStorage.getItem(KEY);
      var active = sidebar.querySelector('.nav-item.active');
      if (saved !== null) {
        var targetY = parseInt(saved, 10);
        if (!isNaN(targetY)) sidebar.scrollTop = targetY;
      }
      if (active) {
        var sRect = sidebar.getBoundingClientRect();
        var aRect = active.getBoundingClientRect();
        if (aRect.top < sRect.top + 30 || aRect.bottom > sRect.bottom - 30) {
          active.scrollIntoView({ block: 'center', inline: 'nearest' });
          sessionStorage.setItem(KEY, String(sidebar.scrollTop));
        }
      }
    } catch (e) {}
  }

  // Restore immediately
  restoreScroll();

  // Restore across document readiness and load events
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      restoreScroll();
      setTimeout(function () {
        restoreScroll();
        isRestoring = false;
      }, 50);
    });
  } else {
    restoreScroll();
    setTimeout(function () {
      restoreScroll();
      isRestoring = false;
    }, 50);
  }

  window.addEventListener('load', function () {
    restoreScroll();
    setTimeout(function () {
      restoreScroll();
      isRestoring = false;
    }, 100);
  });

  // Save exact position whenever any nav item is clicked
  sidebar.addEventListener('click', function (e) {
    var item = e.target.closest('.nav-item');
    if (item) {
      try {
        sessionStorage.setItem(KEY, String(sidebar.scrollTop));
      } catch (err) {}
    }
  }, true);

  // Save on scroll when not in initial restoring phase
  sidebar.addEventListener('scroll', function () {
    if (isRestoring) return;
    try {
      sessionStorage.setItem(KEY, String(sidebar.scrollTop));
    } catch (e) {}
  }, { passive: true });
})();
</script>
