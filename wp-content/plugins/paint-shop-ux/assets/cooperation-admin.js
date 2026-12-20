/* Search only on the WooCommerce settings page. The storefront needs no picker assets. */
(() => {
    'use strict';
    const cfg = window.psuCooperationAdmin;
    const root = document.getElementById('psu-cooperation');
    if (!cfg || !root) return;

    function updatePlacement() {
        const category = root.querySelector('[name="category"]');
        category.disabled = !!root.querySelector('[name="brands[]"]:checked');
        if (category.disabled) category.checked = false;
    }

    root.addEventListener('change', updatePlacement);
    updatePlacement();
    for (const picker of root.querySelectorAll('[data-psu-picker]')) {
        const field = picker.dataset.psuPicker;
        const input = picker.querySelector('input[type="search"]');
        const status = picker.querySelector('[aria-live]');
        const selected = picker.querySelector('[data-selected]');
        const results = picker.querySelector('[data-results]');
        let timer, request;

        function choose(item) {
            let box = [...selected.querySelectorAll('input')].find(el => el.value === String(item.id));
            if (!box) {
                box = document.createElement('input');
                box.type = 'checkbox';
                box.name = field + '[]';
                box.value = item.id;
                const label = document.createElement('label');
                label.append(box, ' ' + item.name);
                const row = document.createElement('li');
                row.append(label);
                selected.append(row);
            }
            box.checked = true;
            updatePlacement();
            input.value = '';
            input.dispatchEvent(new Event('input'));
            input.focus();
        }

        async function search(q) {
            request = new AbortController();
            const { signal } = request;
            status.textContent = cfg.searching;
            try {
                const url = new URL(window.ajaxurl, window.location.href);
                url.search = new URLSearchParams({action: 'psu_cooperation_terms', field, q, security: cfg.security});
                const response = await fetch(url, { signal });
                const json = await response.json();
                if (signal.aborted) return;
                if (!response.ok || !json.success || !Array.isArray(json.data)) throw Error();
                status.textContent = !json.data.length ? cfg.empty : json.data.length === 25 ? cfg.more : '';
                for (const item of json.data) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'button-link';
                    button.textContent = '+ ' + item.name;
                    button.addEventListener('click', () => choose(item));
                    const row = document.createElement('li');
                    row.append(button);
                    results.append(row);
                }
            } catch {
                if (!signal.aborted) status.textContent = cfg.error;
            }
        }

        input.addEventListener('keydown', event => {
            if (event.key === 'Enter') event.preventDefault();
        });
        input.addEventListener('input', () => {
            clearTimeout(timer);
            if (request) request.abort();
            results.replaceChildren();
            status.textContent = '';
            const q = input.value.trim();
            if (q.length >= 2 || /^[1-9]$/.test(q)) timer = setTimeout(() => search(q), 300);
        });
    }
})();
