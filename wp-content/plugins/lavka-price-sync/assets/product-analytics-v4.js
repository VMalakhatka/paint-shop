(function () {
    'use strict';

    const config = window.LPS_PRODUCT_ANALYTICS || {};
    const i18n = config.i18n || {};
    const globalWarehouseGroups = Array.isArray(config.warehouseGroups) ? config.warehouseGroups : [];
    const root = document.getElementById('lps-product-analytics');
    if (!root || root.dataset.analyticsSchema !== '4') return;

    const productSelections = [
        'currentSuppliers', 'groups', 'groupLevel1', 'groupLevel2', 'groupLevel3', 'groupLevel4',
        'groupLevel5', 'groupLevel6', 'departments', 'productTypes', 'units',
        'supplierStates'
    ];
    const movementSelections = [
        'operationKinds', 'movementClasses', 'demandModes', 'documentTypes',
        'stockDirections', 'paymentTerms', 'customerSegments', 'counterparties',
        'organizationTypes'
    ];
    const dictionaryKeys = { groups: 'productGroups' };
    const state = {
        sourceDatabase: 'Paint_Ua',
        warehouseIds: [],
        capabilities: null,
        rows: [],
        response: null,
        reportRequest: null,
        comparison: [],
        reportPeriod: null,
        serverDate: null,
        scenarios: [],
        activeTab: 'products',
        currentCursor: null,
        nextCursor: null,
        cursorHistory: [],
        busy: false,
        pendingScenario: null,
        applyingScenario: false,
        activeScenarioProfile: null,
        scenarioModified: false,
        capabilitiesRequestId: 0
    };

    const el = (id) => document.getElementById(id);
    const warehouseSelect = el('lps-pa-warehouses');
    const availabilityEditor = window.LPS_AVAILABILITY(root, globalWarehouseGroups, warehouseSelect);
    const sourceInput = el('lps-pa-source');
    const form = el('lps-pa-v4-filters');
    const productFilterGrid = el('lps-pa-product-filter-grid');
    const movementFilterGrid = el('lps-pa-movement-filter-grid');
    const scenarioSelect = el('lps-pa-scenario-select');
    const conditions = window.LPS_CONDITIONS?.(root, 'lps-pa', i18n.filterLabels || {});
    const numberFormat = new Intl.NumberFormat(config.locale || undefined, { maximumFractionDigits: 2 });
    const moneyFormat = new Intl.NumberFormat(config.locale || undefined, {
        style: 'currency', currency: config.currency || 'UAH', maximumFractionDigits: 2
    });

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function label(key, fallback) {
        return i18n[key] || fallback || key;
    }

    function statusLabel(value) {
        return (i18n.statusLabels && i18n.statusLabels[value]) || value || label('unknownValue', 'Not confirmed');
    }

    function number(value) {
        return value == null || value === '' ? '—' : numberFormat.format(Number(value));
    }

    function money(value) {
        return value == null || value === '' ? '—' : moneyFormat.format(Number(value));
    }

    function metricCaption(caption, help) {
        const text = escapeHtml(caption);
        return help
            ? '<abbr class="lps-pa-metric-help" title="' + escapeHtml(help) + '">' + text + '</abbr>'
            : text;
    }

    function setBusy(busy, message, activity) {
        state.busy = busy;
        if (el('lps-pa-compare-add')) el('lps-pa-compare-add').disabled = busy || !state.reportRequest || state.comparison.length >= 50;
        el('lps-pa-one-off').disabled = busy;
        const spinner = el('lps-pa-spinner');
        if (spinner) spinner.classList.toggle('is-active', busy);
        const buildButton = el('lps-pa-build');
        const buildSpinner = el('lps-pa-build-spinner');
        const buildStatus = el('lps-pa-build-status');
        const queryBusy = busy && activity === 'query';
        [buildButton, el('lps-pa-reload'), el('lps-pa-reset')].forEach((button) => {
            if (button) button.disabled = busy;
        });
        if (scenarioSelect) scenarioSelect.disabled = busy;
        if (warehouseSelect) warehouseSelect.disabled = busy || !warehouseSelect.options.length;
        if (buildButton) {
            if (!buildButton.dataset.idleLabel) buildButton.dataset.idleLabel = buildButton.textContent;
            buildButton.textContent = queryBusy ? message : buildButton.dataset.idleLabel;
            buildButton.setAttribute('aria-busy', queryBusy ? 'true' : 'false');
        }
        if (buildSpinner) buildSpinner.classList.toggle('is-active', queryBusy);
        if (buildStatus) buildStatus.textContent = queryBusy ? message : '';
        if (form) form.setAttribute('aria-busy', queryBusy ? 'true' : 'false');
        if (message) setMessage(message, 'info');
    }

    function setMessage(message, type) {
        const node = el('lps-pa-message');
        if (!node) return;
        node.hidden = !message;
        node.className = 'lps-pa-message' + (type ? ' is-' + type : '');
        node.textContent = message || '';
    }

    function errorMessage(error) {
        const data = error && error.data ? error.data : {};
        const body = data.body || {};
        const code = data.code || body.code || '';
        const message = data.message || body.message || error.message || label('loadFailed', 'Request failed.');
        return code ? code + ': ' + message : message;
    }

    async function api(operation, payload) {
        const request = new URLSearchParams();
        request.set('action', 'lps_product_analytics');
        request.set('_ajax_nonce', config.nonce || '');
        request.set('operation', operation);
        if (payload !== undefined) request.set('payloadJson', JSON.stringify(payload));
        let response;
        try {
            response = await fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: request.toString()
            });
        } catch (networkError) {
            const error = new Error(networkError.message || label('loadFailed', 'Request failed.'));
            error.data = { httpStatus: 0 };
            throw error;
        }
        let json;
        try {
            json = await response.json();
        } catch (parseError) {
            const error = new Error(label('loadFailed', 'Request failed.'));
            error.data = { httpStatus: response.status };
            throw error;
        }
        if (!response.ok || !json.success) {
            const error = new Error((json.data && json.data.message) || label('loadFailed', 'Request failed.'));
            error.data = json.data || { httpStatus: response.status };
            throw error;
        }
        return json.data || {};
    }

    function selectedWarehouseIds() {
        return Array.from(warehouseSelect.selectedOptions)
            .map((option) => Number(option.value))
            .filter((value) => value > 0)
            .sort((left, right) => left - right);
    }

    function rememberWarehouses() {
        try { window.localStorage.setItem('lpsProductAnalyticsWarehouses', JSON.stringify(state.warehouseIds)); } catch (error) { /* no-op */ }
    }

    function rememberedWarehouses() {
        try {
            const values = JSON.parse(window.localStorage.getItem('lpsProductAnalyticsWarehouses') || '[]');
            return Array.isArray(values) ? values.map(Number).filter((value) => value > 0) : [];
        } catch (error) { return []; }
    }

    function populateWarehouses(items) {
        warehouseSelect.innerHTML = '';
        const remembered = rememberedWarehouses();
        (items || []).forEach((warehouse) => {
            const option = document.createElement('option');
            option.value = String(warehouse.id);
            option.textContent = warehouse.id + ' — ' + warehouse.name;
            option.selected = remembered.includes(Number(warehouse.id));
            warehouseSelect.appendChild(option);
        });
        if (!warehouseSelect.selectedOptions.length && warehouseSelect.options.length) {
            warehouseSelect.options[0].selected = true;
        }
        warehouseSelect.disabled = !warehouseSelect.options.length;
        state.warehouseIds = selectedWarehouseIds();
    }

    function populateScenarios(items) {
        state.scenarios = Array.isArray(items) ? items : [];
        const first = scenarioSelect.options[0];
        scenarioSelect.innerHTML = '';
        scenarioSelect.appendChild(first || new Option(label('selectScenario', 'Use temporary filters without a scenario'), ''));
        state.scenarios.forEach((scenario) => {
            const option = document.createElement('option');
            option.value = String(scenario.id);
            option.textContent = scenario.name + (scenario.schemaVersion >= 4 ? '' : ' · ' + label('legacyScenario', 'legacy scenario'));
            scenarioSelect.appendChild(option);
        });
    }

    async function bootstrap() {
        setBusy(true, label('loading', 'Loading product analytics...'));
        try {
            const data = await api('v4_bootstrap');
            state.sourceDatabase = data.sourceDatabase || 'Paint_Ua';
            state.serverDate = data.serverDate;
            sourceInput.value = state.sourceDatabase;
            populateWarehouses(data.warehouses || []);
            populateScenarios(data.scenarios || []);
            if (!data.warehouseDirectoryReady) throw new Error(data.warehouseDirectoryMessage || label('noSnapshots', 'No warehouses are available.'));
            if (!state.warehouseIds.length) throw new Error(label('selectWarehouses', 'Select warehouses.'));
            await loadCapabilities();
        } catch (error) {
            setMessage(errorMessage(error), 'error');
        } finally {
            setBusy(false);
        }
    }

    function capability(name) {
        return state.capabilities && state.capabilities.filters ? state.capabilities.filters[name] : null;
    }

    function dictionary(name) {
        if (!state.capabilities || !state.capabilities.dictionaries) return [];
        return state.capabilities.dictionaries[dictionaryKeys[name] || name] || [];
    }

    function modeOptions(modes) {
        const allowed = Array.isArray(modes) && modes.length ? modes : ['ANY', 'INCLUDE', 'EXCLUDE'];
        const labels = {
            ANY: label('any', 'Do not apply this condition'),
            INCLUDE: label('include', 'Include selected values'),
            EXCLUDE: label('exclude', 'Exclude selected values')
        };
        return allowed.map((mode) => '<option value="' + escapeHtml(mode) + '">' + escapeHtml(labels[mode] || mode) + '</option>').join('');
    }

    function renderDictionaryFilter(name, section) {
        const cap = capability(name);
        if (!cap || !cap.supported) return '';
        const options = dictionary(name).map((item) => {
            const value = item.code == null ? (item.value == null ? item.id : item.value) : item.code;
            if (value == null) return '';
            const caption = (item.name || item.label || value) + (item.count == null ? '' : ' (' + number(item.count) + ')');
            return '<option value="' + escapeHtml(value) + '">' + escapeHtml(caption) + '</option>';
        }).join('');
        const caption = (i18n.filterLabels && i18n.filterLabels[name]) || name;
        return '<div class="lps-pa-selection" data-lps-selection="' + escapeHtml(name) + '" data-lps-section="' + section + '">' +
            '<label><span>' + escapeHtml(caption) + '</span><select class="lps-pa-values" multiple size="6">' + options + '</select></label>' +
            '<select class="lps-pa-mode">' + modeOptions(cap.modes) + '</select></div>';
    }

    function renderCapabilityWarnings() {
        const warnings = (state.capabilities && state.capabilities.warnings) || [];
        renderWarnings(el('lps-pa-capability-warnings'), warnings, 'capabilities');
    }

    function renderFilters() {
        productFilterGrid.querySelectorAll('.lps-pa-selection').forEach((node) => node.remove());
        movementFilterGrid.innerHTML = '';
        productFilterGrid.querySelectorAll('.lps-pa-text-selection').forEach((node) => {
            const cap = capability(node.dataset.lpsSelection);
            node.hidden = !cap || !cap.supported;
        });
        productSelections.forEach((name) => productFilterGrid.insertAdjacentHTML('beforeend', renderDictionaryFilter(name, 'product')));
        movementSelections.forEach((name) => movementFilterGrid.insertAdjacentHTML('beforeend', renderDictionaryFilter(name, 'movement')));
        root.querySelectorAll('.lps-pa-selection, .lps-pa-text-selection').forEach((container) => {
            const mode = container.querySelector('.lps-pa-mode');
            const values = container.querySelector('.lps-pa-values, textarea');
            const sync = () => { if (values) values.disabled = !mode || mode.value === 'ANY'; };
            if (mode) mode.addEventListener('change', sync);
            sync();
        });
        conditions?.refresh(state.capabilities);
    }

    function renderSnapshotContext() {
        const node = el('lps-pa-snapshot');
        const warehouses = (state.capabilities && state.capabilities.warehouses) || [];
        if (!node) return;
        node.innerHTML = warehouses.map((warehouse) =>
            '<div><strong>' + escapeHtml(warehouse.name || warehouse.id) + '</strong> · v' + escapeHtml(warehouse.analyticsSchemaVersion || '—') +
            '<br><small>' + escapeHtml(warehouse.asOf || warehouse.completedAt || warehouse.status || '') + '</small></div>'
        ).join('');
    }

    async function loadCapabilities(activity) {
        const requestId = ++state.capabilitiesRequestId;
        state.warehouseIds = selectedWarehouseIds();
        rememberWarehouses();
        if (!state.warehouseIds.length) {
            state.capabilities = null;
            setMessage(label('selectWarehouses', 'Select warehouses.'), 'warning');
            return;
        }
        setBusy(true, label('capabilitiesLoading', 'Loading supported filters...'), activity || 'capabilities');
        try {
            const data = await api('v4_capabilities', {
                sourceDatabase: state.sourceDatabase,
                warehouseIds: state.warehouseIds
            });
            if (requestId !== state.capabilitiesRequestId) return;
            state.capabilities = data;
            availabilityEditor.refresh();
            renderSnapshotContext();
            renderCapabilityWarnings();
            renderFilters();
            if (Number(data.analyticsSchemaVersion) < 4 || !data.compatibleGeneration) {
                setMessage(label('schemaV4Required', 'Analytics schema v4 is required.'), 'warning');
                return;
            }
            setMessage('', '');
            if (state.pendingScenario) {
                applyScenarioFields(state.pendingScenario);
                state.pendingScenario = null;
            }
        } catch (error) {
            if (requestId !== state.capabilitiesRequestId) return;
            state.capabilities = null;
            setMessage(errorMessage(error), 'error');
        } finally {
            if (requestId === state.capabilitiesRequestId) setBusy(false);
        }
    }

    function parseTextValues(text) {
        return Array.from(new Set(String(text || '').split(/[\r\n;,|]+/).map((value) => value.trim()).filter(Boolean)));
    }

    function collectSelection(container) {
        const mode = container.querySelector('.lps-pa-mode');
        const valuesNode = container.querySelector('.lps-pa-values');
        const textarea = container.querySelector('textarea');
        const selected = valuesNode
            ? Array.from(valuesNode.selectedOptions).map((option) => option.value)
            : parseTextValues(textarea ? textarea.value : '');
        return { mode: mode && selected.length ? mode.value : 'ANY', values: selected };
    }

    function collectFilters(section) {
        if (conditions) return conditions.read(section);
        const output = {};
        root.querySelectorAll('[data-lps-section="' + section + '"]').forEach((container) => {
            const name = container.dataset.lpsSelection;
            const cap = capability(name);
            if (!cap || !cap.supported) return;
            const selection = collectSelection(container);
            if (selection.mode !== 'ANY' && selection.values.length) output[name] = selection;
        });
        return output;
    }

    function availabilitySupported() {
        const feature = state.capabilities && state.capabilities.features && state.capabilities.features.availability;
        const daily = state.capabilities && state.capabilities.filters && state.capabilities.filters.dailyStockout;
        return Boolean(state.capabilities && state.capabilities.compatibleGeneration === true
            && Number(state.capabilities.analyticsSchemaVersion) >= 5 && daily && daily.supported === true
            && feature && feature.supported === true);
    }

    function availabilityCalculation(settings) {
        if (!settings || !settings.enabled) return null;
        const selected = new Set(state.warehouseIds.map(Number));
        const groups = globalWarehouseGroups.filter((group) => {
            const ids = Array.isArray(group.warehouseIds) ? group.warehouseIds.map(Number) : [];
            return ids.length && ids.every((id) => selected.has(id));
        }).map((group) => ({
            code: String(group.code || ''),
            name: String(group.name || group.code || ''),
            warehouseIds: group.warehouseIds.map(Number),
            availabilityMode: 'ANY_ELIGIBLE_MEMBER'
        }));
        return Object.assign({}, settings, {
            enabled: true,
            basis: 'PHYSICAL_END_OF_DAY',
            minimumStockEligibility: 'CURRENT_POLICY_GT_ZERO',
            presentation: 'WAREHOUSES_AND_GROUPS',
            warehouseGroupsRevision: String(config.warehouseGroupsRevision || ''),
            warehouseGroups: groups
        });
    }

    function calculationPayload(source) {
        const calculation = {
            abcBasis: source.abcBasis || 'GROSS_PROFIT',
            stockOnlyWarehouseIds: (source.stockOnlyWarehouseIds || []).map(Number).filter((id) => state.warehouseIds.includes(id)),
            oneOffSales: source.oneOffSales || 'AUTO',
            includeReturns: source.includeReturns !== false
        };
        const availability = availabilityCalculation(source.availability || availabilityEditor.read());
        if (availability) calculation.availability = availability;
        return calculation;
    }

    function requestFromSavedScenario(profile, scenario, cursor) {
        const productFilters = Object.assign({}, profile.productFilters || {});
        const movementFilters = Object.assign({}, profile.movementFilters || {});
        const calculation = profile.calculation || {};
        const sort = Array.isArray(profile.sort) && profile.sort[0] ? profile.sort : [{ field: 'grossProfit', direction: 'DESC' }];
        return {
            sourceDatabase: state.sourceDatabase,
            warehouseIds: state.warehouseIds,
            scenario: { id: Number(scenario.id), version: Number(scenario.version) },
            period: Object.assign({}, profile.period || {}),
            productFilters: productFilters,
            movementFilters: movementFilters,
            calculation: calculationPayload(calculation),
            page: { size: Number((profile.page || {}).size || 50), cursor: cursor || null },
            sort: sort.map((item) => Object.assign({}, item))
        };
    }

    function currentRequest(cursor) {
        const productFilters = collectFilters('product');
        const search = el('lps-pa-search').value.trim();
        const scenario = state.scenarios.find((item) => String(item.id) === scenarioSelect.value);
        if (scenario && state.activeScenarioProfile && !state.scenarioModified) {
            return requestFromSavedScenario(state.activeScenarioProfile, scenario, cursor);
        }
        if (search) productFilters.search = search;
        return {
            sourceDatabase: state.sourceDatabase,
            warehouseIds: state.warehouseIds,
            scenario: scenario ? { id: Number(scenario.id), version: Number(scenario.version) } : null,
            period: { from: el('lps-pa-period-from').value, to: el('lps-pa-period-to').value },
            productFilters: productFilters,
            movementFilters: collectFilters('movement'),
            calculation: calculationPayload({
                abcBasis: el('lps-pa-abc-basis').value,
                stockOnlyWarehouseIds: state.activeScenarioProfile?.calculation?.stockOnlyWarehouseIds || [],
                oneOffSales: el('lps-pa-one-off').value,
                includeReturns: el('lps-pa-include-returns').checked
            }),
            page: { size: Number(el('lps-pa-page-size').value || 50), cursor: cursor || null },
            sort: [{ field: el('lps-pa-sort-field').value, direction: el('lps-pa-sort-direction').value }]
        };
    }

    function exportReport(format, tab) {
        if (!state.capabilities || !state.capabilities.compatibleGeneration) {
            setMessage(label('schemaV4Required', 'Analytics schema v4 is required.'), 'warning');
            return;
        }
        const exportForm = document.createElement('form');
        exportForm.method = 'post';
        exportForm.action = config.exportUrl;
        exportForm.target = '_blank';
        exportForm.hidden = true;
        const request = currentRequest(null);
        if (state.reportPeriod) request.period = Object.assign({}, state.reportPeriod);
        if (state.response && state.response.context && state.response.context.transit) request.transitConfigurationRevision = state.response.context.transit.configurationRevision;
        const fields = {
            action: 'lps_product_analytics_export',
            _wpnonce: config.exportNonce,
            format: format,
            reportTab: tab,
            payloadJson: JSON.stringify(request)
        };
        Object.entries(fields).forEach(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value == null ? '' : String(value);
            exportForm.appendChild(input);
        });
        document.body.appendChild(exportForm);
        setMessage(label('exportPreparing', 'Preparing the complete report file...'), 'success');
        exportForm.submit();
        window.setTimeout(() => {
            exportForm.remove();
            setMessage('', '');
        }, 1500);
    }

    async function runQuery(cursor, fromHistory) {
        if (!state.capabilities || Number(state.capabilities.analyticsSchemaVersion) < 4 || !state.capabilities.compatibleGeneration) {
            setMessage(label('schemaV4Required', 'Analytics schema v4 is required.'), 'warning');
            return;
        }
        if (scenarioSelect.value && !state.activeScenarioProfile && !state.scenarioModified) {
            setMessage(label('capabilitiesLoading', 'Loading supported filters and dictionaries...'), 'warning');
            return;
        }
        setBusy(true, label('queryRunning', 'Building report...'), 'query');
        state.reportRequest = null;
        try {
            const request = currentRequest(cursor);
            if ((cursor || fromHistory) && state.reportPeriod) request.period = Object.assign({}, state.reportPeriod);
            if (cursor && state.response && state.response.context && state.response.context.transit) request.transitConfigurationRevision = state.response.context.transit.configurationRevision;
            const data = await api('v4_query', request);
            if (data.ok === false || (data.errors || []).length || !data.totals?.metrics) throw new Error(label('loadFailed'));
            state.response = data;
            state.reportRequest = JSON.parse(JSON.stringify(request));
            state.reportPeriod = data.resolvedPeriod || null;
            if (state.reportPeriod) {
                el('lps-pa-period-from').value = state.reportPeriod.from;
                el('lps-pa-period-to').value = state.reportPeriod.to;
            }
            state.rows = Array.isArray(data.rows) ? data.rows : [];
            state.currentCursor = cursor || null;
            state.nextCursor = data.nextCursor || null;
            if (!fromHistory && cursor == null) state.cursorHistory = [];
            renderQuery(data);
            renderProfitResult();
            setMessage('', '');
        } catch (error) {
            setMessage(errorMessage(error), 'error');
        } finally {
            setBusy(false);
        }
    }

    // Use backend totals for the complete selection, never page rows or averages of SKU ratios.
    function profitColumns() {
        return [
            ['productCount', label('productCount')], ['soldUnits', label('soldUnits')],
            ['salesRevenue', label('salesRevenue')], ['salesCogs', label('salesCogs')],
            ['averageInventoryValue', label('averageInventoryValue')], ['grossProfit', label('grossProfit')],
            ['gmroi', label('periodReturn')], ['grossMarginPercent', label('grossMarginPercent')]
        ];
    }

    function profitValues(data) {
        const m = data.totals.metrics;
        return profitColumns().map(([key]) => key === 'productCount' ? data.totals.productCount :
            (key === 'gmroi' && m[key] != null ? m[key] * 100 : m[key]));
    }

    function profitCells(values) {
        return values.map((value, i) => '<td>' + escapeHtml(i >= 2 && i <= 5 ? money(value) :
            number(value) + (i >= 6 && value != null ? '%' : '')) + '</td>').join('');
    }

    function renderProfitResult() {
        const node = el('lps-pa-profit-result');
        if (!node) return;
        node.innerHTML = '<table class="widefat striped"><thead><tr>' + profitColumns().map(([, caption]) =>
            '<th>' + escapeHtml(caption) + '</th>').join('') + '</tr></thead><tbody><tr>' +
            profitCells(profitValues(state.response)) + '</tr></tbody></table>';
    }

    function comparisonScope(request, data) {
        const filters = request.productFilters || {};
        const selectionText = selection => label(selection.mode === 'EXCLUDE' ? 'exclude' : 'include', selection.mode) + ': ' + (selection.values || []).join(', ');
        const names = [1, 2, 3, 4, 5, 6].map(level => filters['groupLevel' + level]).filter(Boolean).map(selectionText);
        (filters.groupBranches || []).forEach(branch => names.push(selectionText({mode:branch.mode, values:[branch.path.join(' → ')]})));
        const conditions = [];
        if (filters.currentSuppliers) conditions.push(label('supplier') + ': ' + selectionText(filters.currentSuppliers));
        Object.entries(request.movementFilters || {}).forEach(([key, selection]) => {
            if (selection?.values?.length) conditions.push((i18n.filterLabels?.[key] || key) + ': ' + selectionText(selection));
        });
        const oneOff = request.calculation?.oneOffSales || 'AUTO';
        conditions.push(el('lps-pa-one-off').querySelector('option[value="' + oneOff + '"]').textContent);
        const context = data.context || {};
        return [names.join(' / ') || label('allSelectedProducts'),
            (context.periodFrom || request.period.from) + ' — ' + (context.periodTo || request.period.to),
            (context.warehouses || []).map(w => w.name || w.id).join(', '), ...conditions].join(' | ');
    }

    function addComparison() {
        if (state.busy || !state.reportRequest || state.comparison.length >= 50) return;
        const request = state.reportRequest, data = state.response;
        const name = el('lps-pa-compare-name').value.trim();
        state.comparison.push({ name, scope: comparisonScope(request, data), values: profitValues(data),
            parameters: JSON.stringify({ request, context: data.context, warnings: data.warnings }) });
        renderComparison();
    }

    function renderComparison() {
        const node = el('lps-pa-comparison-table');
        if (!node) return;
        node.innerHTML = '<thead><tr><th>' + escapeHtml(label('comparisonSelection')) + '</th>' +
            profitColumns().map(([, caption]) => '<th>' + escapeHtml(caption) + '</th>').join('') + '<th></th></tr></thead><tbody>' +
            state.comparison.map((row, i) => '<tr><td><strong>' + escapeHtml(row.name) + '</strong><div>' + escapeHtml(row.scope) +
            '</div><details><summary>' + escapeHtml(label('technicalDetails')) + '</summary><pre>' + escapeHtml(row.parameters) +
            '</pre></details></td>' + profitCells(row.values) + '<td><button type="button" class="button" data-profit-remove="' + i + '">' +
            escapeHtml(label('removeComparison')) + '</button></td></tr>').join('') + '</tbody>';
        el('lps-pa-compare-export').disabled = !state.comparison.length;
        el('lps-pa-compare-add').disabled = state.busy || !state.reportRequest || state.comparison.length >= 50;
    }

    function exportComparison() {
        if (!state.comparison.length) return;
        const csvCell = value => {
            // Keep text labels from becoming Excel formulas; numeric cells stay numeric.
            let text = value == null ? '' : String(value);
            if (typeof value === 'string' && /^[\s]*[=+@-]/.test(text)) text = "'" + text;
            return '"' + text.replace(/"/g, '""') + '"';
        };
        const rows = [[label('comparisonSelection'), label('comparisonScope'), ...profitColumns().map(([, caption]) => caption), label('technicalDetails')],
            ...state.comparison.map(row => [row.name, row.scope, ...row.values, row.parameters])];
        const blob = new Blob(['\uFEFF' + rows.map(row => row.map(csvCell).join(';')).join('\r\n')], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob), link = document.createElement('a');
        link.href = url; link.download = 'profitability-comparison.csv'; link.click();
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    function metricCards(metrics, totals) {
        const cards = [
            [label('productCount', 'Products found'), number(totals.productCount), ''],
            [label('availableQuantity', 'Available quantity'), number(metrics.availableQuantity), ''],
            [label('inventoryValue', 'Capital in stock'), money(metrics.inventoryValue), 'is-capital'],
            [label('soldUnits', 'Sold units'), number(metrics.soldUnits), ''],
            [label('salesRevenue', 'Sales revenue'), money(metrics.salesRevenue), ''],
            [label('grossProfit', 'Gross profit'), money(metrics.grossProfit), 'is-profit'],
            [label('averageInventoryValue', 'Average inventory value'), money(metrics.averageInventoryValue), 'is-capital'],
            [label('turns', 'Inventory turns'), number(metrics.inventoryTurns), '', ''],
            [label('gmroi', 'GMROI'), number(metrics.gmroi), '', label('gmroiHelp', '')],
            [label('coverage', 'Stock coverage, days'), number(metrics.coverageDays), '', label('coverageHelp', '')]
        ];
        return cards.map((card) => '<article class="lps-pa-card ' + card[2] + '"><span>' + metricCaption(card[0], card[3]) + '</span><strong>' + escapeHtml(card[1]) + '</strong></article>').join('');
    }

    function renderWarnings(node, warnings, kind) {
        if (!node) return;
        const items = Array.isArray(warnings) ? warnings.filter(Boolean) : [];
        node.hidden = !items.length;
        node.innerHTML = items.map((warning) => {
            const code = warning.code || '';
            const message = warning.message || warning.reason || '';
            return '<div class="notice notice-warning inline"><p><strong>' + escapeHtml(code) + '</strong>' + (message ? ': ' + escapeHtml(message) : '') + '</p></div>';
        }).join('');
        node.dataset.warningKind = kind || '';
    }

    function transitHtml(transit) {
        if (!transit) return '<span class="lps-pa-state is-unknown">' + escapeHtml(label('unknownValue', 'Not confirmed')) + '</span>';
        const captions = i18n.transitLabels || {};
        if (transit.calculationVersion === 3) {
            const status = transit.networkPlanningStatus || transit.status || 'INCOMPLETE_TRANSIT_DATA';
            const confirmed = transit.networkPlanningReady === true && transit.availableForNetworkPlanningQuantity != null;
            const neutral = transit.enabled === false && status === 'DISABLED';
            const amount = confirmed || neutral ? '<strong>' + number(transit.availableForNetworkPlanningQuantity || 0) + '</strong>' : '';
            return '<span class="lps-pa-state ' + (confirmed ? 'is-good' : (neutral ? 'is-neutral' : 'is-warning')) + '">' + escapeHtml(captions[status] || status) + '</span>' + amount;
        }
        const ready = transit.calculationVersion == null && transit.ready === true;
        const confirmed = ready && transit.status === 'CONFIRMED_SUPPLIER_ORIGIN' && transit.supplierOriginConfirmed === true && transit.availableForPlanningQuantity != null;
        const neutral = ready && transit.status === 'NO_IN_TRANSIT_STOCK' && transit.availableForPlanningQuantity != null;
        const css = confirmed ? 'is-good' : (neutral ? 'is-neutral' : 'is-warning');
        const amount = confirmed || neutral ? '<strong>' + number(transit.availableForPlanningQuantity || 0) + '</strong>' : '';
        return '<span class="lps-pa-state ' + css + '">' + escapeHtml(captions[transit.status] || transit.status || label('unknownValue', 'Not confirmed')) + '</span>' + amount;
    }

    function transitSourcesHtml(transit) {
        if (!transit) return '';
        const sources = Array.isArray(transit.sources) ? transit.sources : [transit];
        const consistency = transit.networkSnapshotConsistency || null;
        return (consistency ? '<p><strong>' + escapeHtml(label('networkConsistency', 'Combined network snapshot')) + ':</strong> ' + escapeHtml((i18n.transitLabels || {})[consistency.status] || consistency.status || '—') + '</p>' +
            '<p><strong>' + escapeHtml(label('networkRecommendation', 'Backend recommendation')) + ':</strong> ' + escapeHtml(consistency.recommendation || '—') + '</p>' : '') +
            sources.map((source) => '<section><h4>' + escapeHtml(source.warehouseId == null ? '—' : source.warehouseId) + ' · ' + escapeHtml(source.warehouseName || '') + '</h4>' +
            '<p><span class="lps-pa-state ' + (source.availableForNetworkPlanningQuantity != null ? 'is-good' : 'is-warning') + '">' + escapeHtml((i18n.transitLabels || {})[source.status] || source.status || label('unknownValue', 'Not confirmed')) + '</span>' +
            '<strong>' + (source.availableForNetworkPlanningQuantity == null ? escapeHtml(label('unknownValue', 'Not confirmed')) : number(source.availableForNetworkPlanningQuantity)) + '</strong> · ' + escapeHtml(source.asOf || '') + ' · ' + escapeHtml(source.completedAt || '') + '</p>' +
            '<p>' + escapeHtml(label('physicalQuantity', 'Physical')) + ': ' + number(source.physicalQuantity) + ' · ' + escapeHtml(label('reservedQuantity', 'Reserved')) + ': ' + number(source.reservedQuantity) + ' · ' + escapeHtml(label('availableQuantity', 'Available')) + ': ' + number(source.availableQuantity) + '</p>' +
            '<p>' + escapeHtml(label('supplierTransitStock', 'Stock in transit from supplier')) + ': <strong>' + (source.supplierInTransitAvailableQuantity == null ? escapeHtml(label('unknownValue', 'Not confirmed')) : number(source.supplierInTransitAvailableQuantity)) + '</strong> · ' + escapeHtml((i18n.transitLabels || {})[source.supplierOriginStatus] || source.supplierOriginStatus || '') + '</p>' +
            '<ul>' + (source.suppliers || []).map((supplier) => '<li>' + escapeHtml(supplier.name || supplier.code || '') + '</li>').join('') + '</ul>' +
            '<details><summary>' + escapeHtml(label('technicalDetails', 'Technical details')) + '</summary><pre>' + escapeHtml(JSON.stringify(source, null, 2)) + '</pre></details></section>').join('') +
            '<ul>' + (transit.warnings || []).map((warning) => '<li>' + escapeHtml(typeof warning === 'string' ? warning : (warning.message || warning.code || '')) + '</li>').join('') + '</ul>';
    }

    function networkHtml(policy) {
        if (!policy || policy.orderAllowed == null) return '<span class="lps-pa-state is-unknown">' + escapeHtml(label('unknownValue', 'Not confirmed')) + '</span>';
        if (policy.orderAllowed === false) return '<span class="lps-pa-state is-danger">' + escapeHtml(label('blocked', 'Ordering is blocked')) + '</span>';
        return '<span class="lps-pa-state is-good">' + escapeHtml(label('allowed', 'Ordering is allowed')) + '</span>';
    }

    function productHeaders() {
        return [label('abcClass', 'ABC'), label('sku', 'SKU') + ' / ' + label('gtin', 'GTIN'), label('product', 'Product'),
            label('physicalQuantity', 'Physical'), label('reservedQuantity', 'Reserved'), label('availableQuantity', 'Available'),
            label('inventoryValue', 'Capital'), label('networkPolicy', 'Network policy'), label('transitStock', 'Stock in transit'),
            ...(availabilitySupported() ? [label('stockoutDays', 'Days without stock'), label('stockoutPercent', 'Days without stock, %')] : []), label('details', 'Details')];
    }

    function movementHeaders() {
        const headers = [label('abcClass', 'ABC'), label('sku', 'SKU'), label('product', 'Product'), label('soldUnits', 'Sold units'),
            label('regularSales', 'Regular sales'), label('oneOffSales', 'One-off sales'), label('returns', 'Returns'),
            label('salesRevenue', 'Revenue'), label('salesCogs', 'Cost'), label('grossProfit', 'Gross profit'),
            label('grossMarginPercent', 'Margin, %'), label('turns', 'Turns'),
            { caption: label('gmroi', 'GMROI'), help: label('gmroiHelp', '') },
            { caption: label('coverage', 'Stock coverage, days'), help: label('coverageHelp', '') }];
        if (availabilitySupported()) {
            headers.push(
                { caption: label('stockoutDays', 'Days without stock'), help: label('stockoutHelp', '') },
                { caption: label('stockoutPercent', 'Days without stock, %'), help: label('stockoutHelp', '') }
            );
        }
        headers.push(label('details', 'Details'));
        return headers;
    }

    function productRow(row, index) {
        const metrics = row.metrics || {};
        const dimensions = row.dimensions || {};
        const suppliers = Array.isArray(dimensions.currentSuppliers) ? dimensions.currentSuppliers.join(', ') : '';
        return '<tr>' +
            '<td><strong>' + escapeHtml(row.abcClass || '—') + '</strong></td>' +
            '<td><code>' + escapeHtml(row.sku || '') + '</code><br><small>' + escapeHtml(dimensions.primaryBarcode || '—') + '</small></td>' +
            '<td><strong>' + escapeHtml(row.productName || '') + '</strong>' + (suppliers ? '<br><small>' + escapeHtml(label('supplier', 'Supplier')) + ': ' + escapeHtml(suppliers) + '</small>' : '') + '</td>' +
            '<td class="num">' + number(metrics.physicalQuantity) + '</td><td class="num">' + number(metrics.reservedQuantity) + '</td><td class="num">' + number(metrics.availableQuantity) + '</td>' +
            '<td class="num">' + money(metrics.inventoryValue) + '</td><td>' + networkHtml(row.networkOrderPolicy) + '</td><td>' + transitHtml(row.inTransitStock) + '</td>' +
            availabilityCellsHtml(row.availability) +
            '<td><button type="button" class="button button-small" data-lps-pa-detail-index="' + index + '">' + escapeHtml(label('details', 'Details')) + '</button></td></tr>';
    }

    function movementRow(row, index) {
        const metrics = row.metrics || {};
        const availabilityCells = availabilityCellsHtml(row.availability);
        return '<tr><td><strong>' + escapeHtml(row.abcClass || '—') + '</strong></td><td><code>' + escapeHtml(row.sku || '') + '</code></td><td>' + escapeHtml(row.productName || '') + '</td>' +
            '<td class="num">' + number(metrics.soldUnits) + '</td><td class="num">' + number(metrics.regularSoldUnits) + '</td><td class="num">' + number(metrics.oneOffSoldUnits) + '</td><td class="num">' + number(metrics.returnQuantity) + '</td>' +
            '<td class="num">' + money(metrics.salesRevenue) + '</td><td class="num">' + money(metrics.salesCogs) + '</td><td class="num">' + money(metrics.grossProfit) + '</td>' +
            '<td class="num">' + number(metrics.grossMarginPercent) + '</td><td class="num">' + number(metrics.inventoryTurns) + '</td><td class="num">' + number(metrics.gmroi) + '</td><td class="num">' + number(metrics.coverageDays) + '</td>' +
            availabilityCells +
            '<td><button type="button" class="button button-small" data-lps-pa-detail-index="' + index + '">' + escapeHtml(label('details', 'Details')) + '</button></td></tr>';
    }

    function renderTable(tableId, headId, rowsHtml, headers) {
        const head = el(headId);
        const table = el(tableId);
        if (!head || !table) return;
        head.innerHTML = headers.map((header) => {
            const caption = typeof header === 'object' ? header.caption : header;
            const help = typeof header === 'object' ? header.help : '';
            return '<th>' + metricCaption(caption, help) + '</th>';
        }).join('');
        table.querySelector('tbody').innerHTML = rowsHtml || '<tr><td colspan="' + headers.length + '">' + escapeHtml(label('noProducts', 'No products match the selected filters.')) + '</td></tr>';
    }

    function renderPagination(node) {
        if (!node) return;
        node.innerHTML = '<button type="button" class="button" data-lps-page="previous"' + (state.cursorHistory.length ? '' : ' disabled') + '>' + escapeHtml(label('previousPage', 'Previous page')) + '</button>' +
            '<span>' + escapeHtml(label('page', 'Page')) + ' ' + (state.cursorHistory.length + 1) + '</span>' +
            '<button type="button" class="button" data-lps-page="next"' + (state.nextCursor ? '' : ' disabled') + '>' + escapeHtml(label('nextPage', 'Next page')) + '</button>';
    }

    function renderQuery(data) {
        const totals = data.totals || {};
        renderReportScenario(data.scenarioContext || null);
        el('lps-pa-summary').innerHTML = metricCards(totals.metrics || {}, totals);
        renderWarnings(el('lps-pa-query-warnings'), data.warnings || [], 'query');
        const countText = label('productCount', 'Products found') + ': ' + number(totals.productCount || 0) + ' · ' + label('warehouseRows', 'Warehouse rows') + ': ' + number(totals.warehouseRowCount || 0);
        el('lps-pa-table-meta').textContent = countText;
        el('lps-pa-movements-meta').textContent = countText;
        renderTable('lps-pa-products', 'lps-pa-products-head', state.rows.map(productRow).join(''), productHeaders());
        renderTable('lps-pa-movements', 'lps-pa-movements-head', state.rows.map(movementRow).join(''), movementHeaders());
        renderPagination(el('lps-pa-pagination'));
        renderPagination(el('lps-pa-movements-pagination'));
        root.querySelectorAll('[data-lps-pa-detail-index]').forEach((button) => button.addEventListener('click', () => openDetail(Number(button.dataset.lpsPaDetailIndex))));
    }

    function renderReportScenario(context) {
        const node = el('lps-pa-scenario-status');
        if (!node) return;
        node.classList.remove('is-modified');
        if (!context) {
            node.textContent = label('temporaryReport', 'The report uses temporary filters without a saved scenario.');
            return;
        }
        const name = context.scenarioName || ('#' + Number(context.scenarioId || 0));
        const version = Number(context.scenarioVersion || 0);
        const prefix = label('reportScenario', 'Report scenario') + ': ' + name + ' · ' + label('version', 'Version') + ' ' + version;
        if (context.applicationMode === 'MODIFIED') {
            node.textContent = prefix + ' · ' + label('reportScenarioModified', 'temporary changes were applied');
            node.classList.add('is-modified');
            return;
        }
        if (context.applicationMode === 'LEGACY_CONVERTED') {
            node.textContent = prefix + ' · ' + label('reportScenarioLegacy', 'converted to analytics schema v4');
            node.classList.add('is-modified');
            return;
        }
        node.textContent = prefix;
    }

    function policyDescription(policy) {
        if (!policy) return label('unknownValue', 'Not confirmed');
        const modes = {
            DO_NOT_ORDER: label('doNotOrder', 'Do not order for this warehouse'),
            FORECAST_ONLY: label('forecastOnly', 'Order by forecast only'),
            FORECAST_PLUS_MINIMUM_STOCK: label('forecastPlusMinimum', 'Forecast plus minimum reserve'),
            UNKNOWN: label('unknownValue', 'Not confirmed')
        };
        let description = modes[policy.replenishmentMode] || policy.replenishmentMode || label('unknownValue', 'Not confirmed');
        if (policy.maximumStockLimited === true) description += ' · ' + label('maximumLimit', 'Maximum future stock') + ': ' + number(policy.maximumStockLimit);
        if (policy.maximumStockLimited === false) description += ' · ' + label('unlimitedMaximum', 'No maximum stock limit');
        if (policy.validationState && policy.validationState !== 'VALID') description += ' · ' + policy.validationState;
        return description;
    }

    function metricDetails(metrics) {
        const items = [
            ['physicalQuantity', label('physicalQuantity', 'Physical quantity'), false], ['reservedQuantity', label('reservedQuantity', 'Reserved quantity'), false],
            ['availableQuantity', label('availableQuantity', 'Available quantity'), false], ['inventoryValue', label('inventoryValue', 'Capital in stock'), true],
            ['soldUnits', label('soldUnits', 'Sold units'), false], ['salesRevenue', label('salesRevenue', 'Sales revenue'), true],
            ['salesCogs', label('salesCogs', 'Cost of sales'), true], ['grossProfit', label('grossProfit', 'Gross profit'), true],
            ['regularSoldUnits', label('regularSales', 'Regular sales'), false], ['oneOffSoldUnits', label('oneOffSales', 'One-off sales'), false],
            ['returnQuantity', label('returns', 'Returns'), false], ['averageInventoryValue', label('averageInventoryValue', 'Average inventory value'), true],
            ['inventoryTurns', label('turns', 'Inventory turns'), false, ''],
            ['gmroi', label('gmroi', 'GMROI'), false, label('gmroiHelp', '')],
            ['grossMarginPercent', label('grossMarginPercent', 'Gross margin, %'), false, ''],
            ['coverageDays', label('coverage', 'Stock coverage, days'), false, label('coverageHelp', '')]
        ];
        return '<dl class="lps-pa-detail-metrics">' + items.map((item) => '<div><dt>' + metricCaption(item[1], item[3]) + '</dt><dd>' + escapeHtml(item[2] ? money(metrics[item[0]]) : number(metrics[item[0]])) + '</dd></div>').join('') + '</dl>';
    }

    function availabilityDisplay(availability, field, percent) {
        if (!availability || !availability.status) return '—';
        if (availability.status === 'NOT_APPLICABLE') return label('notApplicable', 'Not applicable');
        if (availability.status !== 'MEASURED' || availability[field] == null) return statusLabel(availability.status);
        return number(availability[field]) + (percent ? '%' : '');
    }

    function availabilityWarnings(availability) {
        return (availability && availability.warnings || []).map((warning) => statusLabel(typeof warning === 'string' ? warning : warning.code)).join('; ');
    }

    function availabilityCellsHtml(availability) {
        if (!availabilitySupported()) return '';
        return '<td class="num">' + escapeHtml(availabilityDisplay(availability, 'stockoutDays', false)) + '</td><td class="num">' +
            escapeHtml(availabilityDisplay(availability, 'stockoutPercent', true)) + '</td>';
    }

    function groupAvailabilitySection(row) {
        if (!availabilitySupported()) return '';
        const groups = Array.isArray(row.warehouseGroupBreakdown) ? row.warehouseGroupBreakdown : [];
        if (!groups.length) return '';
        return '<section><h3>' + escapeHtml(label('groupAvailability', 'Availability by combined warehouse')) + '</h3><div class="lps-pa-table-scroll"><table class="widefat striped"><thead><tr>' +
            '<th>' + escapeHtml(label('warehouseGroups', 'Combined warehouse')) + '</th>' +
            '<th>' + escapeHtml(label('warehouses', 'Warehouses')) + '</th>' +
            '<th>' + metricCaption(label('stockoutDays', 'Days without stock'), label('stockoutHelp', '')) + '</th>' +
            '<th>' + metricCaption(label('stockoutPercent', 'Days without stock, %'), label('stockoutHelp', '')) + '</th>' +
            '</tr></thead><tbody>' + groups.map((item) => {
                const availability = item.availability || {};
                return '<tr><td><strong>' + escapeHtml(item.name || item.code || '—') + '</strong><p class="description">' + escapeHtml(availabilityWarnings(availability)) + '</p></td><td>' + escapeHtml((item.warehouseIds || []).join(', ')) + '</td>' +
                    '<td class="num">' + escapeHtml(availabilityDisplay(availability, 'stockoutDays', false)) + '</td>' +
                    '<td class="num">' + escapeHtml(availabilityDisplay(availability, 'stockoutPercent', true)) + '</td></tr>';
            }).join('') + '</tbody></table></div></section>';
    }

    function openDetail(index) {
        const row = state.rows[index];
        if (!row) return;
        const dimensions = row.dimensions || {};
        const groups = [1, 2, 3, 4, 5, 6].map((level) => dimensions['groupLevel' + level + 'Name']).filter(Boolean);
        const breakdown = Array.isArray(row.warehouseBreakdown) ? row.warehouseBreakdown : [];
        const transit = row.inTransitStock || null;
        const availabilityHeaders = availabilitySupported()
            ? '<th>' + metricCaption(label('stockoutDays', 'Days without stock'), label('stockoutHelp', '')) + '</th><th>' + metricCaption(label('stockoutPercent', 'Days without stock, %'), label('stockoutHelp', '')) + '</th>'
            : '';
        const content = '<header class="lps-pa-detail-header"><div><h2 id="lps-pa-detail-title">' + escapeHtml(row.sku) + ' · ' + escapeHtml(row.productName) + '</h2><p>' + escapeHtml(label('abcClass', 'ABC class')) + ': <strong>' + escapeHtml(row.abcClass || '—') + '</strong></p></div></header>' +
            '<section><h3>' + escapeHtml(label('currentState', 'Current state')) + '</h3>' + metricDetails(row.metrics || {}) + '</section>' +
            '<section><h3>' + escapeHtml(label('product', 'Product')) + '</h3><dl class="lps-pa-detail-list">' +
            '<div><dt>' + escapeHtml(label('gtin', 'Primary GTIN')) + '</dt><dd>' + escapeHtml(dimensions.primaryBarcode || '—') + '</dd></div>' +
            '<div><dt>' + escapeHtml((i18n.filterLabels && i18n.filterLabels.groups) || 'Groups') + '</dt><dd>' + escapeHtml(groups.join(' → ') || '—') + '</dd></div>' +
            '<div><dt>' + escapeHtml((i18n.filterLabels && i18n.filterLabels.departments) || 'Department') + '</dt><dd>' + escapeHtml(dimensions.departmentName || '—') + '</dd></div>' +
            '<div><dt>' + escapeHtml((i18n.filterLabels && i18n.filterLabels.productTypes) || 'Product type') + '</dt><dd>' + escapeHtml(dimensions.productTypeName || '—') + '</dd></div>' +
            '<div><dt>' + escapeHtml(label('supplier', 'Current supplier')) + '</dt><dd>' + escapeHtml((dimensions.currentSuppliers || []).join(', ') || '—') + '</dd></div>' +
            '<div><dt>' + escapeHtml(label('minimumOrderAndPackage', 'Minimum order quantity / package quantity')) + '</dt><dd>' + escapeHtml(number(dimensions.minimumOrderQuantity)) + ' / ' + escapeHtml(number(dimensions.packageQuantity)) + '</dd></div></dl></section>' +
            '<section><h3>' + escapeHtml(label('warehouses', 'Warehouses')) + '</h3><div class="lps-pa-table-scroll"><table class="widefat striped"><thead><tr><th>' + escapeHtml(label('warehouse', 'Warehouse')) + '</th><th>' + escapeHtml(label('supplier', 'Supplier')) + '</th><th>' + escapeHtml(label('availableQuantity', 'Available')) + '</th><th>' + escapeHtml(label('minimumAndMaximumStock', 'Minimum / maximum stock')) + '</th><th>' + escapeHtml(label('localOrderPolicy', 'Order policy')) + '</th>' + availabilityHeaders + '</tr></thead><tbody>' +
            breakdown.map((item) => {
                const availability = item.availability || {};
                const availabilityCells = availabilitySupported()
                    ? '<td class="num">' + escapeHtml(availabilityDisplay(availability, 'stockoutDays', false)) + '</td><td class="num">' + escapeHtml(availabilityDisplay(availability, 'stockoutPercent', true)) + '</td>'
                    : '';
                return '<tr><td>' + escapeHtml(item.warehouseName || item.warehouseId) + '<p class="description">' + escapeHtml(availabilityWarnings(availability)) + '</p></td><td>' + escapeHtml(item.currentSupplier || '—') + '</td><td class="num">' + number((item.metrics || {}).availableQuantity) + '</td><td>' + number((item.orderPolicy || {}).minimumStock) + ' / ' + number((item.orderPolicy || {}).maximumStock) + '</td><td>' + escapeHtml(policyDescription(item.orderPolicy)) + '</td>' + availabilityCells + '</tr>';
            }).join('') +
            '</tbody></table></div></section>' +
            groupAvailabilitySection(row) +
            '<section><h3>' + escapeHtml(label('networkPolicy', 'Network order policy')) + '</h3><p>' + networkHtml(row.networkOrderPolicy) + '</p>' + (row.networkOrderPolicy && row.networkOrderPolicy.policy ? '<p>' + escapeHtml(policyDescription(row.networkOrderPolicy.policy)) + '</p>' : '') + '</section>' +
            '<section><h3>' + escapeHtml(label('transportWarehouseStock', 'Stock at transport warehouses')) + '</h3><p>' + transitHtml(transit) + '</p>' +
            (transit ? '<p>' + escapeHtml(label('supplierTransitStock', 'Stock in transit from supplier')) + ': <strong>' + (transit.supplierInTransitAvailableQuantity == null ? escapeHtml(label('unknownValue', 'Not confirmed')) : number(transit.supplierInTransitAvailableQuantity)) + '</strong></p>' : '') +
            transitSourcesHtml(transit) + '</section>';
        el('lps-pa-detail-content').innerHTML = content;
        el('lps-pa-detail').hidden = false;
        document.body.classList.add('lps-pa-detail-open');
    }

    function closeDetail() {
        el('lps-pa-detail').hidden = true;
        document.body.classList.remove('lps-pa-detail-open');
    }

    function switchTab(tab) {
        state.activeTab = tab === 'movements' ? 'movements' : 'products';
        root.querySelectorAll('[data-lps-pa-tab]').forEach((button) => button.classList.toggle('nav-tab-active', button.dataset.lpsPaTab === state.activeTab));
        root.querySelectorAll('[data-lps-pa-panel]').forEach((panel) => { panel.hidden = panel.dataset.lpsPaPanel !== state.activeTab; });
    }

    function resetSelections(preserveScenario) {
        conditions?.clear();
        state.reportPeriod = null;
        el('lps-pa-search').value = '';
        root.querySelectorAll('.lps-pa-mode').forEach((node) => { node.value = 'ANY'; node.dispatchEvent(new Event('change')); });
        root.querySelectorAll('.lps-pa-values').forEach((node) => Array.from(node.options).forEach((option) => { option.selected = false; }));
        root.querySelectorAll('.lps-pa-text-selection textarea').forEach((node) => { node.value = ''; });
        el('lps-pa-abc-basis').value = 'GROSS_PROFIT';
        el('lps-pa-one-off').value = 'AUTO';
        el('lps-pa-include-returns').checked = true;
        availabilityEditor.apply(null);
        el('lps-pa-sort-field').value = 'grossProfit';
        el('lps-pa-sort-direction').value = 'DESC';
        el('lps-pa-page-size').value = '50';
        if (!preserveScenario) {
            scenarioSelect.value = '';
            updateMonthlyReportLink();
            state.pendingScenario = null;
            state.activeScenarioProfile = null;
            state.scenarioModified = false;
        }
        el('lps-pa-scenario-status').textContent = '';
        el('lps-pa-scenario-status').classList.remove('is-modified');
    }

    function setSelection(section, name, selection) {
        if (!selection || typeof selection !== 'object') return;
        const container = root.querySelector('[data-lps-section="' + section + '"][data-lps-selection="' + name + '"]');
        if (!container) return;
        const mode = container.querySelector('.lps-pa-mode');
        if (mode) mode.value = ['INCLUDE', 'EXCLUDE'].includes(selection.mode) ? selection.mode : 'ANY';
        const values = Array.isArray(selection.values) ? selection.values.map(String) : [];
        const select = container.querySelector('.lps-pa-values');
        const textarea = container.querySelector('textarea');
        if (select) {
            const existing = new Set(Array.from(select.options).map((option) => option.value));
            values.forEach((value) => {
                if (existing.has(value)) return;
                const option = new Option(value + ' · ' + label('scenarioSavedUnavailableValue', 'Saved value is not available in the current snapshot'), value);
                option.dataset.unavailable = 'true';
                select.appendChild(option);
            });
            Array.from(select.options).forEach((option) => { option.selected = values.includes(option.value); });
        }
        if (textarea) textarea.value = values.join('\n');
        if (mode) mode.dispatchEvent(new Event('change'));
    }

    function normalizeScenarioProfile(scenario) {
        const profile = scenario && scenario.profile ? scenario.profile : {};
        if (Number(scenario && scenario.schemaVersion || profile.schemaVersion) >= 4) return profile;
        const products = profile.products || {};
        const movements = profile.movements || {};
        const productFilters = {};
        if (products.search) productFilters.search = products.search;
        if (products.supplierMode && products.supplierMode !== 'ANY' && Array.isArray(products.supplierValues)) {
            productFilters.currentSuppliers = { mode: products.supplierMode, values: products.supplierValues };
        }
        const movementFilters = {};
        ['operationKind', 'movementClass', 'demandMode', 'documentType', 'stockDirection', 'paymentTerms', 'customerSegment', 'counterparty'].forEach((legacyKey) => {
            if (!movements[legacyKey]) return;
            const v4Names = { operationKind: 'operationKinds', movementClass: 'movementClasses', demandMode: 'demandModes', documentType: 'documentTypes', stockDirection: 'stockDirections', paymentTerms: 'paymentTerms', customerSegment: 'customerSegments', counterparty: 'counterparties' };
            movementFilters[v4Names[legacyKey]] = { mode: 'INCLUDE', values: [movements[legacyKey]] };
        });
        return {
            schemaVersion: 4,
            context: profile.context || {},
            period: { from: movements.documentDateFrom || el('lps-pa-period-from').value, to: movements.documentDateTo || el('lps-pa-period-to').value },
            productFilters: productFilters,
            movementFilters: movementFilters,
            calculation: { abcBasis: 'GROSS_PROFIT', includeReturns: true },
            page: { size: Number(products.perPage || 50) },
            sort: [{ field: 'grossProfit', direction: products.direction === 'ASC' ? 'ASC' : 'DESC' }],
            presentation: profile.presentation || { activeTab: 'products' }
        };
    }

    function applyScenarioFields(profile) {
        state.applyingScenario = true;
        resetSelections(true);
        const productFilters = profile.productFilters || {};
        const movementFilters = profile.movementFilters || {};
        el('lps-pa-search').value = productFilters.search || '';
        Object.entries(productFilters).forEach((entry) => { if (entry[0] !== 'search') setSelection('product', entry[0], entry[1]); });
        Object.entries(movementFilters).forEach((entry) => setSelection('movement', entry[0], entry[1]));
        conditions?.apply(productFilters, movementFilters);
        if (profile.period) {
            if (profile.period.mode === 'ROLLING_DAYS' && state.serverDate) {
                const start = new Date(state.serverDate + 'T00:00:00Z');
                start.setUTCDate(start.getUTCDate() - Number(profile.period.days) + 1);
                el('lps-pa-period-from').value = start.toISOString().slice(0, 10);
                el('lps-pa-period-to').value = state.serverDate;
            }
            if (profile.period.from) el('lps-pa-period-from').value = profile.period.from;
            if (profile.period.to) el('lps-pa-period-to').value = profile.period.to;
        }
        if (profile.calculation) {
            availabilityEditor.apply(profile.calculation.availability);
            if (['REVENUE', 'GROSS_PROFIT', 'SOLD_UNITS'].includes(profile.calculation.abcBasis)) el('lps-pa-abc-basis').value = profile.calculation.abcBasis;
            el('lps-pa-one-off').value = profile.calculation.oneOffSales || 'AUTO';
            el('lps-pa-include-returns').checked = profile.calculation.includeReturns !== false;
        }
        if (profile.page && profile.page.size) el('lps-pa-page-size').value = String(profile.page.size);
        if (Array.isArray(profile.sort) && profile.sort[0]) {
            el('lps-pa-sort-field').value = profile.sort[0].field || 'grossProfit';
            el('lps-pa-sort-direction').value = profile.sort[0].direction === 'ASC' ? 'ASC' : 'DESC';
        }
        switchTab(profile.presentation && profile.presentation.activeTab);
        state.activeScenarioProfile = JSON.parse(JSON.stringify(profile));
        state.scenarioModified = false;
        el('lps-pa-scenario-status').textContent = label('scenarioApplied', 'The analytics scenario has been applied.');
        el('lps-pa-scenario-status').classList.remove('is-modified');
        state.applyingScenario = false;
    }

    function markScenarioModified() {
        if (!state.applyingScenario) state.reportPeriod = null;
        if (state.applyingScenario || !scenarioSelect.value) return;
        state.scenarioModified = true;
        const node = el('lps-pa-scenario-status');
        node.textContent = label('scenarioModified', 'Temporary changes are applied. The saved scenario has not been changed.');
        node.classList.add('is-modified');
    }

    function updateMonthlyReportLink() {
        const link = el('lps-pa-monthly-report');
        if (!link) return;
        const url = new URL(link.href);
        if (scenarioSelect.value) url.searchParams.set('scenarioId', scenarioSelect.value);
        else url.searchParams.delete('scenarioId');
        link.href = url.href;
    }

    async function applyScenario() {
        updateMonthlyReportLink();
        const scenario = state.scenarios.find((item) => String(item.id) === scenarioSelect.value);
        if (!scenario) { resetSelections(); return; }
        const profile = normalizeScenarioProfile(scenario);
        state.activeScenarioProfile = null;
        state.scenarioModified = false;
        el('lps-pa-scenario-status').textContent = label('capabilitiesLoading', 'Loading supported filters and dictionaries...') + ' ' + scenario.name;
        const context = profile.context || {};
        if (context.sourceDatabase) state.sourceDatabase = context.sourceDatabase;
        const available = Array.from(warehouseSelect.options).map((option) => Number(option.value));
        const requested = (context.warehouseIds || []).map(Number).filter((value) => available.includes(value));
        if (!requested.length) {
            setMessage(label('scenarioUnavailable', 'The scenario warehouses are not available.'), 'warning');
            return;
        }
        Array.from(warehouseSelect.options).forEach((option) => { option.selected = requested.includes(Number(option.value)); });
        state.pendingScenario = profile;
        await loadCapabilities('scenario');
    }

    warehouseSelect.addEventListener('change', () => { markScenarioModified(); state.pendingScenario = null; loadCapabilities(); });
    el('lps-pa-compare-add')?.addEventListener('click', addComparison);
    el('lps-pa-compare-export')?.addEventListener('click', exportComparison);
    el('lps-pa-one-off').addEventListener('change', () => setMessage(label('rebuildForProfit'), 'info'));
    el('lps-pa-comparison-table')?.addEventListener('click', event => {
        const button = event.target.closest('[data-profit-remove]');
        if (button) { state.comparison.splice(Number(button.dataset.profitRemove), 1); renderComparison(); }
    });
    el('lps-pa-reload').addEventListener('click', loadCapabilities);
    form.addEventListener('submit', (event) => { event.preventDefault(); state.currentCursor = null; state.cursorHistory = []; runQuery(null, false); });
    form.addEventListener('input', markScenarioModified);
    form.addEventListener('change', markScenarioModified);
    el('lps-pa-reset').addEventListener('click', () => resetSelections(false));
    scenarioSelect.addEventListener('change', applyScenario);
    root.querySelectorAll('[data-lps-pa-tab]').forEach((button) => button.addEventListener('click', () => switchTab(button.dataset.lpsPaTab)));
    root.querySelectorAll('[data-lps-pa-export]').forEach((button) => button.addEventListener('click', () => exportReport(button.dataset.lpsPaExport, button.dataset.lpsPaExportTab)));
    root.querySelectorAll('[data-lps-pa-close]').forEach((button) => button.addEventListener('click', closeDetail));
    root.addEventListener('click', (event) => {
        const button = event.target.closest('[data-lps-page]');
        if (!button || button.disabled || state.busy) return;
        if (button.dataset.lpsPage === 'next' && state.nextCursor) {
            state.cursorHistory.push(state.currentCursor);
            runQuery(state.nextCursor, true);
        } else if (button.dataset.lpsPage === 'previous' && state.cursorHistory.length) {
            runQuery(state.cursorHistory.pop(), true);
        }
    });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !el('lps-pa-detail').hidden) closeDetail(); });

    bootstrap();
}());
