/* Inline before jQuery. Keep only bounded codes until the consented storefront is ready. */
(function (paths) {
    'use strict';
    let send = null, active = false;
    const queued = new Set();
    function permitted() {
        try { return /(?:^|;\s*)lca_consent=granted_v2(?:;|$)/.test(document.cookie); }
        catch (_) { return false; }
    }
    function source(raw) {
        if (!raw) return 'unknown';
        try {
            const url = new URL(raw, location.href);
            if (url.origin !== location.origin) return 'external';
            if (url.pathname === location.pathname) return 'inline';
            const name = url.pathname.replace(/\.min\.js$/, '.js');
            return Object.keys(paths).find(key => name.endsWith('/' + paths[key])) || 'unknown';
        } catch (_) { return 'unknown'; }
    }
    function observe(event) {
        try {
            if (queued.size >= 3 || !permitted()) return;
            let file, kind;
            if (event.target && event.target !== window) {
                if (event.target.tagName !== 'SCRIPT' || !event.target.src) return;
                file = event.target.src;
                kind = 'load';
            } else {
                const rejected = event.type === 'unhandledrejection';
                const error = rejected ? event.reason : event.error;
                const types = {TypeError:'type', ReferenceError:'reference', SyntaxError:'syntax',
                    RangeError:'range', QuotaExceededError:'quota', SecurityError:'security'};
                kind = (rejected ? 'promise' : 'error');
                const name = error && error.name;
                if (typeof name === 'string' && Object.prototype.hasOwnProperty.call(types, name)) kind = types[name];
                file = event.filename;
                if (!file && error && typeof error.stack === 'string') {
                    // Only inspect a frame, never the message. Safari uses function@URL.
                    const frame = error.stack.slice(0, 2048).match(/(?:^|\n)\s*(?:at\s+[^\n]*?(?:\(|\s)?|[^\n]*?@)(https?:\/\/[^\s)]+?):\d+:\d+\)?(?:\n|$)/);
                    if (frame) file = frame[1];
                }
            }
            const pair = source(file) + '_' + kind;
            if (queued.has(pair)) return;
            queued.add(pair);
            if (send) send(pair);
        } catch (_) { /* A throwing rejection object must not interrupt the page. */ }
    }
    function listen() {
        if (active || !permitted()) return;
        active = true;
        window.addEventListener('error', observe, true);
        window.addEventListener('unhandledrejection', observe);
    }
    window.lavkaScriptFaults = {
        start(callback) {
            if (!permitted()) return;
            listen();
            send = callback;
            queued.forEach(callback);
        },
        stop() {
            window.removeEventListener('error', observe, true);
            window.removeEventListener('unhandledrejection', observe);
            active = false;
            send = null;
            queued.clear();
        }
    };
    listen();
})