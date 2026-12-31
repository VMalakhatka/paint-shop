/* Basic consent mode: no Google library/request before a positive choice. */
(function bootStorefront() {
    'use strict';
    // Normally deferred. Also tolerate a theme stripping defer or loading
    // jQuery later among the deferred scripts. EOF may precede the footer.
    if (document.readyState === 'loading' ||
        (document.readyState === 'interactive' && !window.jQuery && document.currentScript?.defer)) {
        document.addEventListener('DOMContentLoaded', bootStorefront, {once:true});
        return;
    }
    if (!document.body || typeof window.lavkaAnalyticsConsent === 'function') return;
    var c = window.lavkaAnalyticsConfig;
    if (!c || !/^G-[A-Z0-9]{6,20}$/.test(c.id)) return;
    var basket = c.cart || c.events.find(function (e) {
        return e.name === 'view_cart' || e.name === 'begin_checkout';
    })?.params || {};
    var granted = false, started = false, flushing = false, flushPending = false, ux = null, stopMakers = null;
    // A finite cause set, never text, URLs, form values or the support reference.
    var problems = new Set(), diagnosticReady = false, attemptInTurn = false;
    var originalCategories = ['terms', 'contact', 'address', 'city', 'point', 'directory', 'shipping', 'payment', 'connection', 'other'];
    var categories = Array.isArray(c.issueCodes) ? c.issueCodes : originalCategories;
    var problemSince = 0, reviewFailed = false, detailsReady = false, unknownTimer;
    function resetProblems() {
        clearTimeout(unknownTimer);
        problems.clear();
        reviewFailed = false;
        problemSince = 0;
        storage.remove('lca_problems');
    }
    function expireProblems() {
        if (problemSince && (Date.now() < problemSince || Date.now() - problemSince >= 1800000)) resetProblems();
    }
    function restoreProblems() {
        if (cookie() !== 'granted_v2' || problemSince) return;
        try {
            var stored = JSON.parse(storage.get('lca_problems') || 'null');
            if (!stored) return;
            if (stored.segment !== c.segment || !Number.isSafeInteger(stored.at) || stored.at <= 0 ||
                !Array.isArray(stored.codes) || stored.codes.length > categories.length) return resetProblems();
            problemSince = stored.at;
            stored.codes.forEach(function (code) { if (categories.includes(code)) problems.add(code); });
            expireProblems();
        } catch (_) { resetProblems(); }
    }
    function basicCode(code) {
        if (originalCategories.includes(code)) return code;
        if (['phone_missing','phone','email_missing','email','name'].includes(code)) return 'contact';
        if (['postcode','saved_address','courier'].includes(code)) return 'address';
        if (['ttn','quote'].includes(code)) return 'shipping';
        if (['wayforpay','cod'].includes(code)) return 'payment';
        return 'connection';
    }
    var emitted = new Set(), pageEventsSent = false;
    var tagReady = false, tagFailed = false, paymentTimer, paymentChecks = 0;
    var storage = {
        get: function (key) { try { return sessionStorage.getItem(key); } catch (_) { return null; } },
        set: function (key, value) { try { sessionStorage.setItem(key, value); return true; } catch (_) { return false; } },
        remove: function (key) { try { sessionStorage.removeItem(key); } catch (_) {} }
    };
    function cookie() {
        var value;
        try { value = document.cookie; } catch (_) { return ''; }
        var match = value.match(/(?:^|;\s*)lca_consent=(granted_v2|granted|denied)(?:;|$)/);
        return match ? match[1] : '';
    }
    function permitted() { return ['granted', 'granted_v2'].includes(cookie()); }
    // This optional store-only channel never calls send(), dataLayer or Google.
    function supportAllowed() {
        return cookie() === 'granted_v2' && /(?:^|;\s*)lca_support=allow[12](?:;|$)/.test(document.cookie);
    }
    function warehouseAllowed() {
        return c.surface === 'cart' && c.segment === 'wholesale' && !!c.journalNonce &&
            cookie() === 'granted_v2' && /(?:^|;\s*)lca_support=allow2(?:;|$)/.test(document.cookie);
    }
    // Keep diagnostics scoped to this document when the browser allows the
    // consent cookie but refuses tab storage. Never create a persistent fallback.
    var memoryFlow = '', journalCauses = new Set(), supportEpoch = 0;
    if (c.journalRetry) window.addEventListener('pagehide', function () { ++supportEpoch; });
    function randomReference() {
        return Array.from(window.crypto.getRandomValues(new Uint8Array(16)),
            function (b) { return b.toString(16).padStart(2, '0'); }).join('');
    }
    function clearFlow() {
        ++supportEpoch;
        memoryFlow = '';
        journalCauses.clear();
        storage.remove('lca_flow');
        var field = document.querySelector('input[name="lca_flow"]');
        if (field) field.remove();
    }
    function supportFlow(create) {
        if (!c.journalNonce || !supportAllowed()) return '';
        var raw = memoryFlow || storage.get('lca_flow') || '';
        var pair = raw.split('.');
        var elapsed = Date.now() - Number(pair[1]);
        if (!/^[a-f0-9]{32}$/.test(pair[0]) || !(elapsed >= 0 && elapsed < 1800000)) {
            clearFlow();
            if (!create || !window.crypto || !window.crypto.getRandomValues) return '';
            pair[0] = randomReference();
            raw = pair[0] + '.' + Date.now();
            if (!storage.set('lca_flow', raw)) memoryFlow = raw;
        }
        if (checkoutForm) {
            var field = checkoutForm.querySelector('input[name="lca_flow"]');
            if (!field) {
                field = document.createElement('input');
                field.type = 'hidden';
                field.name = 'lca_flow';
                checkoutForm.appendChild(field);
            }
            field.value = pair[0];
        }
        return pair[0];
    }
    // At most one replay, in this document, with the original payload. A
    // server-confirmed unique key is required before a write can be retried.
    async function postIssue(body, epoch, scope, startedAt, replay) {
        var timer;
        try {
            if (replay) {
                var pair = (memoryFlow || storage.get('lca_flow') || '').split('.');
                var age = Date.now() - Number(pair[1]);
                if (epoch !== supportEpoch || !supportAllowed() || !(age >= 0 && age < 1800000) ||
                    pair[0] !== body.get('lca_flow') || Date.now() - startedAt > 12000 ||
                    scope !== /(?:^|;\s*)lca_support=allow2(?:;|$)/.test(document.cookie)) return;
            }
            var options = {method:'POST', credentials:'same-origin', mode:'same-origin', keepalive:true,
                referrerPolicy:'no-referrer', body:body};
            if (body.has('delivery_id') && window.AbortController) {
                var controller = new AbortController();
                options.signal = controller.signal;
                timer = setTimeout(function () { controller.abort(); }, 5000);
            }
            var response = await fetch(c.url, options);
            if (response.ok) {
                var ack = await response.json();
                if (ack && typeof ack.success === 'boolean') return;
            } else if (![408, 500, 502, 503, 504].includes(response.status)) return;
        } catch (_) {
            // Network error, timeout or lost/truncated acknowledgement.
        } finally {
            clearTimeout(timer);
        }
        if (!replay && body.has('delivery_id') && epoch === supportEpoch) {
            setTimeout(function () { postIssue(body, epoch, scope, startedAt, true); }, 600 + Math.random() * 400);
        }
    }
    function localIssue(code, cart, oncePerCause) {
        try {
            var flow = supportFlow(true);
            if (!flow) return;
            if (oncePerCause) {
                if (journalCauses.has(code)) return;
                journalCauses.add(code);
            }
            var body = new URLSearchParams({action:'lca_issue', nonce:c.journalNonce, lca_flow:flow,
                lca_device:/Mobi/i.test(navigator.userAgent) ? 'mobile' : (/iPad|Tablet/i.test(navigator.userAgent) ? 'tablet' : 'desktop'),
                code:code});
            if (cart) {
                body.set('product_id', cart.product);
                body.set('requested', cart.requested);
                if (cart.accepted != null) body.set('accepted', cart.accepted);
            }
            if (c.journalRetry && window.crypto && window.crypto.getRandomValues) body.set('delivery_id', randomReference());
            postIssue(body, supportEpoch, /(?:^|;\s*)lca_support=allow2(?:;|$)/.test(document.cookie), Date.now(), false);
        } catch (_) { /* A missing diagnostic cannot interrupt shopping. */ }
    }
    function supportChoice(allowed) {
        try {
            document.cookie = 'lca_support=' + (allowed ? 'allow2;Max-Age=15552000' : ';Max-Age=0') +
                ';Path=/;SameSite=Lax' + (location.protocol === 'https:' ? ';Secure' : '');
        } catch (_) { allowed = false; }
        if (!allowed) clearFlow();
    }
    function referrer() {
        try { var url = new URL(document.referrer); return url.origin + '/'; } catch (_) { return ''; }
    }
    function campaign() {
        var previous = storage.get('lca_source');
        var data = {}; try { data = previous ? JSON.parse(previous) : {}; } catch (_) {}
        var params = new URLSearchParams(location.search);
        var valid = function (v) { return /^[a-zA-Z0-9._-]{1,60}$/.test(v || '') && !/\d{5,}/.test(v) ? v : ''; };
        if (params.has('utm_source')) {
            data = {source:valid(params.get('utm_source')), medium:valid(params.get('utm_medium')), campaign:valid(params.get('utm_campaign'))};
        } else if (!data.source) {
            try {
                var host = new URL(document.referrer).hostname;
                if (host !== location.hostname && !/(?:wayforpay|paypal|liqpay|googlepay|privat24|novapay|pumb)/i.test(host)) {
                    data = {source:valid(host), medium:/google|bing|duckduckgo/.test(host) ? 'organic' : 'referral', campaign:''};
                }
            } catch (_) {}
        }
        if (!data.source) data = {source:'direct', medium:'none', campaign:''};
        data.device = /Mobi/i.test(navigator.userAgent) ? 'mobile' : (/iPad|Tablet/i.test(navigator.userAgent) ? 'tablet' : 'desktop');
        storage.set('lca_source', JSON.stringify(data));
        var form = document.querySelector('form.checkout');
        if (form) {
            var input = form.querySelector('input[name="lca_attribution"]');
            if (!input) { input = document.createElement('input'); input.type = 'hidden'; input.name = 'lca_attribution'; form.appendChild(input); }
            input.value = JSON.stringify(cookie() === 'granted_v2' ? Object.assign({}, data, {tag_loaded:tagReady, tag_failed:tagFailed}) : data);
        }
        return data;
    }
    function send(name, params, key) {
        if (!granted || !started || !permitted()) return;
        if (key && (emitted.has(key) || storage.get('lca_seen_' + key))) return;
        var p = Object.assign({}, params, {send_to:c.id, customer_segment:c.segment, page_location:c.page, page_referrer:referrer(), page_title:'Storefront'});
        if (c.debug) p.debug_mode = true;
        try { window.gtag('event', name, p); } catch (_) { return; }
        if (ux && ['view_item','add_to_cart','begin_checkout','checkout_accepted','view_search_results'].includes(name)) ux.event(name, params);
        if (key) {
            emitted.add(key);
            // Do not suppress a fallback in the next document if gtag never finished loading.
            if (tagReady || !params.transaction_id) storage.set('lca_seen_' + key, '1');
        }
    }
    function ajaxCanceled(xhr, reason) {
        return reason === 'abort' || reason === 'canceled' || xhr.statusText === 'abort' || xhr.statusText === 'canceled';
    }
    function reviewRejected(data) {
        return data?.has_errors === true || data?.result === 'failure' || data?.success === false;
    }
    // Extra diagnostics only after the updated notice. No text, URLs, element
    // identifiers, exact durations, coordinates, exception details or payloads.
    function observeShop() {
        var seen = new Set(), pending = new Map(), last = null, requests = new WeakMap();
        var counts = {cart:0, review:0}, $ = window.jQuery, active = true;
        var page = ['item','catalog','cart','checkout'].includes(c.surface) ? c.surface : 'other';
        function allowed() {
            return active && granted && started && cookie() === 'granted_v2';
        }
        function once(key) {
            if (!allowed() || seen.has(key)) return;
            seen.add(key);
            send('ux_' + key, {});
        }
        function bucket(name, ms, a, b) {
            if (allowed() && Number.isFinite(ms) && ms >= 0)
                send('ux_' + name + (ms < a ? '_fast' : ms < b ? '_mid' : '_slow'), {});
        }
        function loaded() {
            if (!allowed() || !window.performance || !performance.getEntriesByType) return;
            var nav = performance.getEntriesByType('navigation')[0];
            if (nav && nav.loadEventEnd > 0) bucket('load', nav.loadEventEnd, 2000, 4000);
        }
        function loadTick() { setTimeout(loaded, 0); }
        if (document.readyState === 'complete') loadTick();
        else window.addEventListener('load', loadTick, {once:true});
        function fault() { once('js_' + page); }
        const faults = window.lavkaScriptFaults;
        if (faults) {
            faults.start(function (pair) {
                fault();
                once('jsd_' + page + '_' + pair);
            });
        } else {
            window.addEventListener('error', fault);
            window.addEventListener('unhandledrejection', fault);
        }

        // A tab-local clock starts at the first observed step, with a 30-minute
        // expiry and no link between retail and wholesale or different tabs.
        var clockKey = 'lca_ux_clock', clock = {};
        try {
            var stored = JSON.parse(storage.get(clockKey) || '{}');
            if (stored.segment === c.segment) {
                ['item','add','checkout','empty'].forEach(function (k) {
                    var age = Date.now() - stored[k];
                    if (Number.isFinite(stored[k]) && age >= 0 && age < 1800000) clock[k] = stored[k];
                });
                storage.set(clockKey, JSON.stringify(Object.assign({segment:c.segment}, clock)));
            } else storage.remove(clockKey);
        } catch (_) {}
        var ttl = 1800000;
        function event(name, params) {
            if (!allowed()) return;
            var now = Date.now(), changed = false;
            function valid(k) { return Number.isFinite(clock[k]) && now >= clock[k] && now - clock[k] < ttl; }
            function mark(k) { if (!valid(k)) { clock[k] = now; changed = true; } }
            function finish(k, metric) {
                if (valid(k)) bucket(metric, now - clock[k], 60000, 300000);
                delete clock[k]; changed = true;
            }
            if (name === 'view_item') mark('item');
            if (name === 'add_to_cart') {
                if (valid('item')) finish('item', 'item_add');
                if (!valid('checkout')) mark('add');
                responded('add');
            }
            if (name === 'begin_checkout') { finish('add', 'add_checkout'); mark('checkout'); }
            if (name === 'checkout_accepted') {
                finish('checkout', 'checkout_done');
                clock = {};
                responded('checkout');
            }
            if (name === 'view_search_results') {
                if (params.search_empty === true) {
                    mark('empty');
                    once(c.filtered ? 'empty_filtered' : 'empty_plain');
                } else if (params.search_empty === false && valid('empty')) {
                    once('search_recovered'); delete clock.empty; changed = true;
                }
            }
            if (changed) {
                clock.segment = c.segment;
                storage.set(clockKey, JSON.stringify(clock));
            }
        }

        function responded(key) { clearTimeout(pending.get(key)); pending.delete(key); }
        function reset() { pending.forEach(function (timer) { clearTimeout(timer); }); pending.clear(); last = null; }
        function click(e) {
            if (!e.isTrusted || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || !(e.target instanceof Element)) return;
            var el = e.target.closest('#place_order,.add_to_cart_button,.single_add_to_cart_button,.pc-qo-addall,button[type="submit"],input[type="submit"]');
            if (!el || el.disabled || el.getAttribute('aria-disabled') === 'true' || el.closest('#pcoe-maker-guest')) return;
            var key = el.id === 'place_order' ? 'checkout' :
                el.matches('.add_to_cart_button,.single_add_to_cart_button,.pc-qo-addall') ? 'add' :
                el.form && el.form.querySelector('#psu-catalog-search') ? 'search' : '';
            if (!key || !allowed()) return;
            var now = Date.now();
            if (last && last.el === el && now >= last.time && now - last.time < 1000) once('repeat_' + key);
            last = {el:el, time:now};
            if (pending.has(key)) return;
            pending.set(key, setTimeout(function () {
                pending.delete(key);
                if (key === 'search' && !document.hidden && el.isConnected && el.form && el.form.getAttribute('aria-busy') === 'true') {
                    once('search_wait');
                    return;
                }
                if (document.hidden || !el.isConnected || el.disabled || el.matches('.loading,.added,[aria-busy="true"]') ||
                    el.closest('.processing,[aria-busy="true"]') || (el.form && el.form.querySelector(':invalid'))) return;
                once('quiet_' + key);
            }, 3000));
        }
        document.addEventListener('click', click, true);
        window.addEventListener('pagehide', reset);
        function ajaxStart(_, xhr, settings) {
            if (!active) return;
            var url = String(settings.url || ''), action = typeof settings.data === 'string' ? settings.data : '';
            var key = /[?&]wc-ajax=update_order_review(?:&|$)/.test(url) ? 'review' :
                /(?:^|&)action=(?:pc_cart_update_item|pc_cart_adjust)(?:&|$)/.test(action) ||
                (page === 'cart' && /(?:^|&)update_cart=/.test(action)) ? 'cart' : '';
            // The timing sample is capped. Later errors still matter on a large order.
            if (key && allowed()) requests.set(xhr, {key:key, start:performance.now()});
            if (page === 'cart') {
                if (/(?:^|&)action=pc_cart_update_item(?:&|$)/.test(action)) once('cart_watch');
                if (/(?:^|&)action=pc_cart_refresh_nonce(?:&|$)/.test(action)) once('cart_retry');
            }
            if (/[?&]wc-ajax=checkout(?:&|$)/.test(url)) responded('checkout');
            if (/[?&]wc-ajax=add_to_cart(?:&|$)/.test(url) || /(?:^|&)action=pc_bulk_add_to_cart(?:&|$)/.test(action)) responded('add');
        }
        function ajaxFailed(_, xhr, settings, reason) {
            var req = requests.get(xhr);
            if (!req) return;
            // A JSON parser failure can leave HTTP 200 / OK on the jqXHR.
            // Keep only the outcome until ajaxComplete, never the error text.
            req.canceled = ajaxCanceled(xhr, reason);
            req.failed = true;
        }
        function ajaxEnd(_, xhr) {
            var req = requests.get(xhr);
            if (!req) return;
            requests.delete(xhr);
            if (!allowed() || req.canceled || ajaxCanceled(xhr)) return;
            if (req.failed || xhr.status < 200 || xhr.status >= 300 || reviewRejected(xhr.responseJSON)) {
                once(req.key + '_failed'); return;
            }
            if (counts[req.key] >= 3) return;
            counts[req.key]++;
            bucket(req.key, performance.now() - req.start, 1000, 3000);
        }
        // Only fixed outcome names enter GA4, never the local support payload.
        function cartOutcome(e) {
            switch (e.detail && e.detail.code) {
                case 'recovered': once('cart_auto'); break;
                case 'manual': once('cart_manual'); break;
                case 'cart_failed': once('cart_unconfirmed'); break;
                case 'changed': once('cart_reload'); break;
            }
        }
        if (page === 'cart') document.addEventListener('pc_cart_diagnostic', cartOutcome);
        if ($) {
            $(document).on('ajaxSend.lcaUX', ajaxStart).on('ajaxError.lcaUX', ajaxFailed).on('ajaxComplete.lcaUX', ajaxEnd);
            $(document.body).on('psu_terms_blocked.lcaUX checkout_error.lcaUX', function () { responded('checkout'); })
                .on('psu_review_blocked.lcaUX', function () { if (page === 'checkout') once('blocked_checkout'); })
                .on('added_to_cart.lcaUX', function () { responded('add'); });
        }
        return {event:event, stop:function () {
            active = false;
            reset();
            window.removeEventListener('load', loadTick);
            if (faults) faults.stop();
            window.removeEventListener('error', fault);
            window.removeEventListener('unhandledrejection', fault);
            window.removeEventListener('pagehide', reset);
            document.removeEventListener('click', click, true);
            document.removeEventListener('pc_cart_diagnostic', cartOutcome);
            if ($) { $(document).off('.lcaUX'); $(document.body).off('.lcaUX'); }
        }};
    }
    function lists() {
        var items = [];
        document.querySelectorAll('[data-lca-item]').forEach(function (node, index) {
            try { var item = JSON.parse(node.getAttribute('data-lca-item')); item.index = index; items.push(item); } catch (_) {}
        });
        // Quick-order page uses its own WP_Query: serialize only publicly displayed SKU/name,
        // not localized price strings. Mutations still come from server Woo hooks.
        document.querySelectorAll('.pc-qo-row[data-id]').forEach(function (node) {
            var sku = node.querySelector('.pc-qo-sku'), title = node.querySelector('.pc-qo-title');
            if (sku && title) items.push({item_id:sku.textContent.trim() === '—' ? 'woo:' + node.dataset.id : sku.textContent.trim(),
                item_name:title.textContent.trim(), quantity:1, index:items.length});
        });
        for (var i = 0; i < items.length; i += 200) {
            send('view_item_list', {currency:c.currency, item_list_id:document.querySelector('.pc-qo-wrap') ? 'quick_order' : 'catalog', items:items.slice(i, i+200)});
        }
    }
    // The response also contains private redirect data. Pass only our server-built fields.
    function purchase(params, orderId) {
        if (!params || typeof params.transaction_id !== 'string' || !/^woo-[1-9][0-9]*$/.test(params.transaction_id) ||
            (orderId != null && params.transaction_id !== 'woo-' + orderId) ||
            !Array.isArray(params.items) || !params.items.length || !Number.isFinite(params.value)) return;
        send('purchase', {
            transaction_id:params.transaction_id, currency:params.currency, value:params.value,
            shipping:params.shipping, tax:params.tax, items_truncated:!!params.items_truncated,
            payment_state:params.payment_state,
            items:params.items.slice(0,200).map(function (item) {
                return {item_id:item.item_id, item_name:item.item_name, price:item.price, quantity:item.quantity};
            })
        }, 'purchase:' + params.transaction_id);
    }
    function deliver(event) {
        if (event.name === 'purchase') { purchase(event.params); return; }
        if (event.name === 'payment_confirmed') {
            var p = event.params;
            if (!p || typeof p.transaction_id !== 'string' || !/^woo-[1-9][0-9]*$/.test(p.transaction_id) ||
                p.payment_type !== 'wayforpay' || p.payment_state !== 'confirmed' || p.currency !== 'UAH' ||
                !Number.isFinite(p.value) || p.value <= 0) return;
            send('payment_confirmed', {transaction_id:p.transaction_id, currency:p.currency, value:p.value,
                payment_type:p.payment_type, payment_state:p.payment_state}, 'payment_confirmed:' + p.transaction_id);
            return;
        }
        var key = event.params.transaction_id ? event.name + ':' + event.params.transaction_id : event.id;
        send(event.name, event.params, key);
    }
    var queueEpoch = 0, lastReceipt = '', observeOnce = true, savedGrant = false;
    if (c.delivery) window.addEventListener('pagehide', function () { ++queueEpoch; flushPending = false; });
    async function readQueue(body, epoch) {
        for (var attempt = 0; attempt < 2; attempt++) {
            if (epoch !== queueEpoch || !granted || !permitted()) return;
            if ((body.has('observation') || body.has('grant_saved') || body.has('page_check')) && cookie() !== 'granted_v2') return;
            var controller = window.AbortController ? new AbortController() : null;
            var timeout = controller ? setTimeout(function () { controller.abort(); }, 8000) : null;
            try {
                var response = await fetch(c.url, {method:'POST', credentials:'same-origin', mode:'same-origin',
                    referrerPolicy:'no-referrer', body:body, signal:controller ? controller.signal : undefined});
                if (response.ok) {
                    var result = await response.json();
                    if (result && result.success === false) return;
                    if (result && result.success && result.data && Array.isArray(result.data.events)) {
                        // A failed observation write must not hold up the cart or a purchase.
                        // Retry only those counters, once, with the original idempotency key.
                        if (result.data.observation_saved === false && body.has('batch') && !body.has('retry')) {
                            var counters = new URLSearchParams(body);
                            counters.delete('received');
                            counters.set('retry', '1');
                            counters.set('observation_only', '1');
                            setTimeout(function () { readQueue(counters, epoch).catch(function () {}); }, 850);
                        }
                        return result.data;
                    }
                } else if (![408,500,502,503,504].includes(response.status)) return;
            } catch (_) {
                // Transport failure, timeout or truncated JSON. Only re-read this batch.
            } finally { clearTimeout(timeout); }
            if (attempt || !body.has('batch') || body.has('retry')) return;
            body.set('retry', '1');
            await new Promise(function (resolve) { setTimeout(resolve, 850); });
        }
    }
    function flush() {
        if (!granted || !permitted()) return;
        if (flushing) { flushPending = true; return; }
        var epoch = queueEpoch;
        var data = new URLSearchParams({action:'lca_events', nonce:c.nonce});
        if (cookie() === 'granted_v2') {
            if (savedGrant) { data.set('grant_saved', '1'); savedGrant = false; }
            if (!c.receipt && typeof c.takePageCheck === 'function') {
                try {
                    var check = c.takePageCheck(true);
                    if (check) data.set('page_check', check);
                } catch (_) { /* Keep the queue available even if a probe fails. */ }
            }
            if (observeOnce && c.observation && (c.observation.indexOf('checkout_open.') !== 0 || checkoutForm)) {
                data.set('observation', c.observation);
                observeOnce = false;
            }
        }
        try {
            if (c.delivery && window.crypto && window.crypto.getRandomValues) {
                data.set('batch', randomReference());
                var receipt = (lastReceipt || storage.get('lca_received') || '').split('.');
                var age = Date.now() - Number(receipt[1]);
                if (/^[a-f0-9]{32}$/.test(receipt[0]) && age >= 0 && age < 1800000) data.set('received', receipt[0]);
                else storage.remove('lca_received');
            }
        } catch (_) { /* Keep one-shot collection if browser randomness is unavailable. */ }
        flushing = true;
        readQueue(data, epoch).then(function (batch) {
            if (!batch || epoch !== queueEpoch || !granted || !permitted()) return;
            // Confirms browser receipt only. Never resend an event already handed to gtag.
            if (data.has('batch')) {
                lastReceipt = typeof batch.receipt === 'string' && /^[a-f0-9]{32}$/.test(batch.receipt) ? batch.receipt + '.' + Date.now() : '';
                if (lastReceipt) storage.set('lca_received', lastReceipt);
                else storage.remove('lca_received');
            }
            batch.events.forEach(deliver);
            // After guest association the protected page has no inline purchase.
            // The Woo session can still have an eligible card order, even after
            // the purchase was recovered on a previous page.
            if (batch.waiting && c.receipt && paymentChecks < 3) {
                clearTimeout(paymentTimer);
                paymentTimer = setTimeout(function checkPayment() {
                    if (epoch !== queueEpoch || !granted || !permitted()) return;
                    if (document.hidden) {
                        document.addEventListener('visibilitychange', checkPayment, {once:true});
                    } else flush();
                }, [5000, 10000, 25000][paymentChecks++]);
            }
        }).catch(function () {}).finally(function () {
            flushing = false;
            if (flushPending) { flushPending = false; flush(); }
        });
    }
    // One Woo response may synchronously announce both an item change and a
    // fragment refresh. Merge those signals, but drain again for a later mutation.
    var flushScheduled = false;
    function cartChanged(event) {
        // A fragment refresh alone (e.g. at page load) is not a new cart mutation.
        if (!granted || flushScheduled || (flushing && event?.type === 'wc_fragments_refreshed')) return;
        flushScheduled = true;
        Promise.resolve().then(function () { flushScheduled = false; flush(); });
    }
    // One of each step per document, including a return from the back/forward cache.
    // No persistent identifiers or forwarding of link text, URL parameters or form data.
    var makerSteps = new Set();
    function observeMakers() {
        var target = null;
        if (c.makerUrl) {
            try { target = new URL(c.makerUrl, location.href); } catch (_) { /* Other offers still work. */ }
        }
        var pending = [], timer, observer, active = true;
        // The server renders these links. Never forward a configurable URL, label or arbitrary data attribute.
        var views = new Map();
        if (target && makerBanner) views.set(makerBanner, 'banner_view');
        document.querySelectorAll('a.psu-cooperation-link[href]').forEach(function (link) {
            var offer = link.dataset.offer, placement = link.dataset.placement;
            if (link.origin !== location.origin || !['makers','schools','wholesale','promotions'].includes(offer)
                || !['category','product'].includes(placement)) return;
            views.set(link, (offer === 'makers' ? 'maker' : offer) + '_' + placement + '_view');
        });
        function allowed() {
            return active && granted && started && cookie() === 'granted_v2';
        }
        function submit() {
            clearTimeout(timer);
            if (!pending.length) return;
            var events = pending.splice(0).join(',');
            if (!allowed()) return;
            var body = new URLSearchParams({action:'pcoe_maker_event', nonce:c.makerNonce, events:events});
            // Never delay navigation or retry an uncertain increment.
            fetch(c.url, {method:'POST', mode:'same-origin', credentials:'same-origin', referrerPolicy:'no-referrer',
                keepalive:true, body:body}).catch(function () {});
        }
        function step(key, click, offer) {
            if (document.hidden || document.prerendering || makerSteps.has(key) || !allowed()) return;
            makerSteps.add(key);
            // Keep each comma-separated ASCII batch within the collector's 128-byte limit.
            if (pending.join(',').length + 1 + key.length > 128) submit();
            pending.push(key);
            send(offer ? key : 'maker_' + key, {});
            if (click) submit();
            else if (pending.length === 1) timer = setTimeout(submit, 8000);
        }
        function click(e) {
            if (!e.isTrusted || (e.type === 'auxclick' && e.button !== 1)) return;
            var link = e.target.closest('a[href]');
            if (!link || link.closest('.pcoe-guest, .pcoe-guest-link')) return;
            if (link.matches('.psu-cooperation-link')) {
                if (views.has(link)) step(views.get(link).replace(/_view$/, '_click'), true, true);
                return;
            }
            if (!target) return;
            if (makerPage && link.matches('.lavka-makers .lm-hero a.lm-button')) step('cta_top', true);
            else if (makerPage && link.matches('.lavka-makers .lm-contact a.lm-button')) step('cta_bottom', true);
            // The cooperation menu can also contain links for schools and retailers.
            else if (link.origin === target.origin && link.pathname.replace(/\/$/, '') === target.pathname.replace(/\/$/, '')
                && (!target.search || link.search === target.search)) {
                if (link === makerBanner) step('banner_click', true);
                else if (link.closest('.psu-makers-link, #psu-primary-menu')) step('menu_click', true);
                else if (link.closest('.psu-site-footer__cooperation')) step('footer_click', true);
            }
        }
        if (views.size && 'IntersectionObserver' in window) {
            observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (!entry.isIntersecting || entry.intersectionRatio < 0.5 ||
                        !entry.intersectionRect.width || !entry.intersectionRect.height) return;
                    var key = views.get(entry.target);
                    step(key, false, entry.target !== makerBanner);
                    if (makerSteps.has(key)) observer.unobserve(entry.target);
                });
            }, {threshold:0.5});
        }
        function visibility() {
            if (document.hidden || document.prerendering) {
                if (observer) observer.disconnect();
                submit();
                return;
            }
            if (target && makerPage) step('landing_view', false);
            if (observer) views.forEach(function (key, link) {
                if (!makerSteps.has(key)) observer.observe(link);
            });
        }
        document.addEventListener('click', click, true);
        document.addEventListener('auxclick', click, true);
        document.addEventListener('visibilitychange', visibility);
        window.addEventListener('pagehide', submit);
        visibility();
        return function () {
            active = false;
            pending.length = 0;
            clearTimeout(timer);
            if (observer) observer.disconnect();
            document.removeEventListener('click', click, true);
            document.removeEventListener('auxclick', click, true);
            document.removeEventListener('visibilitychange', visibility);
            window.removeEventListener('pagehide', submit);
        };
    }
    function start() {
        if (!granted) return;
        var source = campaign();
        window['ga-disable-' + c.id] = false;
        if (!started) {
            window.dataLayer = window.dataLayer || [];
            window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
            window.gtag('consent', 'default', {analytics_storage:'denied', ad_storage:'denied', ad_user_data:'denied', ad_personalization:'denied'});
            window.gtag('consent', 'update', {analytics_storage:'granted'});
            window.gtag('js', new Date());
            window.gtag('config', c.id, {send_page_view:false, allow_google_signals:false, allow_ad_personalization_signals:false,
                cookie_expires:15552000, cookie_update:false,
                page_location:c.page, page_referrer:referrer(), page_title:'Storefront',
                campaign_source:source.source, campaign_medium:source.medium, campaign_name:source.campaign});
            var script = document.createElement('script'); script.async = true; script.referrerPolicy = 'no-referrer';
            script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(c.id);
            // Report the browser outcome only inside the existing, consented Woo form.
            // No retry, URL, exception details, additional request or checkout delay.
            script.addEventListener('error', function () {
                tagFailed = true;
                if (granted && permitted() && checkoutForm) campaign();
            });
            script.addEventListener('load', function () {
                tagReady = true;
                tagFailed = false;
                if (granted && permitted() && checkoutForm) campaign();
                if (granted && permitted()) emitted.forEach(function (key) {
                    if (/^(purchase|payment_confirmed):woo-[0-9]+$/.test(key)) storage.set('lca_seen_' + key, '1');
                });
            });
            document.head.appendChild(script);
            started = true;
        }
        window.gtag('consent', 'update', {analytics_storage:'granted'});
        if (!ux && !c.receipt && cookie() === 'granted_v2') ux = observeShop();
        if (!pageEventsSent) {
            pageEventsSent = true;
            send('page_view', {});
            c.events.forEach(deliver);
            lists();
        }
        if (!stopMakers && c.makerNonce && !c.receipt && cookie() === 'granted_v2') {
            stopMakers = observeMakers();
        }
        if (checkoutForm && cookie() === 'granted_v2' && !detailsReady) {
            detailsReady = true;
            restoreProblems();
            send('checkout_diag_v2', {});
        }
        if (checkoutForm && !diagnosticReady) {
            send('checkout_diag_ready', {});
            diagnosticReady = true;
        }
        flush();
    }
    // One signal per blocking episode, including the first affected SKU only.
    // Replacing Woo fragments must not fan out into one request for every row.
    var stockBlocked = false;
    function observeStock() {
        if (!warehouseAllowed()) { stockBlocked = false; return; }
        var summary = document.querySelector('.pc-cart-stock-summary');
        if (summary && !stockBlocked) {
            var key = (summary.dataset.pcBlocked || '').split(' ')[0];
            var note = document.getElementById('pc-stock-' + key);
            var row = note && note.closest('.cart_item');
            var input = row && row.querySelector('.pc-cart-qty[data-pc-unavailable]');
            if (!input) return;
            stockBlocked = true;
            localIssue('stock_blocked', {product:input.dataset.productId, requested:input.dataset.currentQty});
        } else if (!summary && stockBlocked) {
            stockBlocked = false;
            if (document.querySelector('.woocommerce-cart-form .cart_item') &&
                document.querySelector('.wc-proceed-to-checkout a.checkout-button')) localIssue('stock_cleared');
        }
    }
    function choose(state, support) {
        var previousChoice = cookie();
        granted = state === 'granted';
        var choice = granted ? 'granted_v2' : 'denied';
        try {
            document.cookie = 'lca_consent=' + choice + ';Path=/;Max-Age=15552000;SameSite=Lax' + (location.protocol === 'https:' ? ';Secure' : '');
        } catch (_) { /* Cookies may be blocked. Never start the tag on a failed grant. */ }
        var saved = cookie() === choice;
        granted = granted && saved;
        savedGrant = granted && previousChoice !== choice;
        if (!saved) {
            var box = document.querySelector('.lca-consent');
            if (box && !box.querySelector('[role="status"]')) {
                var note = document.createElement('p');
                note.setAttribute('role', 'status');
                note.textContent = c.labels.blocked;
                box.appendChild(note);
            }
        }
        supportChoice(granted && support === true);
        observeStock();
        if (saved) closeBanner();
        if (granted) start();
        else {
            clearTimeout(paymentTimer);
            flushPending = false;
            ++queueEpoch;
            lastReceipt = '';
            storage.remove('lca_received');
            // Clear a previously enabled session's queue on withdrawal only.
            if (started && saved) fetch(c.url, {method:'POST', credentials:'same-origin', referrerPolicy:'no-referrer', body:new URLSearchParams({action:'lca_events', nonce:c.nonce})}).catch(function () {});
            if (ux) { ux.stop(); ux = null; }
            if (stopMakers) { stopMakers(); stopMakers = null; }
            storage.remove('lca_ux_clock');
            resetProblems();
            diagnosticReady = detailsReady = false;
            storage.remove('lca_source');
            try { Object.keys(sessionStorage).forEach(function (key) { if (key.indexOf('lca_seen_') === 0) storage.remove(key); }); } catch (_) {}
            var input = document.querySelector('input[name="lca_attribution"]'); if (input) input.remove();
            window['ga-disable-' + c.id] = true;
            if (started) window.gtag('consent', 'update', {analytics_storage:'denied'});
            // Delete only this module's GA cookies; do not touch cart/login cookies.
            var cookies;
            try { cookies = document.cookie; } catch (_) { return; }
            cookies.split(';').forEach(function (row) {
                var name = row.trim().split('=')[0];
                if (name === '_ga' || name === '_ga_' + c.id.slice(2)) {
                    ['', location.hostname, '.' + location.hostname].forEach(function (domain) {
                        document.cookie = name + '=;Path=/;Max-Age=0' + (domain ? ';Domain=' + domain : '');
                    });
                }
            });
        }
    }
    function closeBanner() {
        var box = document.querySelector('.lca-consent');
        if (!box) return;
        var returnFocus = box.contains(document.activeElement);
        box.remove();
        preferences.hidden = false;
        if (returnFocus) preferences.focus({preventScroll:true});
    }
    function banner(expanded) {
        if (document.querySelector('.lca-consent')) return;
        var box = document.createElement('section');
        box.className = 'lca-consent lca-inline';
        box.setAttribute('aria-label', c.labels.settings);
        function button(parent, text, action) {
            var control = document.createElement('button');
            control.type = 'button';
            control.textContent = text;
            control.addEventListener('click', action);
            parent.appendChild(control);
            return control;
        }
        function paragraph(parent, text) {
            var p = document.createElement('p');
            p.textContent = text;
            parent.appendChild(p);
        }
        var close = button(box, '×', closeBanner);
        close.className = 'lca-close';
        close.setAttribute('aria-label', c.labels.close);
        box.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); closeBanner(); }
        });
        paragraph(box, c.labels.message);
        var links = document.createElement('div');
        links.className = 'lca-links';
        var details = document.createElement('div');
        details.id = 'lca-details';
        var toggle = button(links, c.labels.customize, function () { showDetails(details.hidden); });
        toggle.setAttribute('aria-controls', details.id);
        function showDetails(visible) {
            details.hidden = !visible;
            toggle.setAttribute('aria-expanded', String(visible));
        }
        if (c.privacy) {
            var link = document.createElement('a');
            link.href = c.privacy;
            link.textContent = c.labels.privacy;
            links.appendChild(link);
        }
        box.append(links, details);
        if (cookie() === 'granted') paragraph(details, c.labels.legacy);
        if (c.labels.details) paragraph(details, c.labels.details);
        var option;
        if (c.labels.support) {
            var label = document.createElement('label');
            label.className = 'lca-support';
            option = document.createElement('input');
            option.type = 'checkbox';
            // Keep earlier log consent valid for its original scope only.
            option.checked = supportAllowed() && /(?:^|;\s*)lca_support=allow2(?:;|$)/.test(document.cookie);
            if (supportAllowed() && !option.checked && c.labels.earlierSupport) {
                paragraph(details, c.labels.earlierSupport);
            }
            label.append(option, document.createTextNode(c.labels.support));
            details.appendChild(label);
        }
        if (c.help && c.labels.help) {
            var help = document.createElement('a');
            help.href = c.help;
            help.textContent = c.labels.help;
            var guide = document.createElement('p');
            guide.appendChild(help);
            details.appendChild(guide);
        }
        showDetails(!!expanded);
        var actions = document.createElement('div');
        actions.className = 'lca-actions';
        button(actions, c.labels.allow, function () { choose('granted', option && option.checked); });
        button(actions, c.labels.deny, function () { choose('denied'); });
        box.appendChild(actions);
        preferences.hidden = true;
        preferences.after(box);
        if (expanded) toggle.focus();
    }
    window.lavkaAnalyticsConsent = choose;
    var checkoutForm = document.querySelector('form.checkout');
    var makerPage = document.querySelector('.lavka-makers');
    var makerBanner = document.querySelector('a.psu-makers-banner');
    // Keep both ways to contact the shop together, above the consent panel.
    var makerAnchor = makerPage ? makerPage.querySelector('.lm-hero #pcoe-guest') ||
        makerPage.querySelector('.lm-hero .lm-actions, .lm-hero a.lm-button') || makerPage : makerBanner;
    if (c.journalNonce) {
        if (checkoutForm) supportFlow(false);
        if (c.surface === 'cart') {
            document.addEventListener('pc_cart_diagnostic', function (e) {
                var d = e.detail;
                if (!d || !Number.isSafeInteger(d.product) || d.product <= 0) return;
                if (d.code === 'stock_removed' && !warehouseAllowed()) return;
                localIssue(d.code, d);
            });
            if (c.segment === 'wholesale' && window.jQuery) {
                var jq = window.jQuery;
                jq(observeStock);
                // A stale edit may have replaced only totals. Let the cart guard mark
                // the row first, regardless of jQuery ready callback registration order.
                jq(document.body).on('updated_wc_div.lcaStock', function () {
                    Promise.resolve().then(observeStock);
                });
                jq(document).on('ajaxSuccess.lcaStock', function (_, xhr, settings, response) {
                    if (!/(?:^|&)action=pc_set_alloc_pref(?:&|$)/.test(String(settings.data || '')) ||
                        !warehouseAllowed() || !response || response.success !== true || !response.data) return;
                    // Allocation is saved before the subsequent cart refresh. Never send location IDs.
                    if (response.data.warehouse_changed === true) {
                        localIssue(stockBlocked ? 'stock_switch' : 'warehouse_change');
                    } else if (stockBlocked && response.data.mode_changed === true) {
                        localIssue('stock_mode');
                    }
                });
            }
        }
    }
    var preferences = document.createElement('button'); preferences.type = 'button'; preferences.className = 'lca-preferences lca-inline';
    preferences.textContent = c.labels.settings;
    preferences.addEventListener('click', function () { banner(true); });
    // Both states share one slot, outside forms and fragments replaced by Woo.
    // Leave the purchase controls, cooperation links and catalog pagination above it.
    var main = document.querySelector('main, #main, [role="main"]') || document.body;
    var productSummary = c.surface === 'item' && main.querySelector('.psu-product__purchase, div.product > .summary');
    var cartContent = (c.surface === 'cart' || document.body.classList.contains('woocommerce-cart')) &&
        main.querySelector('.woocommerce-cart-form, .cart-empty, .wc-block-cart');
    var cartWrapper = cartContent && cartContent.closest('.woocommerce');
    if (checkoutForm) checkoutForm.after(preferences);
    else if (makerAnchor) makerAnchor.after(preferences);
    else if (cartWrapper && main.contains(cartWrapper) && cartWrapper !== main) cartWrapper.after(preferences);
    else (productSummary || main).appendChild(preferences);
    if (permitted()) { granted = true; start(); } else if (!cookie()) { banner(); }
    document.addEventListener('click', function (e) {
        var link = e.target.closest('li.product a.woocommerce-LoopProduct-link,.pc-qo-title a');
        if (!link || !granted) return;
        var row = link.closest('.pc-qo-row');
        if (row) {
            var sku = row.querySelector('.pc-qo-sku');
            if (sku) send('select_item', {item_list_id:'quick_order', items:[{item_id:sku.textContent.trim() === '—' ? 'woo:' + row.dataset.id : sku.textContent.trim(),item_name:link.textContent.trim()}]});
            return;
        }
        var node = link.closest('li.product').querySelector('[data-lca-item]');
        if (node) { try { send('select_item', {item_list_id:'catalog', items:[JSON.parse(node.getAttribute('data-lca-item'))]}); } catch (_) {} }
    });
    if (window.jQuery) {
        window.jQuery(document.body).on('added_to_cart removed_from_cart updated_cart_totals wc_fragments_refreshed', cartChanged);
        window.jQuery(document).ajaxComplete(function (_, xhr, settings) {
            if (!granted || String(settings.data || '').includes('action=lca_events')) return;
            var relevant = /action=(?:pc_cart_adjust|pc_cart_update_item|pc_bulk_add_to_cart|pcoe_import_cart|pcoe_draft_to_cart|pc_folio_customer_document_repeat)(?:&|$)/.test(String(settings.data || ''))
                || /wc-ajax=(?:add_to_cart|remove_from_cart)/.test(settings.url || '');
            if (relevant && xhr.status >= 200 && xhr.status < 300) cartChanged();
        });
        window.jQuery(document.body).on('updated_checkout', function () { if (granted && permitted()) campaign(); });
        if (checkoutForm) {
            var $ = window.jQuery;
            var $form = $(checkoutForm);
            function collecting() { return granted && started && permitted(); }
            function problem(code) {
                if (!collecting() || !categories.includes(code)) return;
                expireProblems();
                var detailed = cookie() === 'granted_v2';
                if (!detailed) code = basicCode(code);
                // A cause observed before separate support opt-in is not a
                // journal entry. Only the next actual recurrence can create one.
                if (supportAllowed()) {
                    localIssue(/(?:^|;\s*)lca_support=allow1(?:;|$)/.test(document.cookie) ? basicCode(code) : code, null, true);
                }
                if (problems.has(code)) return;
                problems.add(code);
                if (detailed) {
                    if (!problemSince) {
                        problemSince = Date.now();
                        send('checkout_interrupted', {});
                    }
                    storage.set('lca_problems', JSON.stringify({at:problemSince, segment:c.segment, codes:Array.from(problems)}));
                }
                send('checkout_issue_' + code, {});
            }
            function attempt() {
                if (!collecting() || attemptInTurn) return;
                attemptInTurn = true;
                Promise.resolve().then(function () { attemptInTurn = false; });
                expireProblems();
                var flow = supportAllowed() ? supportFlow(false) : '';
                if (!flow) clearFlow();
                // A failed rate lookup can occur before the first submit.
                var retry = Array.from(problems).some(code => code !== 'review' && code !== 'directory');
                if (retry && cookie() === 'granted_v2') {
                    if (flow && /(?:^|;\s*)lca_support=allow2(?:;|$)/.test(document.cookie)) localIssue('retry');
                    send('checkout_retry', {});
                }
                send('checkout_submit', {});
                var payment = checkoutForm.querySelector('input[name="payment_method"]:checked');
                if (payment) send('add_payment_info', Object.assign({}, basket, {payment_type:/^[a-zA-Z0-9_-]{1,60}$/.test(payment.value) ? payment.value : 'other'}));
                send('add_shipping_info', Object.assign({}, basket, {shipping_tier:'checkout_selection'}));
            }
            // Woo handles native clicks and Enter. A second capture listener counts the
            // same click twice when the browser runs microtasks between listeners.
            // The terms guard can stop Woo's hook early, so keep its explicit signal.
            $form.on('checkout_place_order', attempt);
            $(document.body).on('psu_terms_blocked', function () { attempt(); problem('terms'); });
            $(document.body).on('pnpm_directory_failed', function () { problem('directory'); });
            // Woo fires checkout_error first. Defer the unknown classification until
            // jQuery has had a chance to identify the failing checkout request.
            function reviewProblem() {
                if (!collecting() || cookie() !== 'granted_v2') return;
                problem('review');
                reviewFailed = true;
            }
            $(document.body).on('updated_checkout', function (_, data) {
                if (!collecting() || !data || cookie() !== 'granted_v2') return;
                expireProblems();
                if (reviewRejected(data)) reviewProblem();
                else if (reviewFailed && data.result === 'success') {
                    reviewFailed = false;
                    send('checkout_review_fixed', {});
                }
            });
            $(document).ajaxError(function (_, xhr, settings, reason) {
                if (!collecting()) return;
                var match = /[?&]wc-ajax=(checkout|update_order_review)(?:&|$)/.exec(settings.url || '');
                if (!match) return;
                if (match[1] === 'checkout') clearTimeout(unknownTimer);
                if (ajaxCanceled(xhr, reason)) return;
                if (match[1] === 'update_order_review') { reviewProblem(); return; }
                var code = xhr.statusText === 'timeout' || reason === 'timeout' ? 'timeout' :
                    xhr.status >= 500 ? 'server' : xhr.status >= 400 ? 'rejected' :
                    xhr.status >= 200 && xhr.status < 300 ? 'bad_response' : 'connection';
                problem(code);
            });
            $(document.body).on('checkout_error', function () {
                if (!collecting()) return;
                var codes = new Set();
                checkoutForm.querySelectorAll('.woocommerce-NoticeGroup-checkout [data-lca-issue], .woocommerce-NoticeGroup-checkout [data-id]').forEach(function (item) {
                    var code = item.dataset.lcaIssue;
                    // Some notice templates retain Woo's field ID only. Map exact
                    // known IDs without reading the input or the notice itself.
                    if (!categories.includes(code) || code === 'other') {
                        var field = /^(?:billing|shipping)_(phone|email|first_name|last_name|postcode|city|address_[12]|country|state)$/.exec(item.dataset.id || '');
                        if (field) code = ['phone','email','first_name','last_name'].includes(field[1]) ? 'contact' : 'address';
                        if (item.dataset.id === 'terms') code = 'terms';
                    }
                    if (categories.includes(code)) codes.add(cookie() === 'granted_v2' ? code : basicCode(code));
                });
                codes.forEach(problem);
                clearTimeout(unknownTimer);
                if (!codes.size) unknownTimer = setTimeout(function () { problem('other'); }, 0);
                send('checkout_error', {error_type:codes.size === 1 ? Array.from(codes)[0] : codes.size ? 'multiple' : 'validation_or_processing'});
            });
            $form.on('change', '#terms', function () {
                expireProblems();
                if (this.checked && collecting() && problems.has('terms')) send('checkout_terms_checked', {});
            });
            $form.on('checkout_place_order_success', function (_, result) {
                if (!collecting() || !result || result.result !== 'success') return;
                // Woo redirects as soon as this synchronous hook returns. Never take over navigation.
                try {
                    clearTimeout(unknownTimer);
                    expireProblems();
                    var recovered = Array.from(problems);
                    resetProblems();
                    clearFlow();
                    purchase(result.lca_purchase, result.order_id);
                    if (recovered.length && cookie() === 'granted_v2') send('checkout_recovered', {});
                    recovered.forEach(function (code) { send('checkout_resumed_' + code, {}); });
                    send('checkout_accepted', {});
                    if (result.redirect && checkoutForm.querySelector('input[name="payment_method"]:checked')?.value === 'wayforpay')
                        send('checkout_card_continue', {});
                } catch (_) { /* A tag failure must not block Woo or the payment redirect. */ }
            });
        }
    }
    document.addEventListener('change', function (e) {
        if (!granted || !e.target.matches('input[name="payment_method"],select.shipping_method,input.shipping_method')) return;
        if (e.target.name === 'payment_method') {
            // Standard stage event, no card/address/phone fields.
            send('add_payment_info', Object.assign({}, basket, {payment_type:/^[a-zA-Z0-9_-]{1,60}$/.test(e.target.value) ? e.target.value : 'other'}));
        } else send('add_shipping_info', Object.assign({}, basket, {shipping_tier:'selected'}));
    });
})();
