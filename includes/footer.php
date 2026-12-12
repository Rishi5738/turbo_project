<?php
/** Shared page footer. (The app runs without any JavaScript.) */
?>
<script src="<?= h(asset('js/ajax-forms.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/ajax-forms.js') ?>"></script>
<script src="<?= h(asset('js/back-nav.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/back-nav.js') ?>"></script>
<script src="<?= h(asset('js/select.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/select.js') ?>"></script>
<script src="<?= h(asset('js/multiselect.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/multiselect.js') ?>"></script>
<script src="<?= h(asset('js/machinepicker.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/machinepicker.js') ?>"></script>
<script src="<?= h(asset('js/filepreview.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/filepreview.js') ?>"></script>
<script src="<?= h(asset('js/filepicker.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/filepicker.js') ?>"></script>
<script src="<?= h(asset('js/datepicker.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/datepicker.js') ?>"></script>
<script src="<?= h(asset('js/biometric-notify.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/biometric-notify.js') ?>"></script>
<script src="<?= h(asset('js/notif-bell.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/notif-bell.js') ?>"></script>
<script src="<?= h(asset('js/form-validate.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/form-validate.js') ?>"></script>
<script src="<?= h(asset('js/live-search.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/live-search.js') ?>"></script>
<script src="<?= h(asset('js/confirm-modal.js')) ?>?v=<?= filemtime(APP_ROOT . '/assets/js/confirm-modal.js') ?>"></script>
<!-- Shared confirmation popup (used by action_menu() 'post' items with a 'confirm' message, e.g. Delete) -->
<div id="ppConfirmModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.6);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px)">
  <div class="card-pp" style="max-width:440px;width:92%;margin:auto;box-shadow:0 20px 40px rgba(0,0,0,0.25);border-radius:12px;padding:24px;background:#FFFFFF;border:1px solid #E5E5E4;animation:ppModalPopIn .18s ease-out">
    <div class="d-flex align-items-center justify-content-between mb-3 pb-2" style="border-bottom:1px solid #E5E5E4">
      <h5 id="ppConfirmTitle" style="margin:0;font-size:16.5px;font-weight:700;color:#1C1917"><i class="fa-solid fa-triangle-exclamation text-danger me-2"></i>Confirm</h5>
      <button type="button" id="ppConfirmClose" style="background:none;border:none;font-size:20px;cursor:pointer;color:#78716C;line-height:1">&times;</button>
    </div>
    <p id="ppConfirmMessage" style="font-size:14px;color:#57534E;margin-bottom:20px;white-space:pre-line"></p>
    <div class="d-flex justify-content-end gap-2">
      <button type="button" id="ppConfirmCancel" class="btn btn-soft">Cancel</button>
      <button type="button" id="ppConfirmOk" class="btn btn-danger" style="background:#dc2626;border-color:#dc2626;color:#fff"><i class="fa-solid fa-trash me-1"></i>Delete</button>
    </div>
  </div>
</div>
<style>@keyframes ppModalPopIn { from { opacity:0; transform:scale(.96); } to { opacity:1; transform:scale(1); } }</style>
<script>
// Progressive enhancement, app-wide: clicking a table row opens its detail page. The target is the row's
// data-href, else the row's own "View" (eye icon) link. Clicks on links/buttons/menus behave as usual.
// Three-dot action menus (<details class="action-menu">): only one open at a time; close on outside click / Esc.
function closeMenus(except) {
  document.querySelectorAll('details.action-menu[open]').forEach(function (d) {
    if (d !== except) {
      d.removeAttribute('open');
      d.classList.remove('dropup');
      var tr = d.closest('tr');
      if (tr) tr.classList.remove('action-menu-active');
    }
  });
}
document.addEventListener('toggle', function (e) {
  if (e.target.matches && e.target.matches('details.action-menu')) {
    var tr = e.target.closest('tr');
    if (e.target.open) {
      closeMenus(e.target);
      if (tr) tr.classList.add('action-menu-active');
      var menu = e.target.querySelector('.dropdown-menu');
      if (menu) {
        var rect = e.target.getBoundingClientRect();

        // Render the menu as a viewport-fixed overlay instead of letting CSS position it relative to
        // the <summary> - a relatively/absolutely positioned menu gets clipped by any scrollable
        // ancestor (e.g. a horizontally-scrolled table), and the old workaround for that (forcing the
        // ancestor's overflow to visible while a menu is open) made a horizontally-scrolled table
        // visibly snap back to its unscrolled position the instant the menu opened. Fixed positioning
        // is never clipped and never touches the table's own scroll state, so nothing shifts.
        //
        // Position below the trigger first, then MEASURE where it actually landed and correct from
        // that - rather than estimating available space up front from heuristics (which container
        // ancestor is "the" scroll container, whether this is the last row, an assumed menu height
        // before it's even been placed, etc). Those heuristics disagreed with reality on pages whose
        // table markup didn't match the page they were written against, pinning the menu up near the
        // top of the viewport on a short list where there was plenty of room below the clicked row.
        // Measuring the real rect after placement is correct regardless of table structure.
        e.target.classList.remove('dropup');
        menu.style.setProperty('position', 'fixed', 'important');
        menu.style.setProperty('top', (rect.bottom + 4) + 'px', 'important');
        menu.style.setProperty('left', 'auto', 'important');
        menu.style.setProperty('right', (window.innerWidth - rect.right) + 'px', 'important');
        menu.style.setProperty('bottom', 'auto', 'important');
        menu.style.setProperty('margin', '0', 'important');

        var menuRect = menu.getBoundingClientRect();
        if (menuRect.bottom > window.innerHeight - 8) {
          // Doesn't fit below - flip above the trigger instead.
          var top = rect.top - menuRect.height - 4;
          if (top < 8) top = 8; // still taller than the viewport itself - pin to the top edge
          e.target.classList.add('dropup');
          menu.style.setProperty('top', top + 'px', 'important');
        }
      }
    } else {
      e.target.classList.remove('dropup');
      if (tr) tr.classList.remove('action-menu-active');
    }
  }
}, true);
document.addEventListener('click', function (e) {
  closeMenus(e.target.closest('details.action-menu'));
});
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeMenus(null); });
// Registered with capture:true so it also sees scrolling inside page containers that scroll
// independently of the window - but that same capture also sees a scroll event bubbling up from
// inside an open menu's own internal scroll (e.g. the notification bell panel's scrollable list),
// since scroll events, though they don't bubble, are still visible to capturing ancestor listeners.
// Skip closing when the scroll actually originated inside the open menu itself.
window.addEventListener('scroll', function (e) {
  if (e.target.closest && e.target.closest('details.action-menu[open]')) return;
  closeMenus(null);
}, true);
function rowTarget(tr) {
  if (tr.dataset.href) return tr.dataset.href;
  var eye = tr.querySelector('a > i.fa-eye');
  return eye ? eye.parentNode.getAttribute('href') : null;
}
document.addEventListener('click', function (e) {
  var tr = e.target.closest('table tbody tr');
  if (!tr || e.target.closest('a,button,input,select,textarea,label,form,summary,.dropdown-menu,.pp-select-panel')) return;
  var href = rowTarget(tr);
  if (href && href !== '#') window.location.href = href;
});
document.addEventListener('mouseover', function (e) {
  var tr = e.target.closest('table tbody tr');
  if (tr && tr.style.cursor === '' && rowTarget(tr)) tr.style.cursor = 'pointer';
});

// Printing a live page directly (Ctrl+P / browser "Save as PDF", not the dedicated PDF export links):
// drop the "Actions" column entirely instead of leaving an empty column. Found by matching the header
// cell's own text ("Actions"), not by position, so summary/total rows that use colspan (e.g. the ledger
// totals row) are left alone automatically — they don't have a literal cell at that column index.
var __printHiddenCells = [];
function __hideActionsColumns() {
  document.querySelectorAll('table.pp-table').forEach(function (table) {
    var headRow = table.querySelector('thead tr');
    if (!headRow) return;
    Array.prototype.forEach.call(headRow.children, function (th, idx) {
      if (th.textContent.trim().toLowerCase() !== 'actions') return;
      table.querySelectorAll('tr').forEach(function (tr) {
        var cell = tr.children[idx];
        if (cell) { cell.style.display = 'none'; __printHiddenCells.push(cell); }
      });
    });
  });
}
function __restoreActionsColumns() {
  __printHiddenCells.forEach(function (el) { el.style.display = ''; });
  __printHiddenCells = [];
}
window.addEventListener('beforeprint', __hideActionsColumns);
window.addEventListener('afterprint', __restoreActionsColumns);

// App-wide page-head icon badge: every page's .page-head gets the same orange icon badge next to its
// title (matching the sidebar icon for that section), without needing per-page markup changes.
(function () {
  var main = document.getElementById('mainContent');
  var head = document.querySelector('.page-head');
  if (!main || !head) return;
  var icon = main.getAttribute('data-page-icon');
  if (!icon || head.querySelector('.page-head-icon')) return;
  var firstChild = head.firstElementChild;
  // Skip detail/back-button page-heads (first child already starts with an icon-btn, e.g. a "back" arrow)
  // and anything already carrying its own leading icon/wrapper — only plain list-page titles get the badge.
  if (!firstChild || firstChild.classList.contains('page-head-left') || firstChild.querySelector('.icon-btn, i.fa-arrow-left')) return;
  var wrap = document.createElement('div');
  wrap.className = 'page-head-left';
  var badge = document.createElement('div');
  badge.className = 'page-head-icon';
  badge.innerHTML = '<i class="fa-solid ' + icon + '"></i>';
  firstChild.parentNode.insertBefore(wrap, firstChild);
  wrap.appendChild(badge);
  wrap.appendChild(firstChild);
})();
</script>
</body>
</html>
