(function () {
    'use strict';
    const root = document.getElementById('lps-purchase');
    if (!root) return;
    const config = window.LPS_PURCHASE || {};
    const t = config.i18n || {};
    const el = (name) => document.getElementById('lps-purchase-' + name);
    const number = new Intl.NumberFormat(config.locale || 'uk', { maximumFractionDigits: 3 });
    const state = { revision: 0, token: '', rows: [], page: 0, busy: false, complete: false, controller: null, requestId: 0,
        filters: { hideMinimumZero: false, hideNoSales: false, productGroup: '', productSubgroup: '', order: 'all' } };
    const escape = (value) => String(value == null ? '' : value).replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character]);
    const componentNumber = new Intl.NumberFormat(config.locale || 'uk', { maximumFractionDigits: 12 });
    const display = (value) => value == null ? '—' : number.format(value);
    function oneOffSummary(query) {
        return ' · ' + t.oneOffModes[query?.calculation?.oneOffSales || 'EXCLUDE'];
    }
    function receiptSummary(answers) {
        if (!answers) return '';
        const transit = el('transit').querySelector('option[value="' + answers.transit + '"]').textContent;
        const other = answers.other === 'LIST' ? t.listedReceipts + ' ' + Object.keys(answers.quantities).length
            : el('other').querySelector('option[value="NONE"]').textContent;
        return ' · ' + t.transitPool + ' — ' + transit + ' · ' + other;
    }
    function message(text, error) {
        el('message').textContent = text;
        el('message').className = 'notice inline ' + (error ? 'notice-error' : 'notice-info');
    }
    function busy(value) {
        state.busy = value;
        root.setAttribute('aria-busy', String(value));
        el('spinner').classList.toggle('is-active', value);
        el('start').disabled = value;
        if (el('open')) el('open').disabled = value;
        if (el('drafts')) el('drafts').disabled = value;
        el('scenario').disabled = value;
        el('deliveries').disabled = value;
        el('cancel').disabled = !value;
        root.querySelectorAll('[data-export]').forEach((button) => { button.disabled = value || !state.complete; });
        root.querySelectorAll('[data-edit-form] button').forEach((button) => { button.disabled = value || !state.complete; });
    }
    async function api(operation, payload) {
        const body = new URLSearchParams({ action: 'lps_purchase_planning', _ajax_nonce: config.nonce, operation: operation, payload: JSON.stringify(payload) });
        const response = await fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body, signal: state.controller.signal });
        let json;
        try { json = await response.json(); } catch (error) { throw new Error(t.error); }
        if (!response.ok || !json.success) throw new Error(json.data && json.data.message || t.error);
        return json.data;
    }
    function input(field, value, label, type) {
        return '<label><span>' + escape(label) + '</span><input data-field="' + field + '" type="' + (type || 'number') + '"' + (type === 'text' ? ' maxlength="500"' : ' min="' + (field === 'pack' ? '0.000001' : '0') + '" step="any"') + ' value="' + escape(value) + '"></label>';
    }
    function options(select, items, value) {
        select.innerHTML = '<option value="">' + escape(t.allProducts) + '</option>' + items.map((item) => '<option value="' + escape(item.value) + '">' + escape(item.label) + '</option>').join('');
        select.value = items.some((item) => item.value === value) ? value : '';
        return select.value;
    }
    function updateFilterOptions() {
        const groups = new Map();
        state.rows.forEach((row) => {
            const group = (row.filterData || {}).group || {};
            if (group.value) groups.set(String(group.value), String(group.label || group.value));
        });
        const groupItems = Array.from(groups, ([value, label]) => ({ value, label })).sort((a, b) => a.label.localeCompare(b.label, config.locale || 'uk'));
        state.filters.productGroup = options(el('product-group'), groupItems, state.filters.productGroup);
        const subgroups = new Map();
        state.rows.forEach((row) => {
            const data = row.filterData || {};
            if (state.filters.productGroup && String((data.group || {}).value || '') !== state.filters.productGroup) return;
            (data.subgroups || []).forEach((item) => { if (item.value) subgroups.set(String(item.value), String(item.label || item.value)); });
        });
        const subgroupItems = Array.from(subgroups, ([value, label]) => ({ value, label })).sort((a, b) => a.label.localeCompare(b.label, config.locale || 'uk'));
        state.filters.productSubgroup = options(el('product-subgroup'), subgroupItems, state.filters.productSubgroup);
    }
    function hasSales(row) {
        if (row.groups.some((group) => Number(group.componentDemand) > 0 || (group.childContributions || []).length > 0)) return true;
        const values = row.groups.map((group) => group.regularSales);
        if (values.some((value) => value != null && Number(value) > 0)) return true;
        return values.some((value) => value == null);
    }
    function visibleRows() {
        return state.rows.filter((row) => {
            const data = row.filterData || {};
            if (state.filters.hideMinimumZero && data.minimumStock != null && Number(data.minimumStock) === 0) return false;
            if (state.filters.hideNoSales && !hasSales(row)) return false;
            if (state.filters.productGroup && String((data.group || {}).value || '') !== state.filters.productGroup) return false;
            if (state.filters.productSubgroup && !(data.subgroups || []).some((item) => String(item.value) === state.filters.productSubgroup)) return false;
            if (state.filters.order === 'need' && !row.groups.some((group) => group.needBeforeReceipts != null && Number(group.needBeforeReceipts) > 0)) return false;
            if (state.filters.order === 'ready' && !row.groups.some((group) => group.recommendedQuantity != null && Number(group.recommendedQuantity) > 0)) return false;
            return true;
        });
    }
    function resetFilters() {
        state.filters = { hideMinimumZero: false, hideNoSales: false, productGroup: '', productSubgroup: '', order: 'all' };
        el('hide-minimum-zero').checked = false;
        el('hide-no-sales').checked = false;
        el('order-filter').value = 'all';
    }
    function render() {
        updateFilterOptions();
        const rows = visibleRows();
        const pages = Math.max(1, Math.ceil(rows.length / 25));
        state.page = Math.min(state.page, pages - 1);
        el('page').textContent = (state.page + 1) + ' / ' + pages;
        el('prev').disabled = rows.length === 0 || state.page === 0;
        el('next').disabled = rows.length === 0 || state.page >= pages - 1;
        el('filters').disabled = state.rows.length === 0;
        el('filter-count').textContent = String(t.filterCount || '%1$s / %2$s').replace('%1$s', number.format(rows.length)).replace('%2$s', number.format(state.rows.length));
        const headings = ['group', 'purchase', 'final', 'physical', 'available', 'internalReserved', 'planningAvailable', 'sales', 'availableDays', 'stockoutDays', 'estimatedLostSales', 'appliedLostSales', 'adjustedSales', 'minimumWarehouse', 'minimumReserve', 'returns', 'coverage', 'ownTarget', 'customerPreorders', 'preorderAdditionalDemand', 'expectedFreeAfterPreorders', 'preorderUncoveredAfterReceipts', 'componentDemand', 'manufacturingNeed', 'target', 'need', 'plannedTransferIn', 'plannedTransferOut', 'transfer'];
        el('results').innerHTML = rows.length ? rows.slice(state.page * 25, state.page * 25 + 25).map((row) => {
            const index = state.rows.indexOf(row);
            const filterData = row.filterData || {};
            const group = filterData.group || {};
            const subgroup = (filterData.subgroups || []).length ? filterData.subgroups[filterData.subgroups.length - 1].label : '—';
            return '<section class="lps-purchase-sku"><h2>' + escape(row.sku) + ' · ' + escape(row.productName) + '</h2>' +
                (row.coldCoverage && row.coldCoverage.enabled ? '<p>' + escape((t.coldStatuses || {})[row.coldCoverage.status] || row.coldCoverage.status) + ' · ' + escape(t.targetDays) + ': ' + display(row.coldCoverage.targetDays) + '</p>' : '') +
                (row.stockReport ? '<div class="lps-purchase-scroll"><table class="widefat striped lps-purchase-stock"><thead><tr>' + ['group','periodExpense','physical','componentDemand','forecastBalance','excessStock','stockMonths'].map((key) => '<th>' + escape(t[key]) + '</th>').join('') + '</tr></thead><tbody>' +
                    [{name:t.allWarehouses, ...row.stockReport.total}, ...row.groups.map((g) => ({name:g.groupName, ...row.stockReport.groups[g.groupCode]}))].map((r) => '<tr><th>' + escape(r.name) + '</th>' + ['periodExpense','physical','componentDemand','forecastBalance','excessStock','stockMonths'].map((key) => '<td data-stock-field="' + key + '">' + (key === 'stockMonths' && r[key] === 9999 ? '9999' : display(r[key])) + '</td>').join('') + '</tr>').join('') + '</tbody></table></div>' : '') +
                row.groups.map((g) => (g.notes || []).map((note) => '<p class="notice notice-warning inline">' + escape(g.groupName) + ': ' + escape((t.notes || {})[note] || note) + '</p>').join('')).join('') +
                '<p><strong>' + escape(row.assembly ? (row.assembly.manufactured ? t.assemblyOnly : (row.assembly.purchasable ? t.supplierOrder : t.review)) : t.assemblyPending) + '</strong></p>' +
                (row.assembly && (row.assembly.children || []).length ? '<p data-child-products><strong>' + escape(t.children) + ':</strong> ' + [...new Set(row.assembly.children.map((edge) => edge.child))].map((sku) => '<button type="button" class="button-link" data-child-sku="' + escape(sku) + '">' + escape(sku) + '</button>').join(', ') + '</p>' : '') +
                row.groups.filter((g) => g.childCoverageShortfall > 0).map((g) => '<p class="notice notice-warning inline" data-child-coverage-warning><strong>' + escape(g.groupName) + ': ' + escape(t.childCoverageShortfall) + ' — ' + escape(componentNumber.format(g.childCoverageShortfall)) + '</strong><br>' + escape(t.childCoverageWarning) + '</p>').join('') +
                (row.assembly && row.assembly.components.length ? '<details><summary>' + escape(t.components) + '</summary>' + row.assembly.components.map((c) => '<p>' + escape(c.parent) + ': ' + display(c.factor) + '</p>').join('') + '</details>' : '') +
                (row.groups.some((g) => (g.childContributions || []).length) ? '<details><summary>' + escape(t.childContributions) + '</summary>' + row.groups.map((g) => (g.childContributions || []).map((c) => '<p><strong>' + escape(g.groupName) + ' · <button type="button" class="button-link" data-child-sku="' + escape(c.sku) + '">' + escape(c.sku) + '</button></strong>: ' + escape(t.manufacturingNeed) + ' ' + display(c.manufacturingNeed) + ' × ' + escape(t.factor) + ' ' + display(c.factor) + ' = ' + display(c.consumption) + '</p>').join('')).join('') + '</details>' : '') +
                '<p class="lps-purchase-filter-meta">' + escape(t.productGroup) + ': ' + escape(group.label || '—') + ' · ' + escape(t.productSubgroup) + ': ' + escape(subgroup) + ' · ' + escape(t.minimumStock) + ': ' + display(filterData.minimumStock) + '</p>' +
                '<p>' + escape(row.supplier.join(', ')) + ' · ' + escape(t.transitPool) + ': ' + display(row.transitPool) + '</p>' +
                (row.supplierPrices || []).map((price) => '<details><summary>' + escape(t.supplierPrices) + ' · ' + escape(price.supplier) + ' #' + price.versionId + ' · ' + escape((t.supplierPriceLabels || {})[price.status] || price.status) + '</summary>' +
                    price.offers.map((offer) => '<p>' + escape(offer.article) + ' · GTIN ' + escape(offer.originalGtin) + ' · VE ' + escape(offer.pack) + ' · ' + escape(offer.price == null ? '—' : offer.price) + ' ' + escape(offer.currency) + ' · ' + escape((t.supplierPriceLabels || {})[offer.priceBasis] || offer.priceBasis) + '</p>' + ['supplierStatus','invoiceQuantity','invoiceUnit','minimumOrder','boxQuantity','packGtin'].filter((key) => offer[key]).map((key) => '<p>' + escape((t.supplierPriceLabels || {})[key] || key) + ': ' + escape(offer[key]) + '</p>').join('') + '<p>' + escape(offer.issues.map((key) => (t.supplierPriceLabels || {})[key] || key).join('; ')) + '</p>').join('') + '</details>').join('') +
                '<p>' + escape(t.transitWarehouses) + ': ' + escape((row.transitWarehouseIds || []).join(', ') || '—') + ' · ' + escape(t.transitStatus) + ': ' + escape((t.transitLabels || {})[row.transitStatus] || row.transitStatus) + '</p>' +
                '<details><summary>' + escape(t.transitWarehouses) + '</summary>' +
                (row.transitConsistency ? '<p><strong>' + escape(t.networkConsistency) + ':</strong> ' + escape((t.transitLabels || {})[row.transitConsistency.status] || row.transitConsistency.status || '—') + '</p><p><strong>' + escape(t.networkRecommendation) + ':</strong> ' + escape(row.transitConsistency.recommendation || '—') + '</p>' : '') +
                '<p>' + escape(t.supplierTransit) + ': ' + display(row.supplierTransitQuantity) + '</p>' +
                (row.transitSources || []).map((source) => '<p><strong>' + escape(source.warehouseId) + ' · ' + escape(source.warehouseName || '') + '</strong>: ' + display(source.availableForNetworkPlanningQuantity) + ' · ' + escape((t.transitLabels || {})[source.status] || source.status) + ' · ' + escape(source.completedAt || source.asOf || '') + '</p><p>' + escape(t.supplierTransit) + ': ' + display(source.supplierInTransitAvailableQuantity) + '</p><pre>' + escape(JSON.stringify(source, null, 2)) + '</pre>').join('') +
                '<ul>' + (row.transitWarnings || []).map((warning) => '<li>' + escape(typeof warning === 'string' ? warning : (warning.message || warning.code || '')) + '</li>').join('') + '</ul></details>' +
                '<details><summary>' + escape(t.internalTransferAccounts) + '</summary><p>' + escape(t.internalTransferHelp) + '</p>' + (row.internalTransferAccounts || []).map((account) => '<p>#' + escape(account.documentNumber || account.documentId) + ' · ' + escape(account.sourceInfo || '—') + ' · ' + escape(account.sourceWarehouseId) + ': ' + display(account.quantity) + '</p>').join('') + '</details>' +
                '<p>' + escape(t.availabilityHelp) + '</p><div class="lps-purchase-scroll"><table class="widefat striped lps-purchase-calculation"><thead><tr>' + headings.map((key) => '<th>' + escape(t[key]) + '</th>').join('') + '</tr></thead><tbody>' +
                row.groups.map((group) => '<tr><th>' + escape(group.groupName) + '<small>' + escape(t.receivingWarehouse) + ': ' + group.receivingWarehouseId + '</small></th>' +
                    '<td>' + display(row.assembly && row.assembly.manufactured ? 0 : group.recommendedQuantity) + '</td><td>' + (row.assembly && row.assembly.manufactured ? display(0) : (group.finalQuantity == null ? '<span class="lps-purchase-review">' + escape(t.review) + '</span>' : display(group.finalQuantity))) + '</td>' +
                    ['physical', 'available', 'internalReserved', 'planningAvailable', 'regularSales'].map((key) => '<td>' + display(group[key]) + '</td>').join('') +
                    ['availableDays', 'stockoutDays'].map((key) => '<td>' + display((group.availability || {})[key]) + '</td>').join('') +
                    '<td>' + display(group.demand.estimatedLostSales) + '</td>' +
                    '<td>' + display(group.demand.appliedLostSales) + '</td><td>' + display(group.demand.adjustedSales) + '</td>' +
                    '<td>' + escape(group.minimumWarehouseName || group.minimumWarehouseId || '—') + '</td><td>' + display(group.minimumReserve) + '</td>' +
                    ['returns', 'coverageDays', 'ownTarget', 'customerPreorders', 'preorderAdditionalDemand', 'expectedFreeAfterPreorders', 'preorderUncoveredAfterReceipts', 'componentDemand', 'manufacturingNeed', 'target', 'needBeforeReceipts'].map((key) => '<td>' + display(group[key]) + '</td>').join('') +
                    '<td>' + display(group.plannedTransferIn) + '</td><td>' + display(group.plannedTransferOut) + '</td>' +
                    '<td>' + group.transfers.map((transfer) => escape(transfer.fromName) + ': ' + display(transfer.quantity)).join('<br>') + (group.transferOut > 0 ? '<br>−' + display(group.transferOut) : '') + '</td></tr>').join('') +
                '</tbody></table></div><details><summary>' + escape(t.details) + '</summary><form data-edit-form="' + index + '">' + row.groups.map((group) =>
                    '<fieldset data-group="' + escape(group.groupCode) + '"><legend>' + escape(group.groupName) + '</legend><p>' + escape(t.supplyFromGroupCode) + ': ' + escape(group.supplyFromGroupCode ? (row.groups.find((item) => item.groupCode === group.supplyFromGroupCode) || {}).groupName || group.supplyFromGroupCode : t.directSupplier) + '</p><div class="lps-purchase-inputs">' +
                    (row.assembly && row.assembly.manufactured ? ['inTransit', 'openOrders'] : ['inTransit', 'openOrders', 'pack', 'moq']).filter(key => key !== 'inTransit' || !row.transitExcluded).map((key) => input(key, group.inputs[key], t[key])).join('') +
                    (row.assembly && row.assembly.manufactured ? '' : '<label><span>' + escape(t.packRounding) + '</span><select data-field="packRounding">' + Object.entries(t.packModes).map(([key, label]) => '<option value="' + key + '"' + (group.packRounding === key ? ' selected' : '') + '>' + escape(label) + '</option>').join('') + '</select></label>') +
                    (group.supplyFromGroupCode ? input('requiredTransfer', group.requiredTransferOverride, t.requiredTransfer) : ((row.assembly && row.assembly.manufactured) || (row.coldCoverage && row.coldCoverage.quantityLocked) ? '' : input('quantity', group.managerQuantity, t.quantity))) + input('reason', group.managerReason, t.reason, 'text') + '</div><p>' + escape(t.demandStatus) + ': ' + escape(t.demandStatuses[group.demand.status]) + ' · ' + escape(t.estimatedLostSales) + ': ' + display(group.demand.estimatedLostSales) + ' · ' + escape(t.maxDemandMultiplier) + ': ' + display(group.demand.maxDemandMultiplier) + '</p><p>' + escape(row.assembly && row.assembly.manufactured ? t.assemblyOnly : t.packHelp) + '</p><label><input type="checkbox" data-field="receiptsReviewed"' + (group.receiptsReviewed ? ' checked' : '') + '> ' + escape(t.receiptsReviewed) + '</label><ul class="lps-purchase-review">' +
                    group.issues.map((issue) => '<li>' + escape(t.issues[issue] || issue) + '</li>').join('') + '</ul></fieldset>').join('') +
                '<button class="button" type="submit"' + (!state.complete || state.busy ? ' disabled' : '') + '>' + escape(t.apply) + '</button></form></details></section>';
        }).join('') : (state.rows.length ? '<p class="notice notice-info inline">' + escape(t.noFilterResults) + '</p>' : '');
        root.querySelectorAll('[data-edit-form]').forEach((form) => form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (state.busy || !state.complete) return;
            const row = state.rows[Number(form.dataset.editForm)];
            const groups = {};
            form.querySelectorAll('[data-group]').forEach((fieldset) => {
                const values = {};
                fieldset.querySelectorAll('[data-field]').forEach((field) => { values[field.dataset.field] = field.type === 'checkbox' ? field.checked : ((field.type === 'text' || field.tagName === 'SELECT') ? field.value : (field.value === '' ? null : Number(field.value))); });
                groups[fieldset.dataset.group] = values;
            });
            busy(true);
            state.controller = new AbortController();
            try {
                const data = await api('adjust', { token: state.token, sku: row.sku, groups: groups, revision: state.revision });
                state.rows = data.items; state.revision = data.draftRevision || 0;
                render();
                message(state.revision ? t.draftSaved : t.complete);
            } catch (error) {
                state.complete = false;
                message((error.name === 'AbortError' ? '' : (error.message || t.error) + ' ') + t.incomplete, true);
            }
            finally { busy(false); }
        }));
    }
    el('form').addEventListener('submit', async (event) => {
        event.preventDefault();
        if (state.busy) return;
        const option = el('scenario').selectedOptions[0];
        if (!option || !option.value) return;
        const requestId = ++state.requestId;
        state.revision = 0;
        state.rows = []; state.page = 0; state.complete = false; state.token = '';
        resetFilters();
        state.controller = new AbortController();
        el('warnings').hidden = true;
        el('context').textContent = '';
        busy(true); render(); message(t.loading);
        try {
            const lines = {};
            if (el('other').value === 'LIST') {
                el('lines').querySelectorAll('textarea').forEach(field => {
                    if (field.value.trim()) lines[field.dataset.group] = field.value;
                });
            }
            const receiptAnswers = {oneOffSales: el('one-off').value, transit: el('transit').value, other: el('other').value, lines};
            const started = await api('start', { scenarioId: Number(option.value), version: Number(option.dataset.version), receiptAnswers });
            if (requestId !== state.requestId) return;
            state.token = started.token;
            const parameters = { receiptAnswers: started.receiptAnswers, scenario: started.scenario, groups: started.groups, warehouseGroupsRevision: started.groupsRevision, transitWarehouseIds: started.transitWarehouseIds, query: started.query };
            el('parameters').textContent = JSON.stringify(parameters, null, 2);
            el('context').textContent = started.scenario.name + ' · v' + started.scenario.version + ' · ' + started.query.period.from + ' — ' + started.query.period.to + ' · ' + started.groups.map((group) => group.name + ' [' + group.warehouseIds.join(', ') + ']').join('; ') + oneOffSummary(started.query) + receiptSummary(started.receiptAnswers);
            let page = 0;
            do {
                const data = await api('page', { token: state.token, page: page });
                if (requestId !== state.requestId) return;
                if (data.replaceItems) state.rows = data.items;
                else state.rows.push(...data.items);
                state.complete = data.complete; page = data.page; state.revision = data.draftRevision || 0;
                parameters.snapshotContext = data.context;
                parameters.currentStockCapture = data.currentStockCapture;
                if (data.currentStockCapture) el('context').textContent += ' · ' + t.currentStockCapture + ': ' + data.currentStockCapture.capturedAt;
                el('parameters').textContent = JSON.stringify(parameters, null, 2);
                message(t.loading + ' ' + t.loaded + ': ' + data.loaded + ' / ' + data.total);
                if (data.warnings.length) {
                    el('warnings').hidden = false;
                    el('warnings').querySelector('pre').textContent = JSON.stringify(data.warnings, null, 2);
                }
                render();
            } while (!state.complete);
            if (state.revision) { rememberDraft(state.token); await refreshDrafts().catch(() => {}); }
            message(state.revision ? t.draftSaved : t.complete);
        } catch (error) {
            state.complete = false;
            message((error.name === 'AbortError' ? '' : error.message + ' ') + t.incomplete, true);
        } finally { if (requestId === state.requestId) busy(false); }
    });
    el('cancel').addEventListener('click', () => { if (state.controller) state.controller.abort(); });
    root.addEventListener('click', (event) => {
        const link = event.target.closest('[data-child-sku]');
        if (!link) return;
        const index = state.rows.findIndex((row) => row.sku.trim().toUpperCase() === link.dataset.childSku.trim().toUpperCase());
        if (index < 0) return;
        resetFilters(); state.page = Math.floor(index / 25); render();
        root.querySelector('[data-edit-form="' + index + '"]').closest('section').scrollIntoView({ block: 'start' });
    });
    el('prev').addEventListener('click', () => { if (state.page > 0) { state.page--; render(); } });
    el('next').addEventListener('click', () => { state.page++; render(); });
    function resetDeliveryQuestions() {
        const option = el('scenario').selectedOptions[0];
        el('deliveries').hidden = !option || !option.value;
        el('scope').textContent = option?.dataset.scope || '';
        el('one-off').value = option?.dataset.oneOff || 'EXCLUDE';
        el('transit').value = el('other').value = '';
        el('list').hidden = true;
        el('lines').replaceChildren();
        for (const [code, name] of Object.entries(JSON.parse(option?.dataset.groups || '{}'))) {
            const label = document.createElement('label');
            const title = document.createElement('span');
            title.textContent = name;
            const field = document.createElement('textarea');
            field.rows = 3;
            field.dataset.group = code;
            field.placeholder = 'SKU   12';
            label.append(title, field);
            el('lines').append(label);
        }
    }
    resetDeliveryQuestions();
    el('other').addEventListener('change', () => { el('list').hidden = el('other').value !== 'LIST'; });
    el('scenario').addEventListener('change', () => {
        resetDeliveryQuestions();
        state.rows = []; state.token = ''; state.complete = false; state.page = 0;
        resetFilters();
        el('context').textContent = ''; el('message').textContent = ''; el('warnings').hidden = true;
        el('parameters').textContent = '';
        render(); busy(false);
    });
    ['hide-minimum-zero', 'hide-no-sales', 'product-group', 'product-subgroup', 'order-filter'].forEach((name) => el(name).addEventListener('change', () => {
        state.filters.hideMinimumZero = el('hide-minimum-zero').checked;
        state.filters.hideNoSales = el('hide-no-sales').checked;
        state.filters.productGroup = el('product-group').value;
        if (name === 'product-group') state.filters.productSubgroup = '';
        else state.filters.productSubgroup = el('product-subgroup').value;
        state.filters.order = el('order-filter').value;
        state.page = 0;
        render();
    }));
    el('reset-filters').addEventListener('click', () => { resetFilters(); state.page = 0; render(); });
    root.querySelectorAll('[data-export]').forEach((button) => button.addEventListener('click', () => {
        if (!state.complete || state.busy) return;
        const form = document.createElement('form');
        form.method = 'POST'; form.action = config.exportUrl; form.hidden = true;
        Object.entries({ action: 'lps_purchase_export', _wpnonce: config.nonce, token: state.token, revision: state.revision, format: button.dataset.export }).forEach(([name, value]) => {
            const field = document.createElement('input'); field.name = name; field.value = value; form.appendChild(field);
        });
        document.body.appendChild(form); form.submit(); form.remove();
    }));
    function rememberDraft(token) {
        try {
            const url = new URL(window.location.href);
            url.searchParams.set('purchase_draft', token);
            window.history.replaceState(null, '', url);
        } catch (_) { /* Embedded fixture or restricted history does not affect saving. */ }
    }
    async function refreshDrafts() {
        if (!el('drafts')) return;
        const data = await api('drafts', {});
        el('drafts').innerHTML = '<option value="">—</option>' + (data.items || []).map(d =>
            '<option value="' + escape(d.token) + '">' + escape(d.title + ' · ' + d.created_at + ' UTC') + '</option>').join('');
        el('drafts').value = state.token;
    }
    async function openDraft(token) {
        if (!token || state.busy) return;
        const requestId = ++state.requestId;
        state.controller = new AbortController(); busy(true); message(t.loading);
        try {
            const data = await api('open', {token});
            if (requestId !== state.requestId) return;
            state.token = data.token; state.revision = data.revision;
            state.rows = data.items; state.complete = true; state.page = 0;
            resetFilters();
            el('parameters').textContent = JSON.stringify(data, (key,value) => key === 'items' ? undefined : value, 2);
            el('context').textContent = data.scenario.name + ' · v' + data.scenario.version + ' · ' + data.query.period.from + ' — ' + data.query.period.to
                + ' · ' + t.currentStockCapture + ': ' + ((data.currentStockCapture || {}).capturedAt || data.createdAt) + oneOffSummary(data.query) + receiptSummary(data.receiptAnswers);
            el('warnings').hidden = true;
            if (!Array.from(el('drafts').options).some(option => option.value === token)) {
                el('drafts').add(new Option(data.scenario.name + ' · ' + data.createdAt, token));
            }
            el('drafts').value = token;
            rememberDraft(token); render(); message(t.draftOpened);
        } catch(error) { state.complete = false; message(error.message || t.error, true); }
        finally { if (requestId === state.requestId) busy(false); }
    }
    if (el('open')) el('open').addEventListener('click', () => openDraft(el('drafts').value));
    const resume = new URLSearchParams(window.location.search).get('purchase_draft');
    if (resume && /^[a-f0-9]{32}$/.test(resume)) openDraft(resume);
}());
