/* Inline before the deferred supervisor. A missing footer cannot run its own detector. */
(function (c) {
    'use strict';
    if (!c || !c.pageProbe || c.receipt || c.takePageCheck) return;
    var claimed = false;
    c.takePageCheck = function (started) {
        if (claimed) return '';
        var flags = (document.getElementById('lca-page-end') ? '1' : '0') +
            (started ? '1' : '0') + (typeof window.jQuery === 'function' ? '1' : '0');
        claimed = true;
        return c.pageProbe + '.' + flags;
    };
    // Normally the first queue read has already claimed the check. Only a
    // missing startup needs one counter-only POST, without draining Woo events.
    window.addEventListener('load', function () {
        try {
            if (claimed || document.prerendering ||
                !/(?:^|;\s*)lca_consent=granted_v2(?:;|$)/.test(document.cookie)) return;
            var body = new URLSearchParams({action:'lca_events', nonce:c.nonce,
                observation_only:'1', page_check:c.takePageCheck(false)});
            fetch(c.url, {method:'POST', credentials:'same-origin', mode:'same-origin',
                referrerPolicy:'no-referrer', body:body}).catch(function () {});
        } catch (_) { /* Diagnostics cannot interrupt navigation. */ }
    }, {once:true});
})(window.lavkaAnalyticsConfig);
