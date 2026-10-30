/* In-page file preview. Any element with data-preview="URL" (and optional data-name / data-download) opens the
   file in an overlay on the same page instead of a new tab. Also exposed as window.ppPreview({url|file, name}). */
(function () {
  var overlay = null, blobUrl = null;
  var IMG = ['png', 'jpg', 'jpeg', 'gif', 'webp'];
  var TEXT = ['txt', 'csv'];

  function ext(n) { var m = /\.([A-Za-z0-9]+)$/.exec(n || ''); return m ? m[1].toLowerCase() : ''; }
  function close() {
    if (!overlay) return;
    overlay.remove(); overlay = null;
    if (blobUrl) { URL.revokeObjectURL(blobUrl); blobUrl = null; }
    document.removeEventListener('keydown', onKey);
    document.body.classList.remove('pv-open');
  }
  function onKey(e) { if (e.key === 'Escape') close(); }

  function open(opt) {
    close();
    var name = opt.name || (opt.file && opt.file.name) || 'File';
    var e = ext(name);
    var url = opt.url;
    if (opt.file) { blobUrl = URL.createObjectURL(opt.file); url = blobUrl; }

    overlay = document.createElement('div'); overlay.className = 'pv-overlay';
    var card = document.createElement('div'); card.className = 'pv-card';
    var head = document.createElement('div'); head.className = 'pv-head';
    var title = document.createElement('div'); title.className = 'pv-title'; title.textContent = name;
    var dl = document.createElement('a'); dl.className = 'pv-btn'; dl.innerHTML = '<i class="fa-solid fa-download"></i> Download';
    dl.href = opt.downloadUrl || url;
    if (!opt.downloadUrl) dl.download = name;
    var x = document.createElement('button'); x.type = 'button'; x.className = 'pv-close'; x.title = 'Close'; x.innerHTML = '<i class="fa-solid fa-xmark"></i>';
    x.addEventListener('click', close);
    head.appendChild(title); head.appendChild(dl); head.appendChild(x);
    var body = document.createElement('div'); body.className = 'pv-body';

    if (IMG.indexOf(e) > -1) {
      var img = document.createElement('img'); img.src = url; img.alt = name; body.appendChild(img);
    } else if (e === 'pdf') {
      var fr = document.createElement('iframe'); fr.src = url; fr.title = name; body.appendChild(fr);
    } else if (TEXT.indexOf(e) > -1) {
      var pre = document.createElement('pre'); pre.textContent = 'Loading...'; body.appendChild(pre);
      fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.text(); })
        .then(function (t) { pre.textContent = t.length > 200000 ? t.slice(0, 200000) + '\n... (truncated)' : t; })
        .catch(function () { pre.textContent = 'Could not load this file.'; });
    } else {
      var na = document.createElement('div'); na.className = 'pv-na';
      na.innerHTML = '<i class="fa-solid fa-file-circle-question"></i><div>Preview is not available for this file type.</div><div class="pv-sub">Use Download to open it.</div>';
      body.appendChild(na);
    }
    card.appendChild(head); card.appendChild(body); overlay.appendChild(card);
    overlay.addEventListener('mousedown', function (ev) { if (ev.target === overlay) close(); });
    document.body.appendChild(overlay);
    document.body.classList.add('pv-open');
    document.addEventListener('keydown', onKey);
  }

  window.ppPreview = open;
  document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('[data-preview]') : null;
    if (!a) return;
    e.preventDefault();
    open({ url: a.getAttribute('data-preview'), name: a.getAttribute('data-name') || a.textContent.trim(), downloadUrl: a.getAttribute('data-download') || '' });
  });
})();
