/**
 * Global Back Navigation Controller
 *
 * Ensures that clicking the Back button anywhere across the application navigates
 * to the immediately previous page in browser history, one page at a time.
 * If no previous page exists in browser history, falls back safely to the button's href.
 */
(function () {
  'use strict';

  var DEPTH_KEY = 'pp_history_depth';

  // 1. Track session navigation depth per tab
  try {
    var depth = parseInt(sessionStorage.getItem(DEPTH_KEY) || '0', 10);
    var navEntries = (window.performance && typeof window.performance.getEntriesByType === 'function')
      ? window.performance.getEntriesByType('navigation')
      : null;
    var navType = (navEntries && navEntries[0]) ? navEntries[0].type : '';

    if (navType === 'back_forward') {
      depth = Math.max(0, depth - 1);
    } else if (navType === 'reload') {
      if (depth < 1) depth = 1;
    } else {
      depth = depth + 1;
    }
    sessionStorage.setItem(DEPTH_KEY, depth.toString());
  } catch (e) {}

  // 2. Handle pageshow for bfcache
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) {
      try {
        var d = parseInt(sessionStorage.getItem(DEPTH_KEY) || '1', 10);
        sessionStorage.setItem(DEPTH_KEY, Math.max(1, d - 1).toString());
      } catch (err) {}
    }
  });

  // 3. Determine if we can safely go back in app history
  function canGoBackInApp() {
    try {
      var storedDepth = parseInt(sessionStorage.getItem(DEPTH_KEY) || '0', 10);
      if (storedDepth > 1) return true;
    } catch (e) {}

    if (document.referrer) {
      try {
        var ref = new URL(document.referrer);
        if (ref.origin === window.location.origin) {
          return window.history.length > 1;
        }
      } catch (e) {}
    }

    if (window.history && window.history.length > 1) {
      return true;
    }

    return false;
  }

  // 4. Central navigation handler
  function handleBackNavigation(e, targetEl) {
    if (e) {
      if (typeof e.preventDefault === 'function') e.preventDefault();
      if (typeof e.stopPropagation === 'function') e.stopPropagation();
      if (typeof e.stopImmediatePropagation === 'function') e.stopImmediatePropagation();
    }

    var fallbackHref = targetEl ? (targetEl.getAttribute('href') || '') : '';

    if (canGoBackInApp()) {
      window.history.back();
    } else if (fallbackHref && fallbackHref !== '#' && !fallbackHref.startsWith('javascript:')) {
      window.location.href = fallbackHref;
    } else {
      window.location.href = (window.APP_BASE_URL || '') + '/pages/dashboard.php';
    }
  }

  // 5. Expose globally so standalone templates can call window.appGoBack(fallbackHref, event)
  window.appGoBack = function (fallbackHref, evt) {
    handleBackNavigation(evt, { getAttribute: function () { return fallbackHref; } });
    return false;
  };

  // 6. Back / Cancel button detector
  function findBackButton(el) {
    if (!el || el.nodeType !== 1) return null;
    var btn = el.closest('a, button');
    if (!btn) return null;

    // Explicit back or cancel attribute or class
    if (btn.hasAttribute('data-back') || btn.classList.contains('topbar-back') || btn.classList.contains('btn-back') || btn.classList.contains('back-btn') ||
        btn.hasAttribute('data-cancel') || btn.classList.contains('btn-cancel') || btn.classList.contains('cancel-btn')) {
      return btn;
    }

    // Title attribute
    var title = (btn.getAttribute('title') || '').trim().toLowerCase();
    if (title === 'back' || title.startsWith('back to') || title.startsWith('back ') || title === 'cancel') {
      return btn;
    }

    // Aria-label attribute
    var aria = (btn.getAttribute('aria-label') || '').trim().toLowerCase();
    if (aria === 'back' || aria.startsWith('back to') || aria.startsWith('back ') || aria === 'cancel') {
      return btn;
    }

    // Arrow icon inside icon-btn or page-head or toolbar
    var icon = btn.querySelector('i.fa-arrow-left, i.fa-chevron-left, svg.fa-arrow-left');
    if (icon) {
      if (btn.classList.contains('icon-btn') || btn.closest('.page-head') || btn.closest('.toolbar') || btn.closest('.print-toolbar') || btn.closest('.print-doc')) {
        return btn;
      }
    }

    // Modal close/cancel buttons should be handled by modal logic, not page back
    if (btn.hasAttribute('data-bs-dismiss') || btn.closest('.modal') || btn.closest('.modal-content') || btn.closest('#modal') || (btn.getAttribute('onclick') || '').toLowerCase().includes('close') || (btn.getAttribute('onclick') || '').toLowerCase().includes('modal')) {
      return null;
    }

    // Text content check (ignoring unicode arrow symbols and spaces)
    var text = btn.textContent.replace(/[\u2190-\u21ff\s]+/g, ' ').trim().toLowerCase();
    if (text === 'back' || text.startsWith('back to ') || text.startsWith('back ')) {
      return btn;
    }

    // Form cancel button or cancel link
    if (text === 'cancel' || text === 'cancel edit') {
      return btn;
    }

    return null;
  }

  // 7. Global delegated click listener in capture phase
  document.addEventListener('click', function (e) {
    var backBtn = findBackButton(e.target);
    if (!backBtn) return;
    handleBackNavigation(e, backBtn);
  }, true);

  // 8. In-page Tab navbar scroll preservation (.tab-pp, .stage-track, a.t, etc.)
  document.addEventListener('click', function (e) {
    var tabLink = e.target.closest('.tab-pp a, .stage-track a, .stage-dot, a.t');
    if (tabLink && tabLink.href && !tabLink.href.startsWith('javascript:') && !tabLink.href.includes('#')) {
      try {
        sessionStorage.setItem('pp_tab_scroll_y', String(window.scrollY));
        sessionStorage.setItem('pp_tab_scroll_path', window.location.pathname);
      } catch (err) {}
    }
  }, true);

  // Restore in-page scroll position if navigated via in-page tab navbar
  try {
    var savedTabY = sessionStorage.getItem('pp_tab_scroll_y');
    var savedTabPath = sessionStorage.getItem('pp_tab_scroll_path');
    if (savedTabY !== null && savedTabPath === window.location.pathname) {
      sessionStorage.removeItem('pp_tab_scroll_y');
      sessionStorage.removeItem('pp_tab_scroll_path');
      var targetTabY = parseInt(savedTabY, 10) || 0;
      if (targetTabY > 0) {
        window.scrollTo({ top: targetTabY, behavior: 'instant' });
        setTimeout(function () {
          window.scrollTo({ top: targetTabY, behavior: 'instant' });
        }, 30);
        setTimeout(function () {
          window.scrollTo({ top: targetTabY, behavior: 'instant' });
        }, 100);
      }
    }
  } catch (err) {}
})();
