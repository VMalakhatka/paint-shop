(function () {
    'use strict';

    const config = window.LPS_ANALYTICS_SCENARIOS || {};
    const i18n = config.i18n || {};
    const analyticsI18n = config.analyticsI18n || {};
    const root = document.getElementById('lps-analytics-scenarios');
    if (!root || root.dataset.analyticsSchema !== '4') return;

    const productSelections = [
        'groups', 'groupLevel1', 'groupLevel2', 'groupLevel3', 'groupLevel4',
        'groupLevel5', 'groupLevel6', 'departments', 'productTypes', 'units',
        'currentSuppliers', 'supplierStates'
    ];
    const movementSelections = [
        'operationKinds', 'movementClasses', 'demandModes', 'documentTypes',
        'stockDirections', 'paymentTerms', 'customerSegments', 'counterparties',
        'organizationTypes'
    ];
    const dictionaryKeys = { groups: 'productGroups' };
    const state = {
        scenarios: [],
        warehouses: [],
        capabilities: null,
        compatible: null,
        selectedId: 0,
        busy: false,
        pendingProfile: null,
        capabilitiesRequestId: 0,
        stockOnlyWarehouseIds: []
    };
    const el = (id) => document.getElementById(id);
    const warehouses = el('lps-as-warehouses');
    const form = el('lps-as-form');
    const conditions = window.LPS_CONDITIONS?.(root, 'lps-as', analyticsI18n.filterLabels || {});
    const availabilityEditor = window.LPS_AVAILABILITY(root, config.warehouseGroups || [], warehouses);
    ['availabilityPercent', 'stockoutPercent', 'availabilityStatus'].forEach((key) => {
        el('lps-as-sort-field').add(new Option(analyticsI18n[key] || key, key));
    });

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function label(key, fallback) { return i18n[key] || analyticsI18n[key] || fallback || key; }

    function setBusy(busy) {
        state.busy = busy;
        el('lps-as-spinner').classList.toggle('is-active', busy);
        const save = el('lps-as-save');
        const create = el('lps-as-new');
        const duplicate = el('lps-as-duplicate');
        const archive = el('lps-as-archive');
        warehouses.disabled = busy || !warehouses.options.length;
        root.querySelectorAll('[data-warehouse-usage]').forEach((node) => { node.disabled = busy; });
        root.querySelectorAll('.lps-as-list-item').forEach((button) => { button.disabled = busy; });
        if (save) save.disabled = busy || state.compatible === false;
        if (create) create.disabled = busy;
        if (duplicate) duplicate.disabled = busy || !state.selectedId;
        if (archive) archive.disabled = busy || !state.selectedId;
    }

    function setMessage(message, type) {
        const node = el('lps-as-message');
        node.hidden = !message;
        node.className = 'lps-as-message' + (type ? ' is-' + type : '');
        node.textContent = message || '';
    }

    function errorMessage(error) {
        const data = error && error.data ? error.data : {};
        const body = data.body || {};
        const code = data.code || body.code || '';
        const message = data.message || body.message || error.message || i18n.loadFailed || 'Request failed.';
        return code ? code + ': ' + message : message;
    }

    async function api(operation, fields) {
        const request = new URLSearchParams();
        request.set('action', 'lps_analytics_scenarios');
        request.set('_ajax_nonce', config.nonce || '');
        request.set('operation', operation);
        Object.entries(fields || {}).forEach((entry) => {
            const value = typeof entry[1] === 'object' ? JSON.stringify(entry[1]) : String(entry[1]);
            request.set(entry[0], value);
        });
        const response = await fetch(config.ajaxUrl, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: request.toString()
        });
        let json;
        try { json = await response.json(); } catch (error) { throw new Error(i18n.loadFailed || 'Request failed.'); }
        if (!response.ok || !json.success) {
            const failure = new Error((json.data && json.data.message) || i18n.loadFailed || 'Request failed.');
            failure.data = json.data || { httpStatus: response.status };
            throw failure;
        }
        return json.data || {};
    }

    function selectedWarehouseIds() {
        return Array.from(warehouses.selectedOptions).map((option) => Number(option.value)).filter((value) => value > 0).sort((a, b) => a - b);
    }

    function renderWarehouseUsage() {
        const scope = selectedWarehouseIds();
        state.stockOnlyWarehouseIds = state.stockOnlyWarehouseIds.filter((id) => scope.includes(id));
        const target = el('lps-as-warehouse-usage');
        target.innerHTML = scope.map((id) => {
            const warehouse = state.warehouses.find((item) => Number(item.id) === id);
            return '<p><label>' + escapeHtml(id + ' — ' + (warehouse?.name || id)) + ' <select data-warehouse-usage="' + id + '">' +
                '<option value="FULL">' + escapeHtml(i18n.warehouseFull || 'Full analytics') + '</option>' +
                '<option value="STOCK_ONLY"' + (state.stockOnlyWarehouseIds.includes(id) ? ' selected' : '') + '>' + escapeHtml(i18n.warehouseStockOnly || 'Current stock only') + '</option></select></label></p>';
        }).join('');
    }
    el('lps-as-warehouse-usage').addEventListener('change', () => {
        state.stockOnlyWarehouseIds = Array.from(el('lps-as-warehouse-usage').querySelectorAll('select')).filter((node) => node.value === 'STOCK_ONLY').map((node) => Number(node.dataset.warehouseUsage)).sort((a,b) => a-b);
    });

    function renderWarehouseOptions(items) {
        state.warehouses = Array.isArray(items) ? items : [];
        warehouses.innerHTML = state.warehouses.map((item) => '<option value="' + Number(item.id) + '">' + escapeHtml(item.id + ' — ' + item.name) + '</option>').join('');
        warehouses.disabled = !state.warehouses.length;
    }

    function renderList() {
        const list = el('lps-as-list');
        if (!state.scenarios.length) {
            list.innerHTML = '<p class="description">' + escapeHtml(i18n.noScenarios || 'No scenarios have been created yet.') + '</p>';
            return;
        }
        list.innerHTML = state.scenarios.map((scenario) =>
            '<button type="button" class="lps-as-list-item' + (Number(scenario.id) === state.selectedId ? ' is-selected' : '') + '" data-scenario-id="' + Number(scenario.id) + '"' + (state.busy ? ' disabled' : '') + '>' +
            '<strong>' + escapeHtml(scenario.name) + '</strong><span>' + escapeHtml((scenario.status === 'archived' ? i18n.archivedStatus : i18n.active) || scenario.status) +
            ' · v' + Number(scenario.version || 1) + ' · analytics v' + Number(scenario.schemaVersion || 1) + '</span></button>'
        ).join('');
        list.querySelectorAll('[data-scenario-id]').forEach((button) => button.addEventListener('click', () => selectScenario(Number(button.dataset.scenarioId))));
    }

    function capability(name) { return state.capabilities && state.capabilities.filters ? state.capabilities.filters[name] : null; }
    function dictionary(name) { return state.capabilities && state.capabilities.dictionaries ? (state.capabilities.dictionaries[dictionaryKeys[name] || name] || []) : []; }

    function modeOptions(modes) {
        const captions = { ANY: i18n.any || 'Any', INCLUDE: i18n.include || 'Include', EXCLUDE: i18n.exclude || 'Exclude' };
        return (Array.isArray(modes) && modes.length ? modes : ['ANY', 'INCLUDE', 'EXCLUDE'])
            .map((mode) => '<option value="' + escapeHtml(mode) + '">' + escapeHtml(captions[mode] || mode) + '</option>').join('');
    }

    function renderDictionaryFilter(name, section) {
        const cap = capability(name);
        if (!cap || !cap.supported) return '';
        const caption = (analyticsI18n.filterLabels && analyticsI18n.filterLabels[name]) || name;
        const options = dictionary(name).map((item) => {
            const value = item.code == null ? (item.value == null ? item.id : item.value) : item.code;
            if (value == null) return '';
            return '<option value="' + escapeHtml(value) + '">' + escapeHtml((item.name || item.label || value) + (item.count == null ? '' : ' (' + item.count + ')')) + '</option>';
        }).join('');
        return '<div class="lps-as-selection" data-lps-as-selection="' + escapeHtml(name) + '" data-lps-as-section="' + section + '">' +
            '<label><span>' + escapeHtml(caption) + '</span><select class="lps-as-values" multiple size="6">' + options + '</select></label>' +
            '<select class="lps-as-mode">' + modeOptions(cap.modes) + '</select></div>';
    }

    function bindSelectionModes() {
        root.querySelectorAll('.lps-as-selection').forEach((container) => {
            const mode = container.querySelector('.lps-as-mode');
            const values = container.querySelector('.lps-as-values, textarea');
            const sync = () => { if (values) values.disabled = !mode || mode.value === 'ANY'; };
            if (mode) mode.addEventListener('change', sync);
            sync();
        });
    }

    function renderFilters() {
        const productGrid = el('lps-as-product-filter-grid');
        const movementGrid = el('lps-as-movement-filter-grid');
        productGrid.querySelectorAll('.lps-as-selection:not(.lps-as-text-selection)').forEach((node) => node.remove());
        productGrid.querySelectorAll('.lps-as-text-selection').forEach((node) => {
            const cap = capability(node.dataset.lpsAsSelection);
            node.hidden = !cap || !cap.supported;
        });
        movementGrid.innerHTML = '';
        productSelections.forEach((name) => productGrid.insertAdjacentHTML('beforeend', renderDictionaryFilter(name, 'product')));
        movementSelections.forEach((name) => movementGrid.insertAdjacentHTML('beforeend', renderDictionaryFilter(name, 'movement')));
        bindSelectionModes();
        conditions?.refresh(state.capabilities);
    }

    async function loadCapabilities() {
        const requestId = ++state.capabilitiesRequestId;
        const warehouseIds = selectedWarehouseIds();
        if (!warehouseIds.length) {
            state.capabilities = null;
            state.compatible = null;
            renderFilters();
            el('lps-as-scope-meta').textContent = i18n.selectWarehouses || 'Select warehouses.';
            setBusy(false);
            return;
        }
        setBusy(true);
        el('lps-as-scope-meta').textContent = i18n.capabilitiesLoading || 'Loading filters...';
        try {
            const data = await api('v4_capabilities', { payloadJson: {
                sourceDatabase: el('lps-as-source').value || 'Paint_Ua', warehouseIds: warehouseIds
            } });
            if (requestId !== state.capabilitiesRequestId) return;
            state.capabilities = data;
            state.compatible = Number(data.analyticsSchemaVersion) >= 4 && data.compatibleGeneration === true;
            renderFilters();
            const snapshots = (data.warehouses || []).map((item) => item.name + ' · v' + (item.analyticsSchemaVersion || '—') + ' · ' + (item.asOf || item.status || '')).join('; ');
            el('lps-as-scope-meta').textContent = snapshots;
            if (!state.compatible) {
                setMessage(analyticsI18n.schemaV4Required || 'Analytics schema v4 is required.', 'error');
            } else {
                setMessage('', '');
            }
            if (state.pendingProfile) {
                applyProfileFields(state.pendingProfile);
                state.pendingProfile = null;
            }
        } catch (error) {
            if (requestId !== state.capabilitiesRequestId) return;
            state.capabilities = null;
            state.compatible = false;
            setMessage(errorMessage(error), 'error');
            el('lps-as-scope-meta').textContent = i18n.capabilitiesFailed || 'Filters could not be loaded.';
        } finally {
            if (requestId === state.capabilitiesRequestId) setBusy(false);
        }
    }

    function parseTextValues(text) {
        return Array.from(new Set(String(text || '').split(/[\r\n;,|]+/).map((value) => value.trim()).filter(Boolean)));
    }

    function collectSelection(container) {
        const mode = container.querySelector('.lps-as-mode');
        const select = container.querySelector('.lps-as-values');
        const textarea = container.querySelector('textarea');
        const values = select ? Array.from(select.selectedOptions).map((option) => option.value) : parseTextValues(textarea ? textarea.value : '');
        return { mode: mode && values.length ? mode.value : 'ANY', values: values };
    }

    function collectFilters(section) {
        if (conditions) return conditions.read(section);
        const result = {};
        root.querySelectorAll('[data-lps-as-section="' + section + '"]').forEach((container) => {
            const name = container.dataset.lpsAsSelection;
            const cap = capability(name);
            if (!cap || !cap.supported) return;
            const selection = collectSelection(container);
            if (selection.mode !== 'ANY' && selection.values.length) result[name] = selection;
        });
        return result;
    }

    function updatePeriodFields() {
        const rolling = el('lps-as-period-mode').value === 'ROLLING_DAYS';
        const days = el('lps-as-period-days');
        el('lps-as-period-days-field').hidden = !rolling;
        days.disabled = !rolling;
        days.required = rolling;
        ['from', 'to'].forEach((key) => {
            el('lps-as-period-' + key).readOnly = rolling;
            el('lps-as-period-' + key).required = !rolling;
        });
        const count = Number(days.value);
        if (!rolling || !Number.isInteger(count) || count < 1 || count > 3650) return;
        const today = config.serverDate || el('lps-as-period-to').defaultValue;
        const start = new Date(today + 'T00:00:00Z');
        start.setUTCDate(start.getUTCDate() - count + 1);
        el('lps-as-period-from').value = start.toISOString().slice(0, 10);
        el('lps-as-period-to').value = today;
    }

    function buildProfile() {
        const productFilters = collectFilters('product');
        const search = el('lps-as-search').value.trim();
        if (search) productFilters.search = search;
        return {
            schemaVersion: 4,
            context: { sourceDatabase: el('lps-as-source').value || 'Paint_Ua', warehouseIds: selectedWarehouseIds() },
            period: el('lps-as-period-mode').value === 'ROLLING_DAYS'
                ? { mode: 'ROLLING_DAYS', days: Number(el('lps-as-period-days').value) }
                : { mode: 'FIXED', from: el('lps-as-period-from').value, to: el('lps-as-period-to').value },
            productFilters: productFilters,
            movementFilters: collectFilters('movement'),
            calculation: { oneOffSales: el('lps-as-one-off').value, abcBasis: el('lps-as-abc-basis').value, includeReturns: el('lps-as-include-returns').checked, availability: availabilityEditor.read(), stockOnlyWarehouseIds: state.stockOnlyWarehouseIds.filter((id) => selectedWarehouseIds().includes(id)) },
            page: { size: Number(el('lps-as-page-size').value || 50) },
            sort: [{ field: el('lps-as-sort-field').value, direction: el('lps-as-sort-direction').value }],
            presentation: { activeTab: el('lps-as-active-tab').value },
            purchasePlanning: collectPurchasePlanning()
        };
    }

    function collectPurchasePlanning() {
        const groups = [];
        el('lps-as-purchase-groups').querySelectorAll('[data-purchase-group]').forEach((row) => {
            if (!row.querySelector('[data-field="selected"]').checked) return;
            const group = { code: row.dataset.purchaseGroup };
            ['receivingWarehouseId', 'minimumWarehouseId', 'leadTimeDays', 'targetDays', 'safetyDays'].forEach((field) => {
                const value = row.querySelector('[data-field="' + field + '"]').value;
                group[field] = value === '' ? null : Number(value);
            });
            group.supplyFromGroupCode = row.querySelector('[data-field="supplyFromGroupCode"]').value;
            group.respectMaximumStock = row.querySelector('[data-field="respectMaximumStock"]').checked;
            groups.push(group);
        });
        return { version: 2, includeOneOffSales: el('lps-as-purchase-one-off').checked, excludeFreezing: el('lps-as-purchase-exclude-freezing').checked, allowActualSalesWithoutAvailability: el('lps-as-purchase-history-fallback').checked, noOtherIncomingOrders: el('lps-as-purchase-no-incoming').checked, noSupplierMinimumOrder: el('lps-as-purchase-no-moq').checked, currentReceiptsWithinLeadTime: el('lps-as-purchase-receipts-on-time').checked, coldCoverageEnabled: el('lps-as-purchase-cold').checked, freezingTargetDays: Number(el('lps-as-purchase-freezing-days').value), nonFreezingTargetDays: Number(el('lps-as-purchase-nonfreezing-days').value), packRounding: el('lps-as-purchase-pack').value, stockoutCorrectionEnabled: el('lps-as-purchase-stockout').checked, maxDemandMultiplier: Number(el('lps-as-purchase-demand-cap').value), enabled: el('lps-as-purchase-enabled').checked, allowTransfers: el('lps-as-purchase-transfers').checked, groups: groups };
    }

    function syncColdPeriods() {
        const disabled = !el('lps-as-purchase-cold').checked;
        el('lps-as-purchase-freezing-days').disabled = disabled;
        el('lps-as-purchase-nonfreezing-days').disabled = disabled;
    }

    function applyPurchasePlanning(plan) {
        plan = plan || {};
        el('lps-as-purchase-one-off').checked = plan.includeOneOffSales === true;
        el('lps-as-purchase-history-fallback').checked = plan.allowActualSalesWithoutAvailability === true;
        el('lps-as-purchase-no-incoming').checked = plan.noOtherIncomingOrders === true;
        el('lps-as-purchase-no-moq').checked = plan.noSupplierMinimumOrder === true;
        el('lps-as-purchase-receipts-on-time').checked = plan.currentReceiptsWithinLeadTime === true;
        el('lps-as-purchase-cold').checked = plan.coldCoverageEnabled === true;
        el('lps-as-purchase-exclude-freezing').checked = plan.excludeFreezing === true;
        syncColdPeriods();
        el('lps-as-purchase-freezing-days').value = plan.freezingTargetDays == null ? 210 : plan.freezingTargetDays;
        el('lps-as-purchase-nonfreezing-days').value = plan.nonFreezingTargetDays == null ? 150 : plan.nonFreezingTargetDays;
        el('lps-as-purchase-pack').value = plan.packRounding || (plan.respectPack === false ? 'NONE' : 'UP');
        el('lps-as-purchase-stockout').checked = plan.stockoutCorrectionEnabled === true;
        el('lps-as-purchase-demand-cap').value = plan.maxDemandMultiplier == null ? 1.1 : plan.maxDemandMultiplier;
        el('lps-as-purchase-enabled').checked = plan.enabled === true;
        el('lps-as-purchase-transfers').checked = plan.allowTransfers === true;
        const saved = new Map((plan.groups || []).map((group) => [group.code, group]));
        const groups = [...(config.warehouseGroups || [])];
        saved.forEach((group, code) => { if (!groups.some((item) => item.code === code)) groups.push({ code: code, name: code + ' · ' + i18n.savedUnavailableValue, warehouseIds: [group.receivingWarehouseId] }); });
        el('lps-as-purchase-groups').innerHTML = groups.map((group) => {
            const value = saved.get(group.code) || {};
            const t = config.purchaseI18n || {};
            const options = (selected) => '<option value="">—</option>' + group.warehouseIds.map((id) => {
                const warehouse = state.warehouses.find((item) => Number(item.id) === Number(id));
                return '<option value="' + Number(id) + '"' + (Number(selected) === Number(id) ? ' selected' : '') + '>' + escapeHtml(warehouse ? warehouse.id + ' · ' + warehouse.name : id) + '</option>';
            }).join('');
            return '<fieldset class="lps-as-purchase-group" data-purchase-group="' + escapeHtml(group.code) + '"><legend><label><input type="checkbox" data-field="selected"' + (saved.has(group.code) ? ' checked' : '') + '> ' + escapeHtml(group.name) + ' [' + group.warehouseIds.map(Number).join(', ') + ']</label></legend><div class="lps-as-grid">' +
                '<label><span>' + escapeHtml(t.receivingWarehouse) + '</span><select data-field="receivingWarehouseId">' + options(value.receivingWarehouseId) + '</select></label>' +
                '<label><span>' + escapeHtml(t.minimumWarehouse) + '</span><select data-field="minimumWarehouseId">' + options(value.minimumWarehouseId == null ? value.receivingWarehouseId : value.minimumWarehouseId) + '</select></label>' +
                '<label class="lps-as-maximum"><span><input type="checkbox" data-field="respectMaximumStock"' + (value.respectMaximumStock !== false ? ' checked' : '') + '> ' + escapeHtml(t.respectMaximumStock) + '</span><small>' + escapeHtml(t.maximumStockHelp) + '</small></label>' +
                '<label><span>' + escapeHtml(t.supplyFromGroupCode) + '</span><select data-field="supplyFromGroupCode"><option value="">' + escapeHtml(t.directSupplier) + '</option>' + groups.filter((item) => item.code !== group.code).map((item) => '<option value="' + escapeHtml(item.code) + '"' + (value.supplyFromGroupCode === item.code ? ' selected' : '') + '>' + escapeHtml(item.name) + '</option>').join('') + '</select></label>' +
                ['leadTimeDays', 'targetDays', 'safetyDays'].map((field) => '<label><span>' + escapeHtml(t[field]) + '</span><input type="number" min="' + (field === 'targetDays' ? 1 : 0) + '" max="' + (field === 'safetyDays' ? 365 : 730) + '" step="1" data-field="' + field + '" value="' + escapeHtml(value[field] == null ? '' : value[field]) + '"></label>').join('') + '</div><p>' + escapeHtml(t.minimumSourceHelp) + '</p><p>' + escapeHtml(t.routeHelp) + '</p></fieldset>';
        }).join('');
    }

    function clearSelections() {
        conditions?.clear();
        el('lps-as-search').value = '';
        root.querySelectorAll('.lps-as-mode').forEach((node) => { node.value = 'ANY'; node.dispatchEvent(new Event('change')); });
        root.querySelectorAll('.lps-as-values').forEach((node) => Array.from(node.options).forEach((option) => { option.selected = false; }));
        root.querySelectorAll('.lps-as-text-selection textarea').forEach((node) => { node.value = ''; });
    }

    function setSelection(section, name, selection) {
        const container = root.querySelector('[data-lps-as-section="' + section + '"][data-lps-as-selection="' + name + '"]');
        if (!container || !selection) return;
        const mode = container.querySelector('.lps-as-mode');
        const values = Array.isArray(selection.values) ? selection.values.map(String) : [];
        if (mode) mode.value = ['INCLUDE', 'EXCLUDE'].includes(selection.mode) ? selection.mode : 'ANY';
        const select = container.querySelector('.lps-as-values');
        const textarea = container.querySelector('textarea');
        if (select) {
            const existing = new Set(Array.from(select.options).map((option) => option.value));
            values.forEach((value) => {
                if (existing.has(value)) return;
                const option = new Option(value + ' · ' + label('savedUnavailableValue', 'Saved value is not available in the current snapshot'), value);
                option.dataset.unavailable = 'true';
                select.appendChild(option);
            });
            Array.from(select.options).forEach((option) => { option.selected = values.includes(option.value); });
        }
        if (textarea) textarea.value = values.join('\n');
        if (mode) mode.dispatchEvent(new Event('change'));
    }

    function legacyProfile(profile) {
        const products = profile.products || {};
        const movements = profile.movements || {};
        const productFilters = {};
        if (products.search) productFilters.search = products.search;
        if (products.supplierMode && products.supplierMode !== 'ANY' && Array.isArray(products.supplierValues)) productFilters.currentSuppliers = { mode: products.supplierMode, values: products.supplierValues };
        const movementFilters = {};
        const names = { operationKind: 'operationKinds', movementClass: 'movementClasses', demandMode: 'demandModes', documentType: 'documentTypes', stockDirection: 'stockDirections', paymentTerms: 'paymentTerms', customerSegment: 'customerSegments', counterparty: 'counterparties' };
        Object.entries(names).forEach((entry) => { if (movements[entry[0]]) movementFilters[entry[1]] = { mode: 'INCLUDE', values: [movements[entry[0]]] }; });
        return {
            schemaVersion: 4, context: profile.context || {},
            period: { from: movements.documentDateFrom || el('lps-as-period-from').value, to: movements.documentDateTo || el('lps-as-period-to').value },
            productFilters: productFilters, movementFilters: movementFilters,
            calculation: { abcBasis: 'GROSS_PROFIT', includeReturns: true }, page: { size: Number(products.perPage || 50) },
            sort: [{ field: 'grossProfit', direction: products.direction === 'ASC' ? 'ASC' : 'DESC' }], presentation: profile.presentation || { activeTab: 'products' }
        };
    }

    function applyProfileFields(profile) {
        clearSelections();
        const normalized = Number(profile.schemaVersion || 1) >= 4 ? profile : legacyProfile(profile);
        const productFilters = normalized.productFilters || {};
        el('lps-as-search').value = productFilters.search || '';
        Object.entries(productFilters).forEach((entry) => { if (entry[0] !== 'search') setSelection('product', entry[0], entry[1]); });
        Object.entries(normalized.movementFilters || {}).forEach((entry) => setSelection('movement', entry[0], entry[1]));
        conditions?.apply(productFilters, normalized.movementFilters || {});
        if (normalized.period) {
            el('lps-as-period-mode').value = normalized.period.mode === 'ROLLING_DAYS' ? 'ROLLING_DAYS' : 'FIXED';
            el('lps-as-period-days').value = String(normalized.period.days || 190);
            if (normalized.period.from) el('lps-as-period-from').value = normalized.period.from;
            if (normalized.period.to) el('lps-as-period-to').value = normalized.period.to;
        }
        updatePeriodFields();
        const calculation = normalized.calculation || {};
        state.stockOnlyWarehouseIds = (calculation.stockOnlyWarehouseIds || []).map(Number);
        renderWarehouseUsage();
        availabilityEditor.apply(calculation.availability);
        el('lps-as-abc-basis').value = calculation.abcBasis || 'GROSS_PROFIT';
        el('lps-as-one-off').value = calculation.oneOffSales || 'AUTO';
        el('lps-as-include-returns').checked = calculation.includeReturns !== false;
        el('lps-as-page-size').value = String((normalized.page || {}).size || 50);
        const sort = Array.isArray(normalized.sort) && normalized.sort[0] ? normalized.sort[0] : {};
        el('lps-as-sort-field').value = sort.field || 'grossProfit';
        el('lps-as-sort-direction').value = sort.direction === 'ASC' ? 'ASC' : 'DESC';
        el('lps-as-active-tab').value = (normalized.presentation || {}).activeTab === 'movements' ? 'movements' : 'products';
        applyPurchasePlanning(normalized.purchasePlanning);
    }

    async function loadScenarioProfile(scenario) {
        const profile = Number(scenario.schemaVersion) >= 4 ? scenario.profile : legacyProfile(scenario.profile || {});
        const selected = (profile.context && profile.context.warehouseIds || []).map(Number);
        Array.from(warehouses.options).forEach((option) => { option.selected = selected.includes(Number(option.value)); });
        state.pendingProfile = profile;
        setMessage((i18n.capabilitiesLoading || 'Loading supported filters and dictionaries...') + ' ' + scenario.name, 'info');
        await loadCapabilities();
    }

    function resetEditor() {
        state.selectedId = 0;
        state.capabilities = null;
        state.compatible = null;
        state.pendingProfile = null;
        state.stockOnlyWarehouseIds = [];
        Array.from(warehouses.options).forEach((option) => { option.selected = false; });
        renderWarehouseUsage();
        el('lps-as-id').value = '';
        el('lps-as-version').value = '0';
        el('lps-as-name').value = '';
        el('lps-as-description').value = '';
        el('lps-as-visibility').value = 'shared';
        el('lps-as-status').value = 'active';
        el('lps-as-active-tab').value = 'products';
        el('lps-as-period-mode').value = 'ROLLING_DAYS';
        el('lps-as-period-days').value = '190';
        updatePeriodFields();
        el('lps-as-editor-meta').textContent = i18n.newScenario || 'New scenario';
        el('lps-as-revisions').hidden = true;
        clearSelections();
        applyPurchasePlanning(null);
        availabilityEditor.apply(null);
        renderFilters();
        el('lps-as-scope-meta').textContent = i18n.selectWarehouses || 'Select warehouses.';
        renderList();
        setBusy(false);
    }

    async function selectScenario(id) {
        const scenario = state.scenarios.find((item) => Number(item.id) === id);
        if (!scenario) return;
        state.selectedId = id;
        el('lps-as-id').value = String(id);
        el('lps-as-version').value = String(scenario.version || 1);
        el('lps-as-name').value = scenario.name || '';
        el('lps-as-description').value = scenario.description || '';
        el('lps-as-visibility').value = scenario.visibility === 'personal' ? 'personal' : 'shared';
        el('lps-as-status').value = scenario.status === 'archived' ? 'archived' : 'active';
        el('lps-as-editor-meta').textContent = (i18n.version || 'Version') + ' ' + (scenario.version || 1) + ' · ' + (scenario.owner || '');
        renderList();
        await loadScenarioProfile(scenario);
        loadRevisions(id);
    }

    async function loadRevisions(id) {
        try {
            const data = await api('revisions', { scenarioId: id });
            const items = data.items || [];
            el('lps-as-revisions').hidden = !items.length;
            el('lps-as-revision-list').innerHTML = items.map((item) => '<p><strong>v' + Number(item.version) + '</strong> · ' + escapeHtml(item.changedBy) + ' · ' + escapeHtml(item.changedAt) + '</p>').join('');
        } catch (error) { el('lps-as-revisions').hidden = true; }
    }

    async function saveScenario(event) {
        event.preventDefault();
        if (!selectedWarehouseIds().length) { setMessage(i18n.selectWarehouses || 'Select warehouses.', 'error'); return; }
        if (state.compatible !== true) { setMessage(analyticsI18n.schemaV4Required || 'Analytics schema v4 is required.', 'error'); return; }
        setBusy(true);
        try {
            const data = await api('save', {
                scenarioId: state.selectedId || 0,
                expectedVersion: Number(el('lps-as-version').value || 0),
                name: el('lps-as-name').value,
                description: el('lps-as-description').value,
                visibility: el('lps-as-visibility').value,
                status: el('lps-as-status').value,
                profileJson: buildProfile()
            });
            state.scenarios = data.items || [];
            setMessage(i18n.saved || 'Scenario saved.', 'success');
            await selectScenario(Number(data.selectedId));
        } catch (error) { setMessage(errorMessage(error), 'error'); }
        finally { setBusy(false); }
    }

    async function duplicateScenario() {
        if (!state.selectedId) return;
        setBusy(true);
        try {
            const data = await api('duplicate', { scenarioId: state.selectedId });
            state.scenarios = data.items || [];
            setMessage(i18n.saved || 'Scenario saved.', 'success');
            await selectScenario(Number(data.selectedId));
        } catch (error) { setMessage(errorMessage(error), 'error'); }
        finally { setBusy(false); }
    }

    async function archiveScenario() {
        if (!state.selectedId || !window.confirm(i18n.confirmArchive || 'Archive this scenario?')) return;
        setBusy(true);
        try {
            const data = await api('archive', { scenarioId: state.selectedId, expectedVersion: Number(el('lps-as-version').value || 0) });
            state.scenarios = data.items || [];
            setMessage(i18n.archived || 'Scenario archived.', 'success');
            resetEditor();
        } catch (error) { setMessage(errorMessage(error), 'error'); }
        finally { setBusy(false); }
    }

    async function bootstrap() {
        setBusy(true);
        setMessage(i18n.loading || 'Loading scenarios...', 'info');
        try {
            const data = await api('bootstrap');
            state.scenarios = data.items || [];
            el('lps-as-source').value = data.sourceDatabase || 'Paint_Ua';
            renderWarehouseOptions(data.warehouses || []);
            if (!data.warehouseDirectoryReady) throw new Error(data.warehouseDirectoryMessage || i18n.noScope || 'Warehouses are unavailable.');
            renderList();
            resetEditor();
            setMessage('', '');
        } catch (error) { setMessage(errorMessage(error), 'error'); }
        finally { setBusy(false); }
    }

    warehouses.addEventListener('change', () => { state.pendingProfile = null; renderWarehouseUsage(); loadCapabilities(); });
    el('lps-as-period-mode').addEventListener('change', updatePeriodFields);
    el('lps-as-purchase-cold').addEventListener('change', syncColdPeriods);
    el('lps-as-period-days').addEventListener('input', updatePeriodFields);
    form.addEventListener('submit', saveScenario);
    el('lps-as-new').addEventListener('click', resetEditor);
    el('lps-as-duplicate').addEventListener('click', duplicateScenario);
    el('lps-as-archive').addEventListener('click', archiveScenario);
    bootstrap();
}());
