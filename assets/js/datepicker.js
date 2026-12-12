/* Custom calendar for every <input type="date">.
   The real input stays in the DOM (visually hidden) so its yyyy-mm-dd value, min/max, forms and change
   handlers keep working. Opt out with data-native. */
(function () {
  var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  var SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var DAYS = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];
  var current = null;

  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function iso(y, m, d) { return y + '-' + pad(m + 1) + '-' + pad(d); }
  function parse(v) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || '');
    return m ? { y: +m[1], m: +m[2] - 1, d: +m[3] } : null;
  }
  function todayIso() { var t = new Date(); return iso(t.getFullYear(), t.getMonth(), t.getDate()); }

  /* data-cal-precision="month"|"year" on the <input> restricts the calendar to picking a whole
     month or year (jumps straight to the months/years grid and finalizes on that click) instead
     of a single day - used where only month/year granularity is meaningful (e.g. a dashboard
     period filter), while keeping the same orange pp-cal widget instead of a native picker. */
  function precisionOf(input) {
    var p = input.dataset.calPrecision;
    return (p === 'month' || p === 'year') ? p : 'day';
  }

  function displayText(input) {
    var p = parse(input.value);
    if (!p) return '';
    var prec = precisionOf(input);
    if (prec === 'month') return SHORT[p.m] + ' ' + p.y;
    if (prec === 'year') return String(p.y);
    return pad(p.d) + ' ' + SHORT[p.m] + ' ' + p.y;
  }

  function sync(input, btn) {
    var t = btn.querySelector('.pp-date-value');
    var txt = displayText(input);
    t.textContent = txt || input.dataset.placeholder || 'Select date';
    btn.classList.toggle('is-placeholder', !txt);
    btn.disabled = input.disabled;
  }

  function close() {
    if (!current) return;
    current.panel.remove();
    current.wrap.classList.remove('is-open');
    current = null;
  }

  function position(btn, panel) {
    var r = btn.getBoundingClientRect();
    var h = panel.offsetHeight, w = panel.offsetWidth;
    var left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8));
    panel.style.left = left + 'px';
    if (window.innerHeight - r.bottom < h + 12 && r.top > h + 12) {
      panel.style.top = (r.top - h - 6) + 'px';
    } else {
      panel.style.top = Math.max(8, Math.min(r.bottom + 6, window.innerHeight - h - 8)) + 'px';
    }
  }

  function open(input, btn, wrap) {
    if (input.disabled) return;
    close();
    var sel = parse(input.value);
    var base = sel || parse(todayIso());
    var precision = precisionOf(input);
    var view = { y: base.y, m: base.m, mode: precision === 'month' ? 'months' : (precision === 'year' ? 'years' : 'days') };
    var panel = document.createElement('div');
    panel.className = 'pp-cal';

    function go(dy, dm) {
      var total = view.y * 12 + view.m + dy * 12 + dm;
      view.y = Math.floor(total / 12);
      view.m = total % 12;
      render();
    }

    function choose(v) {
      input.value = v;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
      sync(input, btn);
      close();
      btn.focus();
    }

    function nav(label, title, fn) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'pp-cal-nav'; b.title = title; b.innerHTML = label;
      b.addEventListener('click', fn);
      return b;
    }

    function render() {
      panel.innerHTML = '';
      var head = document.createElement('div');
      head.className = 'pp-cal-head';
      head.appendChild(nav('<i class="fa-solid fa-angles-left"></i>', 'Previous year', function () { go(-1, 0); }));
      // Month-at-a-time nav only makes sense when a specific day (or month) is being picked.
      if (precision !== 'year') head.appendChild(nav('<i class="fa-solid fa-angle-left"></i>', 'Previous month', function () { go(0, -1); }));
      var title = document.createElement('div');
      title.className = 'pp-cal-title';
      function tbtn(text, mode) {
        var t = document.createElement('button');
        t.type = 'button';
        t.className = 'pp-cal-tbtn' + (view.mode === mode ? ' is-open' : '');
        t.innerHTML = '<span>' + text + '</span><i class="fa-solid fa-chevron-down"></i>';
        t.addEventListener('click', function () {
          if (precision !== 'day') return; // month/year precision: always stays on its one grid
          view.mode = view.mode === mode ? 'days' : mode;
          render(); centre();
        });
        return t;
      }
      if (precision === 'year') {
        title.appendChild(tbtn(view.y, 'years'));
      } else if (precision === 'month') {
        title.appendChild(tbtn(MONTHS[view.m] + ' ' + view.y, 'months'));
      } else {
        title.appendChild(tbtn(MONTHS[view.m], 'months'));
        title.appendChild(tbtn(view.y, 'years'));
      }
      head.appendChild(title);
      if (precision !== 'year') head.appendChild(nav('<i class="fa-solid fa-angle-right"></i>', 'Next month', function () { go(0, 1); }));
      head.appendChild(nav('<i class="fa-solid fa-angles-right"></i>', 'Next year', function () { go(1, 0); }));
      panel.appendChild(head);

      var body = document.createElement('div');
      body.className = 'pp-cal-body';
      var grid = document.createElement('div');
      grid.className = 'pp-cal-grid';
      DAYS.forEach(function (d) { var c = document.createElement('div'); c.className = 'pp-cal-dow'; c.textContent = d; grid.appendChild(c); });
      var first = new Date(view.y, view.m, 1).getDay();
      var today = todayIso();
      for (var i = 0; i < 42; i++) {
        var dt = new Date(view.y, view.m, 1 - first + i);
        var v = iso(dt.getFullYear(), dt.getMonth(), dt.getDate());
        var b = document.createElement('button');
        b.type = 'button';

        b.className = 'pp-cal-day'
          + (dt.getMonth() !== view.m ? ' is-other' : '')
          + (v === today ? ' is-today' : '')
          + (v === input.value ? ' is-selected' : '');

        b.textContent = dt.getDate();

        (function (val) { b.addEventListener('click', function () { choose(val); }); })(v);
        grid.appendChild(b);
      }
      if (view.mode === 'days') {
        body.appendChild(grid);
      } else {
        // 3 per row: months (4 rows) or years (scrollable)
        var pick = document.createElement('div');
        pick.className = 'pp-cal-pick3 pp-cal-pick-' + view.mode;
        var list = [];
        if (view.mode === 'months') {
          MONTHS.forEach(function (n, i) { list.push({ v: i, t: n.slice(0, 3), on: i === view.m }); });
        } else {
          var from = base.y - 50, to = base.y + 50;
          for (var yy = from; yy <= to; yy++) list.push({ v: yy, t: String(yy), on: yy === view.y });
        }
        list.forEach(function (it) {
          var pb = document.createElement('button');
          pb.type = 'button';
          pb.className = 'pp-cal-cell' + (it.on ? ' is-active' : '');
          pb.textContent = it.t;
          pb.addEventListener('click', function () {
            if (view.mode === 'months') view.m = it.v; else view.y = it.v;
            // Month/Year precision: picking the cell finalizes the value right away (the 1st of
            // that month, or 1 Jan of that year) instead of drilling further into a day grid.
            if (precision === 'month' && view.mode === 'months') { choose(iso(view.y, view.m, 1)); return; }
            if (precision === 'year' && view.mode === 'years') { choose(iso(view.y, 0, 1)); return; }
            view.mode = 'days';
            render();
          });
          pick.appendChild(pb);
        });
        body.appendChild(pick);
      }
      panel.appendChild(body);

      var foot = document.createElement('div');
      foot.className = 'pp-cal-foot';
      var t = document.createElement('button');
      t.type = 'button'; t.className = 'pp-cal-link';
      t.textContent = precision === 'year' ? 'This year' : (precision === 'month' ? 'This month' : 'Today');
      t.addEventListener('click', function () {
        var td = parse(today);
        choose(precision === 'year' ? iso(td.y, 0, 1) : (precision === 'month' ? iso(td.y, td.m, 1) : today));
      });
      foot.appendChild(t);
      if (!input.required) {
        var c = document.createElement('button');
        c.type = 'button'; c.className = 'pp-cal-link is-danger'; c.textContent = 'Clear';
        c.addEventListener('click', function () { choose(''); });
        foot.appendChild(c);
      }
      panel.appendChild(foot);

      if (current) position(btn, panel);
    }

    // scroll the active year into the middle of the years grid
    function centre() {
      var pk = panel.querySelector('.pp-cal-pick-years'), a = pk && pk.querySelector('.is-active');
      if (a) pk.scrollTop = a.offsetTop - pk.offsetTop - pk.clientHeight / 2 + a.offsetHeight / 2;
    }

    render();
    document.body.appendChild(panel);
    current = { panel: panel, btn: btn, wrap: wrap };
    wrap.classList.add('is-open');
    position(btn, panel);
    if (precision === 'year') centre();
  }

  function enhance(input) {
    if (input.dataset.ppDate || 'native' in input.dataset) return;
    input.dataset.ppDate = '1';
    var wrap = document.createElement('div');
    wrap.className = 'pp-date';
    if (input.getAttribute('style')) wrap.setAttribute('style', input.getAttribute('style'));
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'pp-select-btn pp-date-btn';
    btn.innerHTML = '<span class="pp-date-value"></span><i class="fa-regular fa-calendar pp-select-caret"></i>';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(btn);
    wrap.appendChild(input);
    input.classList.add('pp-select-native');
    input.tabIndex = -1;
    sync(input, btn);
    btn.addEventListener('click', function () {
      if (current && current.btn === btn) close(); else open(input, btn, wrap);
    });
    btn.addEventListener('mouseenter', function () { sync(input, btn); });
    input.addEventListener('change', function () { sync(input, btn); });
    if (input.form) input.form.addEventListener('reset', function () { setTimeout(function () { sync(input, btn); }, 0); });
    new MutationObserver(function () { sync(input, btn); }).observe(input, { attributes: true });
  }

  function scan(root) {
    Array.prototype.forEach.call((root || document).querySelectorAll('input[type="date"]'), enhance);
  }

  document.addEventListener('click', function (e) {
    if (!current) return;
    var path = e.composedPath ? e.composedPath() : [];
    if (path.indexOf(current.panel) < 0 && !current.wrap.contains(e.target) && !(e.target.closest && e.target.closest('.pp-select-panel'))) close();
  });
  document.addEventListener('keydown', function (e) {
    if (current && e.key === 'Escape') { var b = current.btn; close(); b.focus(); }
  });
  window.addEventListener('resize', close);
  window.addEventListener('scroll', function (e) {
    if (current && !current.panel.contains(e.target) && !(e.target.closest && e.target.closest('.pp-select-panel'))) close();
  }, true);

  function init() {
    scan();
    new MutationObserver(function (muts) {
      muts.forEach(function (m) {
        Array.prototype.forEach.call(m.addedNodes, function (n) {
          if (n.nodeType !== 1) return;
          if (n.matches && n.matches('input[type="date"]')) enhance(n); else scan(n);
        });
      });
    }).observe(document.body, { childList: true, subtree: true });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
