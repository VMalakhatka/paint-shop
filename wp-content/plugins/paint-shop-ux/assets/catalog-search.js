/* Indexed suggestions enhance, but never replace, normal form submission. */
(() => {
    'use strict';
    const config = window.psuCatalogSearch;
    const input = document.getElementById('psu-catalog-search');
    if (!config || !input || !input.form) return;
    const form = input.form;
    const host = input.parentElement;
    host.classList.add('psu-search-host');
    const panel = document.createElement('div');
    panel.className = 'psu-search-suggestions';
    panel.hidden = true;
    const status = document.createElement('div');
    status.className = 'psu-search-status';
    status.setAttribute('role', 'status');
    const list = document.createElement('ul');
    list.id = 'psu-search-options';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', config.results);
    panel.append(status, list);
    host.append(panel);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', list.id);
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('autocomplete', 'off');
    const filters = new Set(['product_cat', 'brand', 'unit', 'location[]', 'in_stock', 'min_price', 'max_price']);
    let active = null, composing = false, selected = -1;
    // Keep only the current menu's query and scope. No shared or persistent price cache.
    function requestKey() {
        const text = input.value.trim();
        if (text.length < 2 || text.length > 100) return '';
        const params = new URLSearchParams({catalog_search: text});
        new FormData(form).forEach((value, key) => { if (filters.has(key)) params.append(key, value); });
        params.set('action', 'psu_catalog_suggest');
        return params.toString();
    }

    function layout() {
        if (panel.hidden) return;
        const bounds = host.getBoundingClientRect();
        const viewport = window.visualViewport;
        const top = viewport ? viewport.offsetTop : 0;
        const bottom = viewport ? top + viewport.height : window.innerHeight;
        const below = bottom - bounds.bottom - 12;
        const above = bounds.top - top - 12;
        const upward = below < 200 && above > below;
        panel.classList.toggle('psu-search-suggestions--above', upward);
        panel.style.maxHeight = Math.max(64, Math.min(420, upward ? above : below)) + 'px';
    }

    function cancel() {
        if (!active) return;
        clearTimeout(active.timer);
        clearTimeout(active.loading);
        if (active.controller) active.controller.abort();
        active = null;
    }
    function close() {
        cancel();
        panel.hidden = true;
        list.replaceChildren();
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        selected = -1;
    }
    function current(job) {
        if (!job || job !== active) return false;
        // A restored or programmatically changed filter may not emit a change event.
        if (job.key === requestKey()) return true;
        close();
        return false;
    }
    function message(text, rows) {
        list.replaceChildren(...(rows || []));
        selected = -1;
        input.removeAttribute('aria-activedescendant');
        status.textContent = text;
        status.hidden = !text;
        panel.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        layout();
    }
    function select(index) {
        selected = index;
        Array.from(list.children).forEach((row, i) => row.setAttribute('aria-selected', String(i === index)));
        if (index >= 0) {
            input.setAttribute('aria-activedescendant', list.children[index].id);
            list.children[index].scrollIntoView({block: 'nearest'});
        } else input.removeAttribute('aria-activedescendant');
    }
    async function search(job) {
        if (!current(job)) return;
        job.controller = new AbortController();
        // Fast responses can render directly, without flashing an empty loading panel.
        if (panel.hidden) job.loading = setTimeout(() => {
            if (current(job)) message(config.loading);
        }, 100);
        try {
            const response = await fetch(config.url + '?' + job.key, {signal: job.controller.signal, credentials: 'same-origin', cache: 'no-store'});
            if (!response.ok) throw new Error('HTTP');
            const data = await response.json();
            if (!current(job)) return;
            if (!Array.isArray(data.items)) throw new Error('Payload');
            const related = !data.items.length && Array.isArray(data.related) && data.related.length > 0;
            const rows = (related ? data.related : data.items).map((product, i) => {
                const row = document.createElement('li');
                row.id = 'psu-search-option-' + i;
                row.setAttribute('role', 'option');
                row.setAttribute('aria-selected', 'false');
                const link = document.createElement('a');
                link.href = product.url;
                link.tabIndex = -1;
                const img = document.createElement('img');
                img.src = product.image;
                img.alt = '';
                img.width = img.height = 56;
                const info = document.createElement('span');
                info.className = 'psu-search-info';
                for (const [key, value] of Object.entries({name: product.name, sku: product.sku, stock: product.stock})) {
                    const line = document.createElement('span');
                    line.className = 'psu-search-' + key;
                    line.textContent = value;
                    info.append(line);
                }
                const price = document.createElement('span');
                price.className = 'psu-search-price';
                // Price HTML is generated by WooCommerce and sanitized by the endpoint.
                price.innerHTML = product.price;
                link.append(img, info, price);
                row.append(link);
                return row;
            });
            message(related ? config.related : (rows.length ? '' : config.empty), rows);
        } catch (error) {
            if (current(job) && error.name !== 'AbortError') {
                active = null; // The same query may be retried after a network error.
                message(config.error);
            }
        } finally {
            clearTimeout(job.loading);
            job.controller = null;
        }
    }
    function schedule(event) {
        if (composing || event.isComposing || document.activeElement !== input) return close();
        const key = requestKey();
        if (!key) return close();
        const paste = event.inputType === 'insertFromPaste' || event.inputType === 'insertFromDrop';
        if (active && active.key === key && !(paste && active.timer)) return;
        cancel();
        // Replace stale rows at once but keep an existing loading panel steady.
        if (!panel.hidden && (list.childElementCount || status.textContent !== config.loading)) message(config.loading);
        const job = {key};
        active = job;
        const delay = paste ? 40 : input.value.trim().length === 2 ? 300 : 250;
        job.timer = setTimeout(() => { job.timer = null; search(job); }, delay);
    }
    input.addEventListener('compositionstart', () => { composing = true; close(); });
    input.addEventListener('compositionend', event => { composing = false; schedule(event); });
    input.addEventListener('input', schedule);
    input.addEventListener('focus', event => { if (!pending) schedule(event); });
    input.addEventListener('keydown', event => {
        if (composing || event.isComposing || event.keyCode === 229) return;
        if (event.key === 'Escape') { event.preventDefault(); close(); return; }
        if (!['ArrowDown', 'ArrowUp', 'Enter'].includes(event.key)) return;
        if (panel.hidden || !list.children.length || !current(active)) return;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const count = list.children.length;
            select(selected < 0 ? (event.key === 'ArrowDown' ? 0 : count - 1)
                : (selected + (event.key === 'ArrowDown' ? 1 : count - 1)) % count);
        } else if (event.key === 'Enter' && selected >= 0) {
            event.preventDefault();
            window.location.assign(list.children[selected].querySelector('a').href);
        }
    });
    document.addEventListener('pointerdown', event => { if (!host.contains(event.target)) close(); });
    host.addEventListener('focusout', event => { if (!host.contains(event.relatedTarget)) close(); });
    // Keep focus on the combobox until the link's click has been dispatched.
    list.addEventListener('mousedown', event => event.preventDefault());
    list.addEventListener('click', event => { if (!current(active)) event.preventDefault(); });
    // Keep the native GET with its selected filters and keyboard behaviour.
    // Avoid disabled controls: the browser still has to serialize the form.
    const submit = form.querySelector('button[type="submit"]');
    const label = submit && submit.textContent;
    let pending = false, releaseTimer;
    function release() {
        if (!pending) return;
        pending = false;
        clearTimeout(releaseTimer);
        form.removeAttribute('aria-busy');
        submit.removeAttribute('aria-disabled');
        submit.textContent = label;
        progress.textContent = '';
    }
    // A live region inside an aria-busy form may be deferred until navigation.
    const progress = document.createElement('span');
    progress.className = 'psu-search-progress';
    progress.setAttribute('role', 'status');
    form.after(progress);
    form.addEventListener('submit', event => {
        close();
        if (!submit || event.defaultPrevented || !config.submitting) return;
        if (pending) { event.preventDefault(); return; }
        pending = true;
        submit.setAttribute('aria-disabled', 'true');
        submit.textContent = config.submitting;
        progress.textContent = config.submitting;
        form.setAttribute('aria-busy', 'true');
        // Canceled navigation and Back must never leave the form locked.
        releaseTimer = setTimeout(release, 12000);
        setTimeout(() => { if (event.defaultPrevented) release(); }, 0);
    });
    function reset() { close(); release(); }
    form.addEventListener('input', event => { if (event.target === input) release(); else reset(); });
    form.addEventListener('change', event => { if (event.target !== input) reset(); });
    form.addEventListener('reset', reset);
    window.addEventListener('pageshow', release);
    window.addEventListener('pagehide', reset);
    window.addEventListener('resize', layout);
    window.addEventListener('scroll', layout, {capture:true, passive:true});
    if (window.visualViewport) window.visualViewport.addEventListener('resize', layout);
})();
