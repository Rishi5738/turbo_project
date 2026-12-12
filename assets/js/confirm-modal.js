/* Generic styled confirmation modal, replacing native window.confirm() popups and full-page
   "Delete X? [Delete] [Cancel]" screens. Any <form> whose submit button carries data-confirm="message"
   (optionally data-confirm-title / data-confirm-label) has its submit intercepted: this shows the shared
   #ppConfirmModal (markup in includes/footer.php) instead, and only actually submits the form if the
   user clicks the modal's confirm button. */
(function () {
  var modal, titleEl, msgEl, okBtn, cancelBtn, closeBtn;
  var pendingForm = null;

  // 'danger' (default) is for destructive actions (Delete): red warning icon, red trash button.
  // 'success' is for safe/positive actions (e.g. Store Inventory): green check icon, green check button.
  function open(title, message, label, variant) {
    if (variant === 'success') {
      titleEl.innerHTML = '<i class="fa-solid fa-circle-check me-2" style="color:var(--pp-green)"></i>' + title;
      okBtn.className = 'btn';
      okBtn.style.cssText = 'background:var(--pp-green);border-color:var(--pp-green);color:#fff';
      okBtn.innerHTML = '<i class="fa-solid fa-check me-1"></i>' + label;
    } else {
      titleEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation me-2" style="color:var(--pp-red)"></i>' + title;
      okBtn.className = 'btn btn-danger';
      okBtn.style.cssText = 'background:var(--pp-red);border-color:var(--pp-red);color:#fff';
      okBtn.innerHTML = '<i class="fa-solid fa-trash me-1"></i>' + label;
    }
    msgEl.textContent = message;
    modal.style.display = 'flex';
  }

  function close() {
    modal.style.display = 'none';
    pendingForm = null;
  }

  function init() {
    modal = document.getElementById('ppConfirmModal');
    if (!modal) return;
    titleEl = document.getElementById('ppConfirmTitle');
    msgEl = document.getElementById('ppConfirmMessage');
    okBtn = document.getElementById('ppConfirmOk');
    cancelBtn = document.getElementById('ppConfirmCancel');
    closeBtn = document.getElementById('ppConfirmClose');

    cancelBtn.addEventListener('click', close);
    closeBtn.addEventListener('click', close);
    modal.addEventListener('click', function (e) { if (e.target === modal) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && modal.style.display !== 'none') close(); });
    okBtn.addEventListener('click', function () {
      var f = pendingForm;
      close();
      if (f) {
        f.dataset.ppConfirmed = '1';
        if (f.requestSubmit) f.requestSubmit(); else f.submit();
      }
    });

    document.addEventListener('submit', function (e) {
      var form = e.target;
      if (form.dataset.ppConfirmed === '1') { delete form.dataset.ppConfirmed; return; }
      var btn = e.submitter || form.querySelector('button[type=submit]');
      var msg = btn && btn.dataset ? btn.dataset.confirm : null;
      if (!msg) return;
      e.preventDefault();
      pendingForm = form;
      open(btn.dataset.confirmTitle || 'Confirm', msg, btn.dataset.confirmLabel || 'Confirm', btn.dataset.confirmVariant);
    }, true);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();

  // Promise-based API for pages with their own JS-driven (AJAX/fetch) delete flows that used to call the
  // native window.confirm(): window.ppConfirm(message, {title, label}).then(function (ok) { ... }).
  window.ppConfirm = function (message, opts) {
    opts = opts || {};
    return new Promise(function (resolve) {
      if (!modal) { resolve(window.confirm(message)); return; }
      var settled = false;
      function settle(v) { if (settled) return; settled = true; cancelBtn.removeEventListener('click', onCancel); closeBtn.removeEventListener('click', onCancel); okBtn.removeEventListener('click', onOk); resolve(v); }
      function onCancel() { settle(false); }
      function onOk() { close(); settle(true); }
      cancelBtn.addEventListener('click', onCancel);
      closeBtn.addEventListener('click', onCancel);
      okBtn.addEventListener('click', onOk);
      pendingForm = null; // this confirmation isn't backing a form submit
      open(opts.title || 'Confirm', message, opts.label || 'Confirm', opts.variant);
    });
  };
})();
