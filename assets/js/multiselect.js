/* Multi-select dropdown with chips, and add / rename / delete inside the list.
   Markup: <div class="pp-select po-multi" data-multi data-multi-url data-multi-key data-multi-type data-csrf>
             <button class="pp-select-btn"><span class="pp-select-value"></span><i caret></i></button>
             <select name="x[]" multiple class="pp-select-native">...</select></div>
   The endpoint answers {ok, value, options:[{v,t}]}. */
(function () {
  function init(wrap) {
    if (wrap.dataset.multiReady) return;
    wrap.dataset.multiReady = '1';
    var sel = wrap.querySelector('select'), btn = wrap.querySelector('.pp-select-btn'), txt = btn.querySelector('.pp-select-value');
    var panel = null;
    var placeholder = wrap.dataset.placeholder || 'Select';

    function ticked() { return Array.prototype.filter.call(sel.options, function (o) { return o.selected; }).map(function (o) { return o.value; }); }
    function textOf(v) { var o = Array.prototype.find.call(sel.options, function (x) { return x.value === v; }); return o ? o.text : v; }

    function sync() {
      var c = Array.prototype.filter.call(sel.options, function (o) { return o.selected; });
      txt.innerHTML = '';
      btn.classList.toggle('is-placeholder', !c.length);
      txt.classList.toggle('po-chips', !!c.length);
      if (!c.length) txt.textContent = placeholder;
      c.forEach(function (o) {
        var chip = document.createElement('span'); chip.className = 'po-chip';
        var lab = document.createElement('span'); lab.textContent = o.text;
        var x = document.createElement('span'); x.className = 'po-chip-x'; x.title = 'Remove'; x.innerHTML = '<i class="fa-solid fa-xmark"></i>';
        x.addEventListener('click', function (e) { e.stopPropagation(); o.selected = false; sync(); if (panel && panel.refresh) panel.refresh(); });
        chip.appendChild(lab); chip.appendChild(x); txt.appendChild(chip);
      });
      if (panel) place();
    }
    function close() { if (panel) { panel.remove(); panel = null; wrap.classList.remove('is-open'); btn.setAttribute('aria-expanded', 'false'); } }
    function place() {
      var r = btn.getBoundingClientRect(), below = window.innerHeight - r.bottom;
      panel.style.minWidth = r.width + 'px'; panel.style.left = r.left + 'px';
      if (below < 260 && r.top > below) { panel.style.top = 'auto'; panel.style.bottom = (window.innerHeight - r.top + 6) + 'px'; panel.style.maxHeight = Math.min(360, r.top - 12) + 'px'; }
      else { panel.style.top = (r.bottom + 6) + 'px'; panel.style.bottom = 'auto'; panel.style.maxHeight = Math.min(360, below - 12) + 'px'; }
    }
    function api(data) {
      var body = new URLSearchParams(Object.assign({ csrf: wrap.dataset.csrf, key: wrap.dataset.multiKey, type: wrap.dataset.multiType || '' }, data));
      return fetch(wrap.dataset.multiUrl, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); })
        .then(function (j) { if (!j.ok) throw new Error(j.error || 'Could not save'); return j; });
    }
    function setOptions(list, keep) {
      sel.innerHTML = '';
      list.forEach(function (it) {
        var o = document.createElement('option'); o.value = it.v; o.textContent = it.t;
        o.selected = keep.indexOf(it.v) > -1; sel.appendChild(o);
      });
      sync();
    }
    function icon(c) { return '<i class="fa-solid ' + c + '"></i>'; }

    function open() {
      close();
      panel = document.createElement('div'); panel.className = 'pp-select-panel is-managed';
      var list = document.createElement('div'); list.className = 'pp-select-list'; panel.appendChild(list);
      var err = document.createElement('div'); err.className = 'pp-select-error'; err.hidden = true;
      function fail(e) { err.textContent = e.message; err.hidden = false; }
      function tool(cls, title, ic, fn) {
        var t = document.createElement('button'); t.type = 'button'; t.className = 'pp-select-tool' + cls; t.title = title; t.innerHTML = icon(ic);
        t.addEventListener('click', function (e) { e.stopPropagation(); fn(); }); return t;
      }
      function editRow(row, o) {
        row.innerHTML = ''; row.classList.add('is-editing');
        var inp = document.createElement('input'); inp.type = 'text'; inp.className = 'pp-select-input'; inp.value = o.text; inp.maxLength = 150;
        function save() {
          var v = inp.value.trim();
          if (v === o.text) return render();
          var keep = ticked(), id = o.value, oldText = o.text;
          api({ action: 'rename', id: id, old: oldText, value: v }).then(function (j) {
            // items are keyed by their text, machines by id
            if (j.value && j.value !== id && keep.indexOf(id) > -1) keep[keep.indexOf(id)] = j.value;
            setOptions(j.options, keep); render();
          }).catch(fail);
        }
        row.appendChild(inp);
        row.appendChild(tool('', 'Save', 'fa-check', save));
        row.appendChild(tool('', 'Cancel', 'fa-xmark', render));
        inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); save(); } else if (e.key === 'Escape') { e.stopPropagation(); render(); } });
        inp.focus(); inp.select();
      }
      function render() {
        list.innerHTML = ''; err.hidden = true;
        Array.prototype.forEach.call(sel.options, function (o) {
          var row = document.createElement('div'); row.className = 'pp-select-row' + (o.selected ? ' is-selected' : '');
          var b = document.createElement('button');
          b.type = 'button'; b.className = 'pp-select-option' + (o.selected ? ' is-selected' : '');
          var tick = document.createElement('span'); tick.className = 'po-tick'; tick.textContent = o.selected ? '\u2713' : '';
          var nm = document.createElement('span'); nm.textContent = o.text;
          b.appendChild(tick); b.appendChild(nm);
          b.addEventListener('click', function () { o.selected = !o.selected; sync(); render(); });
          var tools = document.createElement('span'); tools.className = 'pp-select-tools';
          tools.appendChild(tool('', 'Edit', 'fa-pen', function () { editRow(row, o); }));
          tools.appendChild(tool(' is-danger', 'Delete', 'fa-trash', function () {
            if (!window.confirm('Delete "' + o.text + '" from this list?')) return;
            var keep = ticked().filter(function (x) { return x !== o.value; });
            api({ action: 'delete', id: o.value, old: o.text }).then(function (j) { setOptions(j.options, keep); render(); }).catch(fail);
          }));
          row.appendChild(b); row.appendChild(tools); list.appendChild(row);
        });
        if (!sel.options.length) { var em = document.createElement('div'); em.className = 'pp-select-group'; em.textContent = 'No options yet - add one below'; list.appendChild(em); }
      }
      var foot = document.createElement('div'); foot.className = 'pp-select-foot';
      var inp = document.createElement('input'); inp.type = 'text'; inp.className = 'pp-select-input'; inp.placeholder = wrap.dataset.addPlaceholder || 'Add new option'; inp.maxLength = 150;
      var add = document.createElement('button'); add.type = 'button'; add.className = 'pp-select-add'; add.innerHTML = icon('fa-plus') + ' Add';
      function doAdd() {
        var v = inp.value.trim();
        if (!v) { inp.focus(); return; }
        var keep = ticked();
        api({ action: 'add', value: v }).then(function (j) { keep.push(j.value); inp.value = ''; setOptions(j.options, keep); render(); }).catch(fail);
      }
      add.addEventListener('click', doAdd);
      inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); doAdd(); } else if (e.key === 'Escape') close(); });
      inp.addEventListener('input', function () { err.hidden = true; });
      foot.appendChild(inp); foot.appendChild(add); panel.appendChild(err); panel.appendChild(foot);
      render(); panel.refresh = render;
      document.body.appendChild(panel); place();
      wrap.classList.add('is-open'); btn.setAttribute('aria-expanded', 'true');
    }
    btn.addEventListener('click', function () { panel ? close() : open(); });
    document.addEventListener('click', function (e) { if (panel && e.target.isConnected && !panel.contains(e.target) && !wrap.contains(e.target)) close(); });
    window.addEventListener('resize', close);
    window.addEventListener('scroll', function (e) { if (panel && !panel.contains(e.target)) close(); }, true);
    sync();
  }
  function scan() { Array.prototype.forEach.call(document.querySelectorAll('[data-multi]'), init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
})();
