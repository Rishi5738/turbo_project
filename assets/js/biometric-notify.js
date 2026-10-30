/**
 * Site-wide biometric punch notifier.
 * Polls api/biometric-notify.php every 5 seconds from any page.
 * On a new punch: plays a beep + shows a toast + updates the
 * #bioLiveFeed panel on the Attendance Daily tab (if present).
 */
(function () {
  var BASE        = window.APP_BASE_URL || '';
  var STORAGE_KEY = 'bioNotifyLastId';
  var POLL_MS     = 5000;   // 5 seconds
  var inFlight    = false;

  /* ── helpers ─────────────────────────────── */
  function lastSeenId() {
    var v = parseInt(localStorage.getItem(STORAGE_KEY) || '0', 10);
    return isNaN(v) ? 0 : v;
  }

  /* ── sound ───────────────────────────────── */
  function beep(direction) {
    try {
      var ctx = new (window.AudioContext || window.webkitAudioContext)();
      var o   = ctx.createOscillator();
      var g   = ctx.createGain();
      o.type  = 'sine';
      // IN: low→high  OUT: high→low
      if (direction === 'in') {
        o.frequency.setValueAtTime(660, ctx.currentTime);
        o.frequency.setValueAtTime(880, ctx.currentTime + 0.12);
      } else {
        o.frequency.setValueAtTime(880, ctx.currentTime);
        o.frequency.setValueAtTime(550, ctx.currentTime + 0.12);
      }
      g.gain.setValueAtTime(0.001, ctx.currentTime);
      g.gain.exponentialRampToValueAtTime(0.30,  ctx.currentTime + 0.02);
      g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.32);
      o.connect(g).connect(ctx.destination);
      o.start();
      o.stop(ctx.currentTime + 0.35);
    } catch (e) { /* blocked by autoplay policy or no audio */ }
  }

  /* ── toast ───────────────────────────────── */
  function toastContainer() {
    var el = document.querySelector('.pp-toasts');
    if (!el) {
      el = document.createElement('div');
      el.className = 'pp-toasts';
      el.setAttribute('role', 'status');
      el.setAttribute('aria-live', 'polite');
      document.body.appendChild(el);
    }
    return el;
  }

  function showToast(ev) {
    var isIn  = ev.direction === 'in';
    var label = isIn ? 'Punch In' : 'Punch Out';
    var div   = document.createElement('div');
    div.className = 'pp-toast pp-toast-' + (isIn ? 'success' : 'error');
    div.innerHTML =
      '<i class="fa-solid fa-fingerprint pp-toast-icon"></i>' +
      '<div class="pp-toast-body">' +
        '<div class="pp-toast-title">' + label + '</div>' +
        '<div class="pp-toast-msg"></div>' +
      '</div>' +
      '<button type="button" class="pp-toast-x" aria-label="Close"' +
        ' onclick="this.parentNode.remove()">' +
        '<i class="fa-solid fa-xmark"></i></button>' +
      '<span class="pp-toast-bar"></span>';
    div.querySelector('.pp-toast-msg').textContent = ev.name + ' — ' + ev.time;
    toastContainer().appendChild(div);
    setTimeout(function () { if (div.parentNode) div.remove(); }, 5500);
  }

  /* ── live feed panel (Attendance Daily tab) ─ */
  function pushToFeed(ev) {
    var feed = document.getElementById('bioLiveFeed');
    if (!feed) return;

    // remove the placeholder
    var empty = feed.querySelector('.bio-feed-empty');
    if (empty) empty.remove();

    var isIn  = ev.direction === 'in';
    var label = isIn ? 'IN' : 'OUT';
    var color = isIn ? 'var(--pp-green)' : 'var(--pp-red)';
    var icon  = isIn ? 'fa-arrow-right-to-bracket' : 'fa-arrow-right-from-bracket';
    var dateStr = ev.date ? (' · ' + ev.date) : '';

    var row = document.createElement('div');
    row.className = 'bio-feed-row';
    row.style.cssText =
      'display:flex;align-items:center;gap:10px;padding:10px 16px;' +
      'border-bottom:1px solid var(--pp-stone-100);animation:ppToastIn .25s ease-out';
    row.innerHTML =
      '<i class="fa-solid ' + icon + '" style="color:' + color + ';font-size:15px;flex:none"></i>' +
      '<span style="flex:1;font-weight:600;font-size:13px">' + _esc(ev.name) + '</span>' +
      '<span class="badge-pp ' + (isIn ? 'badge-green' : 'badge-red') + '"' +
        ' style="font-size:11px;padding:2px 8px">' + label + '</span>' +
      '<span style="font-size:12px;color:var(--pp-stone-500);flex:none">' +
        _esc(ev.time) + _esc(dateStr) + '</span>';

    feed.insertBefore(row, feed.firstChild);

    // keep max 20 rows
    var rows = feed.querySelectorAll('.bio-feed-row');
    if (rows.length > 20) rows[rows.length - 1].remove();

    // flash the +1 badge
    var badge = document.getElementById('bioFeedBadge');
    if (badge) {
      badge.textContent = '+1';
      badge.style.display = 'inline-block';
      setTimeout(function () { badge.style.display = 'none'; }, 3000);
    }
  }

  /* update "last checked" timestamp in the feed header */
  function updateLastChecked() {
    var el = document.getElementById('bioLastChecked');
    if (!el) return;
    var now = new Date();
    var hh  = String(now.getHours()).padStart(2, '0');
    var mm  = String(now.getMinutes()).padStart(2, '0');
    var ss  = String(now.getSeconds()).padStart(2, '0');
    el.textContent = 'last checked ' + hh + ':' + mm + ':' + ss;
  }

  function _esc(s) {
    return String(s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  /* ── poll ────────────────────────────────── */
  function done() { inFlight = false; }   // shared finally-equivalent

  function poll() {
    if (inFlight || document.hidden) { updateLastChecked(); return; }
    inFlight = true;
    fetch(BASE + '/api/biometric-notify.php?since=' + lastSeenId(),
      { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        updateLastChecked();
        if (!data) { done(); return; }
        (data.events || []).forEach(function (ev) {
          beep(ev.direction);
          showToast(ev);
          pushToFeed(ev);
          if (typeof window.bioOnNewPunch === 'function') window.bioOnNewPunch(ev);
        });
        if (data.lastId) localStorage.setItem(STORAGE_KEY, String(data.lastId));
        done();
      }, function () { updateLastChecked(); done(); });   // catch equivalent
  }

  /* ── boot ────────────────────────────────── */
  function startPolling() {
    poll();
    setInterval(poll, POLL_MS);
  }

  if (!localStorage.getItem(STORAGE_KEY)) {
    // First visit: baseline so we don't replay old history
    fetch(BASE + '/api/biometric-notify.php?baseline=1', { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { localStorage.setItem(STORAGE_KEY, String(d ? d.lastId : 0)); },
            function ()  { localStorage.setItem(STORAGE_KEY, '0'); })
      .then(startPolling, startPolling);
  } else {
    startPolling();
  }
})();
