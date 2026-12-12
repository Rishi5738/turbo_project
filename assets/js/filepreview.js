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

  // Prints a URL (image/pdf/text) via a throwaway hidden iframe, so the page itself never navigates
  // and nothing needs to be popped up in a new tab/window (which pop-up blockers often kill anyway).
  function printUrl(url, kind, name) {
    var fr = document.createElement('iframe');
    fr.style.position = 'fixed'; fr.style.right = '0'; fr.style.bottom = '0';
    fr.style.width = '0'; fr.style.height = '0'; fr.style.border = '0';
    document.body.appendChild(fr);
    function cleanup() { setTimeout(function () { fr.remove(); }, 1000); }
    window.addEventListener('afterprint', cleanup, { once: true });
    setTimeout(cleanup, 15000); // fallback if afterprint never fires (e.g. print dialog cancelled oddly)

    var safeName = name.replace(/</g, '&lt;');
    if (kind === 'pdf') {
      // The browser's built-in PDF viewer inside the iframe supports window.print() once loaded.
      fr.onload = function () { try { fr.contentWindow.focus(); fr.contentWindow.print(); } catch (e) { /* ignore */ } };
      fr.src = url;
    } else if (kind === 'img') {
      var doc = fr.contentDocument;
      doc.open();
      doc.write('<!doctype html><html><head><title>' + safeName + '</title>'
        + '<style>body{margin:0;display:flex;align-items:center;justify-content:center}img{max-width:100%;max-height:100vh}</style></head>'
        + '<body><img src="' + url + '" onload="window.focus();window.print()"></body></html>');
      doc.close();
    } else {
      var doc2 = fr.contentDocument;
      doc2.open();
      doc2.write('<!doctype html><html><head><title>' + safeName + '</title>'
        + '<style>body{white-space:pre-wrap;font:12px/1.5 monospace;padding:16px}</style></head>'
        + '<body>Loading…</body></html>');
      doc2.close();
      fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (t) {
        doc2.body.textContent = t;
        fr.contentWindow.focus(); fr.contentWindow.print();
      });
    }
  }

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
    var kind = IMG.indexOf(e) > -1 ? 'img' : (e === 'pdf' ? 'pdf' : (TEXT.indexOf(e) > -1 ? 'text' : ''));
    var pr = null;
    if (kind) {
      pr = document.createElement('button'); pr.type = 'button'; pr.className = 'pv-btn'; pr.innerHTML = '<i class="fa-solid fa-print"></i> Print';
      pr.addEventListener('click', function () { printUrl(url, kind, name); });
    }
    var x = document.createElement('button'); x.type = 'button'; x.className = 'pv-close'; x.title = 'Close'; x.innerHTML = '<i class="fa-solid fa-xmark"></i>';
    x.addEventListener('click', close);
    head.appendChild(title); if (pr) head.appendChild(pr); head.appendChild(dl); head.appendChild(x);
    var body = document.createElement('div'); body.className = 'pv-body';

    if (kind === 'img') {
      var img = document.createElement('img'); img.src = url; img.alt = name; body.appendChild(img);
    } else if (kind === 'pdf') {
      var fr = document.createElement('iframe'); fr.src = url; fr.title = name; body.appendChild(fr);
    } else if (kind === 'text') {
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
