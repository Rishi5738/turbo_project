/* Multi-column picker (Machines, Process Types, etc.): single choice,
   options split into CNC | VMC | Other columns, each with its own "add" box
   and edit / delete icons on hover.
   Markup: <div class="pp-select mp" data-mpick data-mp-key="..." data-mp-url data-csrf data-options='[{"v","t","n","g"}]' data-value="...">
             <button class="pp-select-btn"><span class="pp-select-value"></span><i caret></i></button>
             <input type="hidden" name="..."></div> */
(function () {
  var GROUPS = ['CNC', 'VMC'];

  function init(wrap) {
    if (wrap.dataset.mpReady) return;
    wrap.dataset.mpReady = '1';
    var btn = wrap.querySelector('.pp-select-btn'), txt = btn.querySelector('.pp-select-value'), hid = wrap.querySelector('input[type=hidden]');
    var opts = JSON.parse(wrap.dataset.options || '[]');
    var panel = null;
    hid.value = wrap.dataset.value || '';

    function current() { return opts.filter(function (o) { return o.v === hid.value; })[0]; }
    function sync() {
      var c = current();
      txt.textContent = c ? c.t : (wrap.dataset.placeholder || 'Select');
      btn.classList.toggle('is-placeholder', !c);
    }
    function close() { if (panel) { panel.remove(); panel = null; wrap.classList.remove('is-open'); btn.setAttribute('aria-expanded', 'false'); } }
    function place() {
      var r = btn.getBoundingClientRect(), below = window.innerHeight - r.bottom;
      // wide enough that names never need to truncate; 3 columns need more room than 2
      var colCount = panel.querySelectorAll('.mp-col').length || 2;
      var w = Math.min(colCount >= 3 ? 1020 : 720, window.innerWidth - 16);
      panel.style.width = w + 'px';
      panel.style.left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8)) + 'px';
      if (below < 300 && r.top > below) { panel.style.top = 'auto'; panel.style.bottom = (window.innerHeight - r.top + 6) + 'px'; panel.style.maxHeight = Math.min(420, r.top - 12) + 'px'; }
      else { panel.style.top = (r.bottom + 6) + 'px'; panel.style.bottom = 'auto'; panel.style.maxHeight = Math.min(420, below - 12) + 'px'; }
    }
    function api(data) {
      var body = new URLSearchParams(Object.assign({ csrf: wrap.dataset.csrf, key: wrap.dataset.mpKey || 'machining', scope: wrap.dataset.mpScope || '' }, data));
      return fetch(wrap.dataset.mpUrl, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); })
        .then(function (j) { if (!j.ok) throw new Error(j.error || 'Could not save'); return j; });
    }
    function icon(c) { return '<i class="fa-solid ' + c + '"></i>'; }

    function open() {
      close();
      panel = document.createElement('div'); panel.className = 'pp-select-panel is-managed mp-panel';
      var cols = document.createElement('div'); cols.className = 'mp-cols'; panel.appendChild(cols);
      var err = document.createElement('div'); err.className = 'pp-select-error'; err.hidden = true; panel.appendChild(err);
      function fail(e) { err.textContent = e.message; err.hidden = false; }
      function tool(cls, title, ic, fn) {
        var t = document.createElement('button'); t.type = 'button'; t.className = 'pp-select-tool' + cls; t.title = title; t.innerHTML = icon(ic);
        t.addEventListener('click', function (e) { e.stopPropagation(); fn(); }); return t;
      }
      function apply(j, prefer) {
        opts = j.options;
        if (!opts.some(function (o) { return o.v === hid.value; })) hid.value = '';
        if (prefer) hid.value = prefer;
        sync(); render();
      }
      function editRow(row, o) {
        row.innerHTML = ''; row.classList.add('is-editing');
        var inp = document.createElement('input'); inp.type = 'text'; inp.className = 'pp-select-input'; inp.value = o.n; inp.maxLength = 150;
        function save() {
          var v = inp.value.trim();
          if (v === o.n) return render();
          api({ action: 'rename', id: o.v, old: o.n, value: v }).then(function (j) { apply(j, v); }).catch(fail);
        }
        row.appendChild(inp);
        row.appendChild(tool('', 'Save', 'fa-check', save));
        row.appendChild(tool('', 'Cancel', 'fa-xmark', render));
        inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); save(); } else if (e.key === 'Escape') { e.stopPropagation(); render(); } });
        inp.focus(); inp.select();
      }
      var itemLabel = wrap.dataset.mpItemLabel || 'machine';
      var itemPlural = wrap.dataset.mpItemPlural || (itemLabel === 'machine' ? 'machines' : itemLabel + 's');
      function column(group, addable) {
        var col = document.createElement('div'); col.className = 'mp-col';
        var head = document.createElement('div'); head.className = 'pp-select-group'; head.textContent = group; col.appendChild(head);
        var list = document.createElement('div'); list.className = 'pp-select-list'; col.appendChild(list);
        var items = opts.filter(function (o) { return o.g === group; });
        items.forEach(function (o) {
          var sel = o.v === hid.value;
          var row = document.createElement('div'); row.className = 'pp-select-row' + (sel ? ' is-selected' : '');
          var b = document.createElement('button'); b.type = 'button'; b.className = 'pp-select-option' + (sel ? ' is-selected' : ''); b.textContent = o.t;
          b.addEventListener('click', function () { hid.value = o.v; sync(); close(); btn.focus(); });
          var tools = document.createElement('span'); tools.className = 'pp-select-tools';
          tools.appendChild(tool('', 'Edit', 'fa-pen', function () { editRow(row, o); }));
          tools.appendChild(tool(' is-danger', 'Delete', 'fa-trash', function () {
            if (!window.confirm('Delete "' + o.n + '" from this list?')) return;
            api({ action: 'delete', id: o.v, old: o.n }).then(function (j) { apply(j); }).catch(fail);
          }));
          row.appendChild(b); row.appendChild(tools); list.appendChild(row);
        });
        if (!items.length) { var em = document.createElement('div'); em.className = 'mp-empty'; em.textContent = 'No ' + group + ' ' + itemPlural; list.appendChild(em); }
        if (addable) {
          var foot = document.createElement('div'); foot.className = 'pp-select-foot';
          var inp = document.createElement('input'); inp.type = 'text'; inp.className = 'pp-select-input'; inp.placeholder = 'Add new ' + group + ' ' + itemLabel; inp.maxLength = 150;
          var add = document.createElement('button'); add.type = 'button'; add.className = 'pp-select-add'; add.innerHTML = icon('fa-plus') + ' Add';
          // Right under THIS column's own Add field (not the shared panel-level error at the bottom),
          // so "already exists" shows right next to what was typed.
          var fieldErr = document.createElement('div'); fieldErr.className = 'pp-select-error pp-select-field-error'; fieldErr.hidden = true;
          function showFieldError(msg) { fieldErr.textContent = msg; fieldErr.hidden = false; }
          function hideFieldError() { fieldErr.hidden = true; }
          var busy = false;
          function doAdd() {
            if (busy) return; // guards against a double click / double Enter firing two overlapping
            // requests before the first one's server-side duplicate check has even run, which is how a
            // duplicate like two "CNC-1" entries could slip through despite the check.
            var v = inp.value.trim();
            if (!v) { inp.focus(); return; }
            hideFieldError();
            // Instant, same case-insensitive comparison the server uses - only ever reports the error
            // when the name really already exists, never guesses or blocks anything else.
            var already = opts.some(function (o) { return o.t.toLowerCase() === v.toLowerCase() || o.n.toLowerCase() === v.toLowerCase(); });
            if (already) { showFieldError('"' + v + '" already exists'); return; }
            busy = true; add.disabled = true; inp.disabled = true;
            api({ action: 'add', group: group, value: v }).then(function (j) { apply(j, j.value); }).catch(function (e) { showFieldError(e.message); }).finally(function () {
              busy = false; add.disabled = false; inp.disabled = false;
            });
          }
          add.addEventListener('click', doAdd);
          inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); doAdd(); } else if (e.key === 'Escape') close(); });
          inp.addEventListener('input', hideFieldError);
          foot.appendChild(inp); foot.appendChild(add); col.appendChild(foot); col.appendChild(fieldErr);
        }
        return col;
      }
      function render() {
        cols.innerHTML = ''; err.hidden = true;
        GROUPS.forEach(function (g) { cols.appendChild(column(g, true)); });
        // shown whenever this picker's scope includes non-CNC/VMC equipment (e.g. Final Inspection /
        // Dispatch), or once an Other-group item already exists, or when mpShowOther is set; addable like CNC/VMC.
        if (wrap.dataset.mpScope === 'all' || wrap.dataset.mpShowOther === '1' || opts.some(function (o) { return o.g === 'Other'; })) cols.appendChild(column('Other', true));
      }
      render(); panel.refresh = render;
      document.body.appendChild(panel); place();
      wrap.classList.add('is-open'); btn.setAttribute('aria-expanded', 'true');
    }
    btn.addEventListener('click', function () { panel ? close() : open(); });
    document.addEventListener('click', function (e) { if (panel && e.target.isConnected && !panel.contains(e.target) && !wrap.contains(e.target)) close(); });
    document.addEventListener('keydown', function (e) { if (panel && e.key === 'Escape') { close(); btn.focus(); } });
    window.addEventListener('resize', close);
    window.addEventListener('scroll', function (e) { if (panel && !panel.contains(e.target)) close(); }, true);
    sync();
  }
  function scan() { Array.prototype.forEach.call(document.querySelectorAll('[data-mpick]'), init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
})();
