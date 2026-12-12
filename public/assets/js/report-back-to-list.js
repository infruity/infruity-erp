// On a phone, Back (the button or the swipe) from a report page goes to the report list, wherever the report was opened
// from (the list, the menu or a link). The page puts a marker entry under itself in the history; going back onto that
// marker leaves for the list. Desktop keeps the normal Back.
(function (root) {
    'use strict';

    function init(listUrl, target) {
        var win = target || root;
        if (!listUrl || !win.matchMedia('(max-width: 767.98px)').matches) return;

        var state = win.history.state || {};
        // A reload keeps the history state: the marker is only put in once per visit.
        if (!state.erpReportGuard) {
            win.history.replaceState(Object.assign({}, state, { erpReportRoot: true }), '');
            win.history.pushState(Object.assign({}, state, { erpReportGuard: true }), '');
        }

        win.addEventListener('popstate', function (event) {
            if (!event.state || !event.state.erpReportRoot) return;
            var from = '';
            try { from = new URL(win.document.referrer).pathname; } catch (e) { /* no referrer */ }
            var list = new URL(listUrl, win.location.href).pathname;
            // Opened from the list itself: that entry is right below the marker, so one more step back lands on it.
            if (from === list) win.history.back();
            else win.location.replace(listUrl);
        });
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = { init: init };
    else if (root.document && root.document.currentScript) init(root.document.currentScript.dataset.listUrl);
})(typeof window !== 'undefined' ? window : globalThis);
