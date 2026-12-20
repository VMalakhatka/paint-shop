/* Only enqueued on an authenticated, uncached Shopping by device report. */
(function () {
    'use strict';
    const form = document.getElementById('lca-ga-loader');
    const tables = document.getElementById('lca-ga-tables');
    if (!form || !tables || !window.fetch || !window.AbortController) return;
    const button = form.querySelector('button');
    const status = form.querySelector('[role="status"]');
    const week = form.elements.week;
    async function load() {
        if (button.disabled || form.hidden) return;
        button.disabled = true;
        status.textContent = form.dataset.loading;
        try {
            // One week at a time. Never spin on an evicted or unwritable cache.
            const attempted = new Set();
            while (!attempted.has(week.value) && attempted.size < 2) {
                attempted.add(week.value);
                const body = new FormData(form);
                body.append('action', 'lca_checkout_ga');
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 22000);
                let result;
                try {
                    const response = await fetch(form.dataset.url, {
                        method: 'POST', credentials: 'same-origin', body, signal: controller.signal
                    });
                    if (!response.ok) throw new Error();
                    result = await response.json();
                } finally {
                    clearTimeout(timeout);
                }
                if (!result.success || !result.data || typeof result.data.html !== 'string'
                    || ![0, 1, null].includes(result.data.next)) throw new Error();
                // Only the capability-checked server template renders these tables.
                tables.innerHTML = result.data.html;
                if (result.data.next === null) {
                    form.hidden = true;
                    return;
                }
                week.value = String(result.data.next);
            }
            throw new Error();
        } catch (e) {
            status.textContent = form.dataset.error;
        } finally {
            button.disabled = false;
        }
    }
    form.addEventListener('submit', event => { event.preventDefault(); load(); });
    load();
})();
