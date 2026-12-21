/* Group the original Woo rows, including their input and attached listeners. Never clone a line. */
(function ($) {
    'use strict';
    let previousForm, previousSummary;
    const original = new WeakMap();

    function move(rows, order) {
        if (order.every((row, i) => row === rows[i])) return;
        const body = rows[0].parentNode;
        const tail = rows[rows.length - 1].nextSibling;
        // Never detach an input being edited: its blur listener can queue another cart update.
        const active = document.activeElement?.closest('tr.cart_item');
        const fixed = order.indexOf(active);
        order.forEach((row, i) => {
            if (i !== fixed) body.insertBefore(row, i < fixed ? active : tail);
        });
    }

    function refresh() {
        const form = document.querySelector('form.woocommerce-cart-form');
        const summary = document.querySelector('.cart_totals .psu-cart-stores');
        if (!form || (previousForm === form && previousSummary === summary)) return;
        previousForm = form;
        previousSummary = summary;
        if (summary) summary.hidden = false;
        form.querySelectorAll('.psu-cart-store-heading,.psu-cart-stores__intro').forEach(el => el.remove());

        const table = form.querySelector('table.cart');
        const rows = Array.from(table?.tBodies[0]?.rows || []).filter(row => row.matches('.cart_item'));
        if (!rows.length || rows.some((row, i) => i && rows[i - 1].nextElementSibling !== row)) return;
        if (!original.has(form)) original.set(form, new Map(rows.map((row, i) => [row, i])));
        const rank = original.get(form);
        const restore = () => move(rows, [...rows].sort((a, b) => rank.get(a) - rank.get(b)));
        if (!summary) return restore();

        const byKey = new Map(rows.map(row => [row.querySelector('[data-psu-cart-line]')?.dataset.psuCartLine, row]));
        const groups = [];
        const order = [];
        try {
            for (const section of summary.querySelectorAll('[data-psu-store-lines]')) {
                const keys = JSON.parse(section.dataset.psuStoreLines);
                const first = byKey.get(keys[0]);
                const label = section.querySelector('.psu-cart-store');
                if (!first || !label) return restore();
                groups.push({first, label});
                keys.forEach(key => order.push(byKey.get(key)));
            }
        } catch (_) { return restore(); }
        // If a plugin hid/added rows, leave the original table and readable server summary alone.
        if (order.includes(undefined) || order.length !== rows.length || new Set(order).size !== rows.length) return restore();

        move(rows, order);
        for (const {first, label} of groups) {
            const heading = document.createElement('tr');
            heading.className = 'psu-cart-store-heading';
            const cell = heading.insertCell();
            cell.colSpan = first.cells.length;
            cell.append(label.cloneNode(true));
            first.before(heading);
        }
        table.before(summary.querySelector('.psu-cart-stores__intro').cloneNode(true));
        summary.hidden = true;
    }

    $(refresh);
    $(document.body).on('updated_cart_totals.psuStores updated_wc_div.psuStores', refresh);
})(jQuery);
