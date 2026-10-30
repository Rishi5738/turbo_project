/* Friendly file picker for <input type="file" data-filepicker>: dashed drop area, "Choose Files" button,
   and a list of the picked files (name, size, remove). The real input stays in the form so uploads work as before. */
(function () {
  function size(n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; }

  function init(input) {
    if (input.dataset.fpReady) return;
    input.dataset.fpReady = '1';
    var max = parseInt(input.dataset.maxBytes || '0', 10);
    var box = document.createElement('div'); box.className = 'fp';
    var drop = document.createElement('div'); drop.className = 'fp-drop';
    drop.innerHTML = '<i class="fa-solid fa-cloud-arrow-up fp-icon"></i><div class="fp-text"><b>Drag &amp; drop ' + (input.multiple ? 'files' : 'file') + ' here</b><span>or</span></div>';
    var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'fp-btn'; btn.innerHTML = '<i class="fa-solid fa-paperclip"></i> ' + (input.multiple ? 'Choose Files' : 'Choose File');
    drop.appendChild(btn);
    var list = document.createElement('div'); list.className = 'fp-list';
    input.parentNode.insertBefore(box, input);
    box.appendChild(drop); box.appendChild(list); box.appendChild(input);
    input.classList.add('fp-native'); input.tabIndex = -1;

    var files = [];
    function commit() {
      try {
        var dt = new DataTransfer();
        files.forEach(function (f) { dt.items.add(f); });
        input.files = dt.files;
      } catch (e) { /* older browsers: the native selection is kept */ }
    }
    function render() {
      list.innerHTML = '';
      files.forEach(function (f, i) {
        var row = document.createElement('div'); row.className = 'fp-file' + (max && f.size > max ? ' is-bad' : '');
        var nm = document.createElement('span'); nm.className = 'fp-name'; nm.innerHTML = '<i class="fa-solid fa-file"></i> ';
        nm.appendChild(document.createTextNode(f.name));
        nm.title = 'Click to preview'; nm.style.cursor = 'pointer';
        nm.addEventListener('click', function () { if (window.ppPreview) window.ppPreview({ file: f, name: f.name }); });
        var sz = document.createElement('span'); sz.className = 'fp-size'; sz.textContent = size(f.size) + (max && f.size > max ? ' - too large' : '');
        var x = document.createElement('button'); x.type = 'button'; x.className = 'fp-x'; x.title = 'Remove'; x.innerHTML = '<i class="fa-solid fa-xmark"></i>';
        x.addEventListener('click', function () { files.splice(i, 1); commit(); render(); input.dispatchEvent(new CustomEvent('fp:change', { detail: { files: files.slice() } })); });
        row.appendChild(nm); row.appendChild(sz); row.appendChild(x); list.appendChild(row);
      });
    }
    function add(fl) {
      if (!input.multiple) files = [];
      Array.prototype.forEach.call(input.multiple ? fl : Array.prototype.slice.call(fl, 0, 1), function (f) {
        if (!files.some(function (g) { return g.name === f.name && g.size === f.size; })) files.push(f);
      });
      commit(); render();
      input.dispatchEvent(new CustomEvent('fp:change', { detail: { files: files.slice() } }));
    }
    btn.addEventListener('click', function () { input.click(); });
    drop.addEventListener('click', function (e) { if (e.target === drop || !btn.contains(e.target)) input.click(); });
    input.addEventListener('change', function () { add(input.files); });
    ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
    ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
    drop.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files) add(e.dataTransfer.files); });
    if (input.form) input.form.addEventListener('reset', function () { files = []; setTimeout(render, 0); });
  }
  function scan() { Array.prototype.forEach.call(document.querySelectorAll('input[type=file][data-filepicker]'), init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
})();
