/* Auto-submits any ".list-search-box" search field (the filter_bar_html() search input, used across
   list pages) a short pause after typing stops, so results filter live without Enter or a search button.
   Enter still submits immediately, matching the field's previous plain-form behavior. */
(function () {
  var DEBOUNCE_MS = 450;
  var timers = new WeakMap();

  function bind(el) {
    if (el.dataset.liveSearchBound) return;
    el.dataset.liveSearchBound = '1';
    el.addEventListener('input', function () {
      var form = el.form;
      if (!form) return;
      clearTimeout(timers.get(el));
      timers.set(el, setTimeout(function () { form.submit(); }, DEBOUNCE_MS));
    });
  }

  function scan(root) {
    Array.prototype.forEach.call((root || document).querySelectorAll('.list-search-box'), bind);
  }

  // Each debounced submit is a full page reload, which would otherwise drop focus out of the search box
  // and force a re-click before the next keystroke - restore focus (cursor at the end) whenever the box
  // already has a value, so typing a multi-word search feels continuous instead of one word at a time.
  function restoreFocus(el) {
    if (!el.value) return;
    el.focus();
    var len = el.value.length;
    try { el.setSelectionRange(len, len); } catch (_) {}
  }

  function init() {
    scan();
    Array.prototype.forEach.call(document.querySelectorAll('.list-search-box'), restoreFocus);
    new MutationObserver(function (muts) {
      muts.forEach(function (m) {
        Array.prototype.forEach.call(m.addedNodes, function (n) {
          if (n.nodeType !== 1) return;
          if (n.classList && n.classList.contains('list-search-box')) bind(n); else scan(n);
        });
      });
    }).observe(document.body, { childList: true, subtree: true });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
