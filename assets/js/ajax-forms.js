/* App-wide progressive enhancement: every <form method="post"> (create/update/delete actions)
   submits through fetch instead of a native browser submit, so the action shows as its own
   request in DevTools Network (Fetch/XHR) instead of only as a full-page "Doc" navigation.
   The server side is untouched: pages still do the same POST + redirect (or re-render with
   errors) they always did — this only changes the transport, and falls back to a real native
   submit if fetch fails for any reason, so the action always still completes. */
(function () {
  function isFileDownload(response) {
    return /attachment/i.test(response.headers.get('Content-Disposition') || '');
  }

  function downloadFilename(cd) {
    var star = /filename\*=(?:UTF-8'')?([^;]+)/i.exec(cd || '');
    if (star) { try { return decodeURIComponent(star[1]); } catch (e) {} }
    var plain = /filename="?([^";]+)"?/i.exec(cd || '');
    return plain ? plain[1] : 'download';
  }

  function handleDownload(response) {
    var cd = response.headers.get('Content-Disposition');
    return response.blob().then(function (blob) {
      var url = URL.createObjectURL(blob);
      var a = document.createElement('a');
      a.href = url;
      a.download = downloadFilename(cd);
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    });
  }

  // Full document swap (not innerHTML) so <script> tags in the response — including this
  // file's own listener — re-run exactly as they would on a real navigation.
  function swapDocument(html, finalUrl) {
    if (finalUrl && finalUrl !== location.href) history.pushState(null, '', finalUrl);
    document.open();
    document.write(html);
    document.close();
  }

  function nativeSubmit(form, submitter) {
    form.dataset.ajaxBypass = '1';
    if (submitter && submitter.name && !form.querySelector('[name="' + submitter.name + '"]')) {
      var hidden = document.createElement('input');
      hidden.type = 'hidden'; hidden.name = submitter.name; hidden.value = submitter.value;
      form.appendChild(hidden);
    }
    form.requestSubmit ? form.requestSubmit() : form.submit();
  }

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    // a page's own submit handler (its listener on the form fires first, during the bubble phase)
    // already called preventDefault() to run its own fetch-based submission (e.g. a JSON API call
    // with FileReader-encoded attachments) — back off instead of racing a second, competing request
    // against it. Without this, whichever request happens to finish first "wins": if this generic
    // handler wins the race it clobbers the page with document.write() mid-navigation, discarding
    // the other handler's in-flight redirect even though the save already succeeded.
    if (e.defaultPrevented) return;
    if (form.dataset.ajaxBypass) { delete form.dataset.ajaxBypass; return; }
    if ('native' in form.dataset) return; // explicit opt-out
    // Read the action/method/target *attributes*, not the DOM properties: a form field named
    // "action" (several pages have <input name="action" value="...">) shadows form.action and
    // would otherwise resolve to that <input> element instead of the URL string.
    if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
    if (form.getAttribute('target')) return;
    var actionUrl = form.getAttribute('action') || location.href;

    e.preventDefault();
    var submitter = e.submitter;
    var formData = new FormData(form);
    if (submitter && submitter.name) formData.append(submitter.name, submitter.value);

    fetch(actionUrl, { method: 'POST', body: formData, credentials: 'same-origin' })
      .then(function (response) {
        if (isFileDownload(response)) return handleDownload(response);
        return response.text().then(function (html) { swapDocument(html, response.url); });
      })
      .catch(function () { nativeSubmit(form, submitter); });
  });
})();
