/* Custom dropdown for every <select> (native popups can't be styled).
   The real <select> stays in the DOM (hidden) so forms, values and change handlers keep working.
   Opt out with data-native on a select; multi-selects and listboxes are left alone. */
(function () {
  var openState = null;

  function label(select) {
    var o = select.options[select.selectedIndex];
    return o ? o.text : '';
  }

  // data-highlight="·": the text after the last separator (e.g. the customer name) is shown bold in the field and list.
  function fill(el, text, select) {
    var sep = select.dataset.highlight, i = sep ? text.lastIndexOf(sep) : -1;
    if (i < 0) { el.textContent = text; return; }
    el.textContent = '';
    el.appendChild(document.createTextNode(text.slice(0, i + sep.length) + ' '));
    var b = document.createElement('span');
    b.className = 'pp-hl';
    b.textContent = text.slice(i + sep.length).trim();
    el.appendChild(b);
  }

  function sync(select, btn) {
    var o = select.options[select.selectedIndex];
    var txt = btn.querySelector('.pp-select-value');
    var blank = !o || (o.value === '' && !o.text.trim());
    if (o && !blank) fill(txt, o.text, select); else txt.textContent = select.dataset.placeholder || 'Select';
    btn.classList.toggle('is-placeholder', blank || (o && o.disabled && o.value === ''));
    btn.disabled = select.disabled;
  }

  function close() {
    if (!openState) return;
    openState.panel.remove();
    openState.wrap.classList.remove('is-open');
    openState.btn.setAttribute('aria-expanded', 'false');
    openState = null;
  }

  function position(btn, panel) {
    var r = btn.getBoundingClientRect();
    var below = window.innerHeight - r.bottom;
    panel.style.minWidth = r.width + 'px';
    // Clamp the panel's width and left so it never runs past the right edge of the viewport
    // (at higher browser zoom, the raw CSS max-width can still overflow a narrower viewport).
    var margin = 12;
    var maxW = Math.max(r.width, Math.min(window.innerWidth - r.left - margin, window.innerWidth - margin * 2));
    panel.style.maxWidth = maxW + 'px';
    var left = r.left;
    if (left + maxW > window.innerWidth - margin) left = window.innerWidth - margin - maxW;
    if (left < margin) left = margin;
    panel.style.left = left + 'px';
    panel.style.maxHeight = '';
    var h = Math.min(panel.offsetHeight, 320);
    if (below < h + 12 && r.top > below) {
      panel.style.maxHeight = Math.min(320, r.top - 12) + 'px';
      panel.style.top = 'auto';
      panel.style.bottom = (window.innerHeight - r.top + 6) + 'px';
    } else {
      panel.style.maxHeight = Math.min(320, below - 12) + 'px';
      panel.style.top = (r.bottom + 6) + 'px';
      panel.style.bottom = 'auto';
    }
  }

  function api(select, data) {
    var body = new URLSearchParams(Object.assign({ csrf: select.dataset.csrf, key: select.dataset.manage }, data));
    return fetch(select.dataset.manageUrl, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (!j.ok) throw new Error(j.error || 'Could not save'); return j.options; });
  }

  // Rebuild the native select's options from the saved list, keeping the chosen value if it still exists.
  function setOptions(select, list, prefer) {
    var keep = prefer !== undefined ? prefer : select.value;
    // a leading empty-value option ("Select Machine") is a placeholder: keep it
    var ph = select.options.length && select.options[0].value === '' ? select.options[0] : null;
    select.innerHTML = '';
    if (ph) select.appendChild(ph);
    list.forEach(function (t) {
      var o = document.createElement('option');
      o.textContent = t;
      select.appendChild(o);
    });
    var idx = list.indexOf(keep);
    if (idx > -1) select.selectedIndex = idx + (ph ? 1 : 0);
    else if (ph) select.selectedIndex = 0;
    // `keep` empty means nothing was actually chosen yet (the field was still showing its "Select"
    // placeholder) - stay unselected instead of silently snapping to the first real option just because
    // an unrelated add/rename/delete in this same dropdown rebuilt its option list.
    else if (keep === '') select.selectedIndex = -1;
    else select.selectedIndex = 0; // a real value was chosen but no longer exists (renamed/deleted away)
    select.dispatchEvent(new Event('change', { bubbles: true }));
  }

  function crudApi(select, data) {
    // data-crud-vendor (if present) rides along as 'vendor' on every call - e.g. the Purchase Order
    // line item select uses it so a quick-added material is also linked into that vendor's supply list.
    var body = new URLSearchParams(Object.assign({ csrf: select.dataset.csrf, key: select.dataset.crudKey, vendor: select.dataset.crudVendor || '' }, data));
    return fetch(select.dataset.crud, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (!j.ok) throw new Error(j.error || 'Could not save'); return j; });
  }

  // Rebuild options from [{v,t}], keeping a leading disabled placeholder option.
  function setCrudOptions(select, list, prefer) {
    var ph = select.options.length && select.options[0].value === '' && select.options[0].disabled ? select.options[0] : null;
    select.innerHTML = '';
    if (ph) select.appendChild(ph);
    list.forEach(function (it) {
      var o = document.createElement('option');
      o.value = it.v; o.textContent = it.t;
      if (it.l) o.dataset.locked = '1';
      if (it.u !== undefined) o.dataset.unit = it.u;
      select.appendChild(o);
    });
    var found = false;
    Array.prototype.forEach.call(select.options, function (o, i) { if (!found && o.value === prefer && !o.disabled) { select.selectedIndex = i; found = true; } });
    if (!found) select.selectedIndex = ph ? 0 : -1;
    select.dispatchEvent(new Event('change', { bubbles: true }));
  }

  function icon(cls) { return '<i class="fa-solid ' + cls + '"></i>'; }

  function open(select, btn, wrap) {
    if (select.disabled) return;
    close();
    sync(select, btn);
    var crud = !!select.dataset.crud;
    var numeric = !!select.dataset.crudNumeric;
    var managed = !!select.dataset.manage || crud;
    var searchable = !!select.dataset.searchable;
    var panel = document.createElement('div');
    panel.className = 'pp-select-panel' + (managed ? ' is-managed' : '');
    var list = document.createElement('div');
    list.className = 'pp-select-list';
    list.setAttribute('role', 'listbox');
    panel.appendChild(list);
    var state = { panel: panel, btn: btn, wrap: wrap, items: [], groups: [], attached: false };
    var errBox = null;
    var searchInput = null;

    function filterList(q) {
      q = q.trim().toLowerCase();
      state.items.forEach(function (b) {
        var match = !q || b.textContent.toLowerCase().indexOf(q) > -1;
        b.dataset.hiddenBySearch = match ? '' : '1';
        var target = b.closest('.pp-select-row') || b;
        target.style.display = match ? '' : 'none';
      });
      state.groups.forEach(function (g) {
        var anyVisible = g.options.some(function (b) { return b.dataset.hiddenBySearch !== '1'; });
        g.el.style.display = anyVisible ? '' : 'none';
      });
    }

    function fail(e) { if (errBox) { errBox.textContent = e.message; errBox.hidden = false; } }

    function pick(opt) {
      select.selectedIndex = opt.index;
      select.dispatchEvent(new Event('input', { bubbles: true }));
      select.dispatchEvent(new Event('change', { bubbles: true }));
      sync(select, btn);
      close();
      btn.focus();
    }

    function editRow(row, opt) {
      row.innerHTML = '';
      row.classList.add('is-editing');
      var inp = document.createElement('input');
      inp.type = numeric ? 'number' : 'text'; inp.className = 'pp-select-input'; inp.value = numeric ? opt.value : opt.text; if (crud) inp.maxLength = 150;
      if (numeric) { inp.min = 1; inp.max = 999; }
      var ok = document.createElement('button');
      ok.type = 'button'; ok.className = 'pp-select-tool'; ok.title = 'Save'; ok.innerHTML = icon('fa-check');
      var no = document.createElement('button');
      no.type = 'button'; no.className = 'pp-select-tool'; no.title = 'Cancel'; no.innerHTML = icon('fa-xmark');
      row.appendChild(inp); row.appendChild(ok); row.appendChild(no);
      inp.focus(); inp.select();
      function save() {
        var v = inp.value.trim();
        if (v === (numeric ? opt.value : opt.text)) return render();
        if (crud) {
          var wasS = select.selectedIndex === opt.index;
          crudApi(select, { action: 'rename', id: opt.value, old: opt.text, value: v }).then(function (j) {
            setCrudOptions(select, j.options, wasS ? j.value : select.value);
            sync(select, btn); render();
          }).catch(fail);
          return;
        }
        api(select, { action: 'rename', old: opt.text, value: v }).then(function (l) {
          var wasSel = select.selectedIndex === opt.index;
          setOptions(select, l, wasSel ? v : select.value);
          sync(select, btn);
          render();
        }).catch(fail);
      }
      ok.addEventListener('click', save);
      no.addEventListener('click', render);
      inp.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); save(); }
        else if (e.key === 'Escape') { e.stopPropagation(); render(); }
      });
    }

    // A placeholder option ("Select Machine", "Select customer...") sits at index 0 and ends up
    // DOM-`.selected` by plain browser default even when nobody has chosen anything — which made it
    // render with the same solid "currently chosen" highlight as a real pick. Only trust that highlight
    // for an empty-value option when the server actually marked it `selected` (a deliberate, persisted
    // blank state, e.g. "Unassigned"); a bare index-0 default doesn't count as a real selection.
    function reallySelected(opt) { return opt.value === '' ? opt.defaultSelected : opt.selected; }

    function addOption(opt) {
      if (opt.hidden || (opt.disabled && opt.value === '') || (opt.value === '' && !opt.text.trim())) return; // blank or placeholder option: not a real, pickable choice
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'pp-select-option' + (reallySelected(opt) ? ' is-selected' : '');
      b.setAttribute('role', 'option');
      fill(b, opt.text, select);
      if (opt.disabled) b.disabled = true;
      b.addEventListener('click', function () { pick(opt); });
      state.items.push(b);
      if (state.groups.length) state.groups[state.groups.length - 1].options.push(b);
      if (!managed || opt.dataset.locked) { list.appendChild(b); return; }
      var row = document.createElement('div');
      row.className = 'pp-select-row' + (reallySelected(opt) ? ' is-selected' : '');
      var tools = document.createElement('span');
      tools.className = 'pp-select-tools';
      var ed = document.createElement('button');
      ed.type = 'button'; ed.className = 'pp-select-tool'; ed.title = 'Edit'; ed.innerHTML = icon('fa-pen');
      ed.addEventListener('click', function (e) { e.stopPropagation(); editRow(row, opt); });
      var del = document.createElement('button');
      del.type = 'button'; del.className = 'pp-select-tool is-danger'; del.title = 'Delete'; del.innerHTML = icon('fa-trash');
      del.addEventListener('click', function (e) {
        e.stopPropagation();
        if (!window.confirm('Delete "' + opt.text + '" from this list?')) return;
        if (crud) {
          crudApi(select, { action: 'delete', id: opt.value, old: opt.text }).then(function (j) {
            setCrudOptions(select, j.options, select.value);
            sync(select, btn); render();
          }).catch(fail);
          return;
        }
        api(select, { action: 'delete', old: opt.text }).then(function (l) {
          setOptions(select, l);
          sync(select, btn);
          render();
        }).catch(fail);
      });
      tools.appendChild(ed); tools.appendChild(del);
      row.appendChild(b); row.appendChild(tools);
      list.appendChild(row);
    }

    function render() {
      list.innerHTML = '';
      state.items = [];
      state.groups = [];
      Array.prototype.forEach.call(select.children, function (child) {
        if (child.tagName === 'OPTGROUP') {
          var g = document.createElement('div');
          g.className = 'pp-select-group';
          g.textContent = child.label;
          list.appendChild(g);
          state.groups.push({ el: g, options: [] });
          Array.prototype.forEach.call(child.children, addOption);
        } else if (child.tagName === 'OPTION') {
          addOption(child);
        }
      });
      if (errBox) errBox.hidden = true;
      if (searchInput && searchInput.value) filterList(searchInput.value);
      if (state.attached) position(btn, panel);
    }

    if (searchable) {
      searchInput = document.createElement('input');
      searchInput.type = 'text';
      searchInput.className = 'pp-select-input pp-select-search';
      searchInput.placeholder = select.dataset.searchPlaceholder || 'Type to search…';
      searchInput.addEventListener('input', function () { filterList(searchInput.value); if (state.attached) position(btn, panel); });
      searchInput.addEventListener('keydown', function (e) {
        var visible = state.items.filter(function (b) { return !b.disabled && b.dataset.hiddenBySearch !== '1'; });
        if (e.key === 'ArrowDown') { e.preventDefault(); if (visible[0]) visible[0].focus(); }
        else if (e.key === 'Enter') { e.preventDefault(); if (visible[0]) visible[0].click(); }
      });
      panel.insertBefore(searchInput, list);
    }

    if (managed) {
      errBox = document.createElement('div');
      errBox.className = 'pp-select-error';
      errBox.hidden = true;
      var foot = document.createElement('div');
      foot.className = 'pp-select-foot';
      var inp = document.createElement('input');
      inp.type = numeric ? 'number' : 'text'; inp.className = 'pp-select-input'; if (numeric) { inp.min = 1; inp.max = 999; } inp.placeholder = (crud && select.dataset.quickPlaceholder) || 'Add new option'; if (crud) inp.maxLength = 150;
      var add = document.createElement('button');
      add.type = 'button'; add.className = 'pp-select-add'; add.innerHTML = icon('fa-plus') + ' Add';
      var doAdd = function () {
        var v = inp.value.trim();
        if (!v) { inp.focus(); return; }
        if (crud) {
          crudApi(select, { action: 'add', value: v }).then(function (j) {
            setCrudOptions(select, j.options, j.value);
            sync(select, btn);
            close();
          }).catch(fail);
          return;
        }
        api(select, { action: 'add', value: v }).then(function (l) {
          setOptions(select, l, v);
          sync(select, btn);
          close();
        }).catch(fail);
      };
      add.addEventListener('click', doAdd);
      inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); doAdd(); } });
      // Typing here also filters the option list above live (so you can see whether a name already
      // exists before adding a possible duplicate) - the same input serves both jobs instead of
      // needing a second search box.
      inp.addEventListener('input', function () {
        errBox.hidden = true;
        filterList(inp.value);
        if (state.attached) position(btn, panel);
      });
      foot.appendChild(inp);
      foot.appendChild(add);
      panel.appendChild(errBox);
      panel.appendChild(foot);
    }

    render();
    document.body.appendChild(panel);
    state.attached = true;
    position(btn, panel);
    wrap.classList.add('is-open');
    btn.setAttribute('aria-expanded', 'true');
    openState = state;
    var sel = list.querySelector('.is-selected');
    if (sel) list.scrollTop = Math.max(0, sel.offsetTop - 60);
    if (searchInput) searchInput.focus();
  }

  function move(dir) {
    var items = openState.items.filter(function (b) { return !b.disabled && b.dataset.hiddenBySearch !== '1'; });
    var cur = items.indexOf(document.activeElement);
    var next = items[(cur + dir + items.length) % items.length] || items[0];
    if (next) next.focus();
  }

  function enhance(select) {
    if (select.dataset.ppSelect || select.multiple || select.size > 1 || 'native' in select.dataset) return;
    select.dataset.ppSelect = '1';

    var wrap = document.createElement('div');
    wrap.className = 'pp-select ' + (select.className.indexOf('form-select-sm') > -1 ? 'pp-select-sm' : '');
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'pp-select-btn';
    btn.setAttribute('aria-haspopup', 'listbox');
    btn.setAttribute('aria-expanded', 'false');
    btn.innerHTML = '<span class="pp-select-value"></span><i class="fa-solid fa-chevron-down pp-select-caret"></i>';
    if (select.getAttribute('style')) wrap.setAttribute('style', select.getAttribute('style'));

    select.parentNode.insertBefore(wrap, select);
    wrap.appendChild(btn);
    wrap.appendChild(select);
    select.classList.add('pp-select-native');
    select.tabIndex = -1;
    // Data-entry forms: don't silently pre-pick the first option; show "Select" until the user chooses.
    // (Options carrying an explicit `selected` attribute, e.g. when editing a record, are kept.)
    var f = select.form;
    if (f && f.method === 'post' && select.classList.contains('form-select') && !select.disabled &&
      select.options.length && select.options[0].value !== '' &&
      !Array.prototype.some.call(select.options, function (o) { return o.defaultSelected; })) {
      select.selectedIndex = -1;
    }
    sync(select, btn);

    btn.addEventListener('click', function () {
      if (openState && openState.btn === btn) close(); else open(select, btn, wrap);
    });
    btn.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (!openState) open(select, btn, wrap);
        var s = openState && openState.panel.querySelector('.is-selected:not(:disabled)');
        (s || openState.items.filter(function (b) { return !b.disabled; })[0]).focus();
      }
    });
    btn.addEventListener('mouseenter', function () { sync(select, btn); });
    select.addEventListener('change', function () {
      sync(select, btn);
      if ('nav' in select.dataset && select.value) window.location.href = select.value; // e.g. rows-per-page
    });
    if (select.form) select.form.addEventListener('reset', function () { setTimeout(function () { sync(select, btn); }, 0); });
    new MutationObserver(function () { sync(select, btn); })
      .observe(select, { childList: true, subtree: true, attributes: true });
  }

  function scan(root) {
    Array.prototype.forEach.call((root || document).querySelectorAll('select'), enhance);
  }

  document.addEventListener('click', function (e) {
    if (!openState) return;
    var path = e.composedPath ? e.composedPath() : [];
    if (path.indexOf(openState.panel) < 0 && !openState.wrap.contains(e.target)) close();
  });
  document.addEventListener('keydown', function (e) {
    if (!openState) return;
    if (e.target.tagName === 'INPUT') { if (e.key === 'Escape') { var bb = openState.btn; close(); bb.focus(); } return; }
    if (e.key === 'Escape') { var b = openState.btn; close(); b.focus(); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
    else if (e.key === 'Tab') close();
  });
  window.addEventListener('resize', close);
  window.addEventListener('scroll', function (e) {
    if (openState && !openState.panel.contains(e.target)) close();
  }, true);

  function init() {
    scan();
    // selects added later (dynamic line-item rows etc.)
    new MutationObserver(function (muts) {
      muts.forEach(function (m) {
        Array.prototype.forEach.call(m.addedNodes, function (n) {
          if (n.nodeType !== 1) return;
          if (n.tagName === 'SELECT') enhance(n); else scan(n);
        });
      });
    }).observe(document.body, { childList: true, subtree: true });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
