/**
 * Notification bell: polls api/notifications.php every 30s and refreshes the badge count +
 * dropdown panel in place, so new/updated records (new customers, orders, invoices, payments,
 * warranty/stock alerts, sale order & purchase order reminders, pending payments, ...) show up
 * without a page reload. Markup/classes mirror includes/navbar.php's server-rendered version
 * exactly, so nothing visually changes.
 *
 * Read state is persisted server-side (table `notifications`): clicking an individual
 * notification marks just that one as read on the server and decreases the badge count by one;
 * opening the bell alone never changes the count. Read notifications stay listed (dimmed) so
 * there's a visual history, and the state survives logins/page reloads/other browsers.
 */
(function () {
  var BASE    = window.APP_BASE_URL || '';
  var POLL_MS = 30000;
  var bell    = document.getElementById('notifBell');
  if (!bell) return;
  var badge    = document.getElementById('notifBellBadge');
  var panel    = document.getElementById('notifBellPanel');
  var inFlight = false;

  function csrfToken() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) return meta.getAttribute('content') || '';
    var input = document.querySelector('input[name="csrf"]');
    return input ? input.value : '';
  }

  function esc(s) {
    var d = document.createElement('div');
    d.textContent = (s === null || s === undefined) ? '' : String(s);
    return d.innerHTML;
  }

  function setBadge(n) {
    if (!badge) return;
    if (n > 0) {
      badge.textContent = n > 9 ? '9+' : String(n);
      badge.style.display = '';
    } else {
      badge.style.display = 'none';
    }
  }

  function postAction(body) {
    return fetch(BASE + '/api/notifications.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
      body: JSON.stringify(body)
    }).then(function (r) { return r.ok ? r.json() : null; });
  }

  if (panel) {
    panel.addEventListener('click', function (e) {
      var markAll = e.target.closest ? e.target.closest('#notifMarkAll') : null;
      if (markAll) {
        postAction({ action: 'mark_all' }).then(function (data) {
          Array.prototype.forEach.call(panel.querySelectorAll('.notif-bell-item'), function (a) {
            a.classList.add('is-read');
            var dot = a.querySelector('.notif-bell-item-dot');
            if (dot) dot.remove();
          });
          setBadge(data ? data.count : 0);
          if (markAll.parentNode) markAll.parentNode.remove();
        });
        return;
      }

      var a = e.target.closest ? e.target.closest('.notif-bell-item') : null;
      if (!a || a.classList.contains('is-read')) return;
      var id = a.getAttribute('data-id');
      if (!id) return;
      e.preventDefault();
      var href = a.getAttribute('href');
      postAction({ action: 'mark_read', id: id }).then(function (data) {
        setBadge(data ? data.count : 0);
        if (href) window.location.href = href;
      }, function () {
        if (href) window.location.href = href;
      });
    });
  }

  function render(data) {
    if (!panel) return;
    var open = bell.hasAttribute('open');
    if (open) return; // don't rewrite the panel out from under an open menu / hovered item
    var items = data.items || [];
    var html = '';
    if (data.count > 0) {
      html += '<div class="notif-bell-actions"><button type="button" class="notif-bell-markall" id="notifMarkAll">Mark all as read</button></div>';
    }
    items.forEach(function (it) {
      html += '<a class="notif-bell-item' + (it.isRead ? ' is-read' : '') + '" href="' + esc(it.link) + '" data-id="' + esc(it.id) + '">' +
        '<div class="notif-bell-item-top">' +
          '<span class="notif-bell-item-name">' + esc(it.title) + '</span>' +
          '<span class="notif-bell-item-time">' + esc(it.timeAgo) + '</span>' +
          (it.isRead ? '' : '<span class="notif-bell-item-dot" aria-hidden="true"></span>') +
        '</div>' +
        '<div class="notif-bell-item-sub">' + esc(it.message) + '</div>' +
      '</a>';
    });
    if (!items.length) html = '<div class="notif-bell-empty">No notifications right now.</div>';
    panel.innerHTML = html;
    setBadge(data.count || 0);
  }

  function poll() {
    if (inFlight || document.hidden || bell.hasAttribute('open')) return;
    inFlight = true;
    fetch(BASE + '/api/notifications.php', { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) { if (data) render(data); inFlight = false; },
            function () { inFlight = false; });
  }

  setInterval(poll, POLL_MS);
})();
