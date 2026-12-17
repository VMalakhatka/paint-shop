const assert = require('node:assert/strict');
const {test, before, after} = require('node:test');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');

let browser;
before(async () => {
    browser = await chromium.launch({headless:true, executablePath:process.env.CHROME_BINARY ||
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'});
});
after(async () => browser?.close());

const groupBranches = [{mode:'EXCLUDE', path:['Paint','Sets']}];
const currentSuppliers = {mode:'INCLUDE', values:['Vendor']};
const movementFilters = {operationKinds:{mode:'EXCLUDE', values:['Wholesale']}};
const period = {mode:'ROLLING_DAYS', days:30};
const values = Array.from({length:501}, (_, i) => String(i).padStart(4, '0'));
const warehouses = [{id:5, name:'A'}, {id:7, name:'B'}];
const productFields = ['groups','groupLevel1','groupLevel2','groupLevel3','groupLevel4','groupLevel5',
    'groupLevel6','departments','productTypes','units','currentSuppliers','supplierStates'];
const movementFields = ['operationKinds','movementClasses','demandModes','documentTypes','stockDirections',
    'paymentTerms','customerSegments','counterparties','organizationTypes'];
const editor = readFileSync(path.join(__dirname, '../assets/analytics-conditions.js'), 'utf8');

function resolvePeriod(input, date) {
    const php = 'define("ABSPATH", __DIR__); require $argv[1]; ' +
        'echo json_encode(lps_analytics_period_resolve(json_decode($argv[2], true), $argv[3]));';
    return JSON.parse(execFileSync(process.env.PHP_BINARY || 'php', ['-r', php,
        path.join(__dirname, '../inc/analytics-period.php'), JSON.stringify(input), date], {encoding:'utf8'}));
}

async function openPage(t, screen, width, mode) {
    const report = screen === 'pa';
    const file = report ? 'profit-comparison-ui.php' : 'warehouse-usage-ui.php';
    let html = execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, file)], {encoding:'utf8'});
    if (mode === 'missing') {
        assert(html.includes(editor));
        html = html.replace(editor, '');
    }
    const scenario = {
        id:4, name:'Test', version:3, schemaVersion:4, status:'active', visibility:'shared', canEdit:true,
        profile:{schemaVersion:4, context:{warehouseIds:[5]}, period, movementFilters,
            productFilters:{search:'OLD', groupBranches, currentSuppliers}}
    };
    if (mode === 'empty') {
        // PHP encodes empty filter maps as [] after clearing the last condition.
        scenario.profile.productFilters = [];
        scenario.profile.movementFilters = [];
    }
    if (mode === 'oversized') {
        scenario.profile.movementFilters = {operationKinds:{mode:'EXCLUDE', values}};
    }
    if (mode === 'fields') {
        scenario.profile.productFilters.skus = {mode:'EXCLUDE', values:['0012','0']};
        scenario.profile.productFilters.barcodes = {mode:'INCLUDE', values:['0000123456789']};
    }
    const page = await browser.newPage({viewport:{width, height:900}});
    page.setDefaultTimeout(5000);
    const errors = [], sent = [];
    page.on('pageerror', e => errors.push(e.message));
    t.after(async () => { await page.close(); assert.deepEqual(errors, []); });
    await page.addInitScript(() => {
        window.LPS_CONDITIONS_I18N = {unavailable:'Tree unavailable', maxValues:500,
            valueLimit:'At most 500 distinct values.', valueRejected:'Selection not added.'};
        window.exportsSent = [];
        HTMLFormElement.prototype.submit = function () {
            window.exportsSent.push(JSON.parse(new FormData(this).get('payloadJson')));
        };
    });
    let selecting = false;
    await page.route('**/*', route => {
        const request = route.request();
        if (request.url() === 'https://fixture.local/report') return route.fulfill({contentType:'text/html', body:html});
        if (request.url() !== 'https://fixture.local/api') return route.abort();
        const fields = new URLSearchParams(request.postData()), op = fields.get('operation');
        let data;
        if (op === 'bootstrap' || op === 'v4_bootstrap') {
            data = {warehouses, warehouseDirectoryReady:true, serverDate:'2026-10-17', scenarios:[scenario], items:[scenario]};
        } else if (op === 'v4_capabilities') {
            if (selecting && mode === 'failure') {
                mode = 'normal';
                return route.fulfill({status:503, json:{success:false, data:{message:'Offline'}}});
            }
            const groupHierarchy = {supported:true, version:1, paths:[['Paint','Sets'], ['Paper','Sets']]};
            data = {warehouses, compatibleGeneration:true, analyticsSchemaVersion:7,
                features:mode === 'old' ? {} : {groupHierarchy},
                filters:{skus:{supported:true}, operationKinds:{supported:true}},
                dictionaries:{operationKinds:[{code:'Wholesale'}]}};
            if (mode === 'fields') {
                for (const key of [...productFields,...movementFields,'barcodes','brands','salesManagerCodes']) {
                    data.filters[key] = {supported:true};
                }
                data.filters.departments.modes = ['ANY','EXCLUDE'];
                data.dictionaries.productGroups = [{code:'G01'}];
                data.dictionaries.currentSuppliers = [
                    {code:'0007', value:'ignored', id:8, name:'A < B & C', count:1234},
                    {value:'01', id:2, label:'Second', count:0}, {id:0}, {name:'No identifier'}
                ];
                if (JSON.parse(fields.get('payloadJson')).warehouseIds.includes(7)) {
                    data.filters.units.supported = false;
                    data.filters.barcodes.supported = false;
                }
            }
        } else if (op === 'revisions') {
            data = {items:[]};
        } else if (op === 'v4_query') {
            sent.push(JSON.parse(fields.get('payloadJson')));
            data = {ok:true, context:{warehouses}, totals:{metrics:{}}, rows:[]};
            if (mode === 'midnight') {
                const query = sent.at(-1);
                data.resolvedPeriod = resolvePeriod(query.period, sent.length === 1 ? '2026-10-17' : '2026-10-18');
                data.nextCursor = query.page.cursor ? null : 'page-2';
                data.scenarioContext = {scenarioName:scenario.name, scenarioVersion:scenario.version, applicationMode:'SAVED'};
            }
        } else if (op === 'save') {
            scenario.profile = JSON.parse(fields.get('profileJson'));
            sent.push(scenario.profile);
            scenario.version++;
            data = {items:[scenario], selectedId:scenario.id};
        } else {
            throw new Error('Unexpected request: ' + op);
        }
        return route.fulfill({json:{success:true, data}});
    });
    await page.goto('https://fixture.local/report');
    const form = page.locator(report ? '#lps-pa-v4-filters' : '#lps-as-form');
    const submit = page.locator(report ? '#lps-pa-build' : '#lps-as-save');
    const search = page.locator('#lps-' + screen + '-search');
    const message = page.locator('#lps-' + screen + '-message');
    const scope = page.locator('#lps-' + screen + '-warehouses');
    const exportButton = page.locator('[data-lps-pa-export="xlsx"]').first();
    if (mode !== 'missing') {
        await page.waitForSelector(report ? '#lps-pa-scenario-select:enabled option[value="4"]' :
            '[data-scenario-id="4"]:enabled', {state:'attached'});
        selecting = true;
        if (report) await page.selectOption('#lps-pa-scenario-select', '4');
        else await page.click('[data-scenario-id="4"]');
        await page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
    }
    return {page, form, submit, search, message, scope, exportButton, sent};
}

for (const screen of ['pa','as']) for (const width of [1440,390]) {
    const name = screen + ' ' + width;
    test(name + ' dictionary cards preserve screen contracts across refresh and reset', async t => {
        const {page, submit, sent, scope} = await openPage(t, screen, width, 'fields');
        await page.addStyleTag({path:path.join(__dirname, '../assets/analytics-conditions.css')});
        const report = screen === 'pa';
        const prefix = 'lps-' + screen, attr = report ? 'data-lps-selection' : 'data-lps-as-selection';
        const card = key => page.locator('[' + attr + '="' + key + '"]');
        const keys = section => page.locator('#' + prefix + '-' + section + '-filter-grid [' + attr + ']')
            .evaluateAll((nodes, attr) => nodes.map(n => n.getAttribute(attr)), attr);
        const ready = () => page.waitForSelector('#' + prefix + '-warehouses:enabled');
        const order = report ? ['currentSuppliers',...productFields.filter(k => k !== 'currentSuppliers')] : productFields;
        assert.deepEqual(await keys('product'), ['skus','barcodes',...order]);
        assert.deepEqual(await keys('movement'), movementFields);
        assert(await card('groups').isHidden());
        assert.equal(await card('groups').locator('option').first().getAttribute('value'), 'G01');
        assert.deepEqual(await card('departments').locator('select:not([multiple]) option')
            .evaluateAll(nodes => nodes.map(n => n.value)), ['ANY','EXCLUDE']);
        const supplier = card('currentSuppliers');
        const options = supplier.locator('select[multiple] option');
        assert.deepEqual(await options.evaluateAll(nodes => nodes.map(n => n.value)), ['0007','01','0','Vendor']);
        assert.equal(await options.first().textContent(), report ? 'A < B & C (1,234)' : 'A < B & C (1234)');
        assert.equal(await options.nth(1).textContent(), 'Second (0)');
        assert.equal(await supplier.locator('[data-unavailable="true"]:checked').getAttribute('value'), 'Vendor');
        assert.equal(await card('skus').locator('textarea').inputValue(), '0012\n0');
        assert.equal(await card('barcodes').locator('textarea').inputValue(), '0000123456789');
        await supplier.evaluate(node => { node.closest('details').open = true; });
        await supplier.locator('select[multiple]').selectOption(['0007','0']);
        await supplier.locator('[data-add-condition]').click();
        await scope.selectOption(['5','7']);
        await ready();
        assert.equal(await card('units').count(), 0);
        assert(await card('barcodes').isHidden());
        assert.equal(await card('skus').locator('[data-add-condition]').count(), 1);
        await scope.selectOption(['5']);
        await ready();
        assert.deepEqual(await keys('product'), ['skus','barcodes',...order]);
        assert.equal(await card('barcodes').locator('textarea').inputValue(), '0000123456789');
        await submit.click();
        await ready();
        assert.deepEqual(sent[0].productFilters, {search:'OLD',groupBranches,
            skus:{mode:'EXCLUDE',values:['0012','0']},barcodes:{mode:'INCLUDE',values:['0000123456789']},
            currentSuppliers:{mode:'INCLUDE',values:['Vendor','0007','0']}});
        assert.deepEqual(sent[0].movementFilters, movementFilters);
        await page.click(report ? '#lps-pa-reset' : '#lps-as-new');
        assert.equal(await page.locator('.lps-condition').count(), 0);
        assert.equal(await card('skus').locator('textarea').inputValue(), '');
        assert(await card('skus').locator('textarea').isDisabled());
    });

    test(name + ' a late dictionary response cannot replace the latest warehouse selection', async t => {
        const {page, scope, submit, sent} = await openPage(t, screen, width, 'fields');
        // Hold the first response after parsing, then change scope while the control is busy.
        await page.evaluate(() => {
            const fetch = window.fetch;
            window.fetch = async (...args) => {
                window.fetch = fetch;
                const response = await fetch(...args);
                const data = await response.json();
                response.json = () => new Promise(resolve => {
                    window.releaseOld = () => resolve(data);
                });
                return response;
            };
        });
        await scope.selectOption(['5','7']);
        await page.waitForFunction(() => !!window.releaseOld);
        await scope.evaluate(node => {
            node.value = '5';
            node.dispatchEvent(new Event('change', {bubbles:true}));
        });
        await page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        await page.evaluate(() => window.releaseOld());
        const attr = screen === 'pa' ? 'data-lps-selection' : 'data-lps-as-selection';
        assert.equal(await page.locator('[' + attr + '="units"]').count(), 1);
        assert.equal(await page.locator('[' + attr + '="barcodes"]').evaluate(node => node.hidden), false);
        await submit.click();
        await page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        const context = screen === 'pa' ? sent[0] : sent[0].context;
        assert.deepEqual(context.warehouseIds, [5]);
        assert.deepEqual(sent[0].productFilters.groupBranches, groupBranches);
        assert.deepEqual(sent[0].movementFilters, movementFilters);
    });

    test(name + ' only a confirmed card change affects the form', async t => {
        const {page, form, submit, sent} = await openPage(t, screen, width, 'normal');
        const ready = () => page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        const movement = page.locator('#lps-' + screen + '-movement-filter-grid');
        const sku = page.locator('[data-lps-selection="skus"], [data-lps-as-selection="skus"]');
        for (const card of [movement, sku]) await card.evaluate(node => { node.closest('details').open = true; });
        await form.evaluate(node => {
            window.edits = [];
            for (const type of ['input','change']) node.addEventListener(type, e => window.edits.push(e.type));
        });
        const add = movement.locator('[data-add-condition]');
        await movement.locator('select[multiple]').selectOption('Wholesale');
        await add.click(); // Already excluded.
        await sku.locator('select').selectOption('INCLUDE');
        await sku.locator('textarea').fill('0012');
        await sku.locator('textarea').blur();
        await movement.locator('.lps-' + screen + '-mode').selectOption('INCLUDE');
        assert.deepEqual(await page.evaluate(() => window.edits), []);
        if (screen === 'pa') {
            assert.equal(await page.locator('#lps-pa-scenario-status.is-modified').count(), 0);
            await submit.click();
            await ready();
            assert.deepEqual(sent[0].period, period);
            assert.deepEqual(sent[0].movementFilters, movementFilters);
            assert(!sent[0].productFilters.skus);
        }
        await add.click();
        assert.deepEqual(await page.evaluate(() => window.edits), ['change']);
        await submit.click();
        await ready();
        assert.deepEqual(sent.at(-1).movementFilters.operationKinds, {mode:'INCLUDE',values:['Wholesale']});
        assert(!sent.at(-1).productFilters.skus);
    });

    test(name + ' tree search only filters visible nodes until a branch is chosen', async t => {
        const {page, form, submit, search, sent} = await openPage(t, screen, width, 'normal');
        const field = page.locator('.lps-tree-search');
        const roots = page.locator('.lps-group-tree > details');
        await form.evaluate(node => {
            window.edits = [];
            for (const type of ['input','change']) node.addEventListener(type, e => window.edits.push(e.type));
        });
        await roots.first().locator('summary span').first().click();
        await field.fill('Paper');
        assert.equal(await roots.count(), 1);
        assert.match(await roots.first().textContent(), /Paper/);
        await field.press('Enter');
        await field.blur();
        await field.fill('');
        await field.blur();
        assert.equal(await roots.count(), 2);
        assert.equal(await search.inputValue(), 'OLD');
        assert.deepEqual(sent, []);
        assert.deepEqual(await page.evaluate(() => window.edits), []);
        await field.fill('Paper');
        await roots.locator('[data-branch-action="INCLUDE"]').first().click();
        assert.deepEqual(await page.evaluate(() => window.edits), ['change']);
        if (screen === 'pa') assert(await page.locator('#lps-pa-scenario-status.is-modified').isVisible());
        await submit.click();
        await page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        assert.deepEqual(sent[0].productFilters.groupBranches, [...groupBranches, {mode:'INCLUDE',path:['Paper']}]);
        assert.deepEqual(sent[0].movementFilters, movementFilters);
    });

    if (screen === 'pa') test(name + ' tree search keeps the report dates but a fresh run rolls past midnight', async t => {
        const {page, submit, exportButton, sent} = await openPage(t, screen, width, 'midnight');
        const field = page.locator('.lps-tree-search');
        const status = page.locator('#lps-pa-scenario-status');
        const ready = () => page.waitForSelector('#lps-pa-warehouses:enabled');
        await submit.click();
        await ready();
        assert.deepEqual(sent[0].period, period);
        const originalStatus = await status.textContent();
        const firstDates = {from:'2026-09-18', to:'2026-10-17'};
        await field.fill('Paint');
        assert.equal(await status.textContent(), originalStatus);
        await field.blur();
        assert.equal(await status.textContent(), originalStatus);
        await exportButton.click();
        const exported = await page.evaluate(() => window.exportsSent.at(-1));
        assert.deepEqual(exported, {...sent[0], period:firstDates});
        await page.click('#lps-pa-pagination [data-lps-page="next"]');
        await ready();
        assert.deepEqual(sent[1], {...sent[0], period:firstDates, page:{...sent[0].page, cursor:'page-2'}});
        await field.fill('');
        await field.blur();
        assert.equal(await status.textContent(), originalStatus);
        await submit.click();
        await ready();
        assert.deepEqual(sent[2], sent[0]);
        assert.equal(await page.inputValue('#lps-pa-period-from'), '2026-09-19');
        assert.equal(await page.inputValue('#lps-pa-period-to'), '2026-10-18');
    });

    test(name + ' value limit checks the merged set and keeps the previous selection', async t => {
        const {page, submit, exportButton, message, sent} = await openPage(t, screen, width, 'normal');
        const filterMode = width === 390 ? 'INCLUDE' : 'EXCLUDE';
        const card = page.locator('[data-lps-selection="skus"], [data-lps-as-selection="skus"]');
        const mode = card.locator('select'), input = card.locator('textarea'), add = card.locator('[data-add-condition]');
        const warning = card.locator('[role="alert"]');
        const rows = page.locator('.lps-condition').filter({hasText:/0000|0499|0500/});
        await card.evaluate(node => { node.closest('details').open = true; });
        await mode.selectOption(filterMode);
        await input.fill(values.slice(0,499).join('\n'));
        await add.click();
        await input.fill(' 0000 | 0499 ; 0499 ,   ');
        await add.click();
        assert.equal(await rows.count(), 2);
        const set = page.locator('.lps-condition-set');
        await set.evaluate(node => {
            window.changes = 0;
            node.parentNode.addEventListener('change', () => window.changes++);
        });
        await input.fill('0500');
        await add.click();
        assert.match(await warning.textContent(), /501.*500/);
        assert(await warning.isVisible());
        assert.equal(await input.inputValue(), '0500');
        assert.equal(await rows.count(), 2);
        assert.equal(await page.evaluate(() => window.changes), 0);
        await submit.click();
        assert.match(await message.textContent(), /501.*500/);
        if (screen === 'pa') await exportButton.click();
        assert.deepEqual(sent, []);
        assert.deepEqual(await page.evaluate(() => window.exportsSent), []);

        // Cancel the rejected draft, then replace the selection instead of merging it.
        await mode.selectOption('ANY');
        assert.equal(await warning.textContent(), '');
        await rows.first().locator('button').first().click();
        assert.equal(await input.inputValue(), values.slice(0,500).join('\n'));
        assert.equal(await mode.inputValue(), filterMode);
        await input.fill(values.join('\n'));
        await add.click();
        assert.match(await warning.textContent(), /501.*500/);
        assert.equal(await set.locator('.' + filterMode.toLowerCase()).filter({hasText:'0000'}).count(), 1);
        await input.fill(values.slice(1).join('\n'));
        await add.click();
        assert.equal(await warning.textContent(), '');
        await submit.click();
        await page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        assert.equal(sent.length, 1);
        assert.deepEqual(sent[0].productFilters, {skus:{mode:filterMode, values:values.slice(1)},
            groupBranches, currentSuppliers, search:'OLD'});
        assert.deepEqual(sent[0].movementFilters, movementFilters);
    });

    test(name + ' saved movement filter with 501 values can be repaired before submission', async t => {
        const {page, submit, exportButton, message, sent} = await openPage(t, screen, width, 'oversized');
        const warning = page.locator('.lps-conditions > .lps-value-warning');
        assert.match(await warning.textContent(), /501.*500/);
        const last = page.locator('.lps-condition.exclude').filter({hasText:'0500'});
        assert(await last.isVisible());
        await submit.click();
        assert.match(await message.textContent(), /501.*500/);
        if (screen === 'pa') await exportButton.click();
        assert.deepEqual(sent, []);
        assert.deepEqual(await page.evaluate(() => window.exportsSent), []);
        await last.locator('button').last().click();
        assert.equal(await warning.textContent(), '');
        // Adding a dictionary value back to a full set must be checked after merging.
        const grid = page.locator('#lps-' + screen + '-movement-filter-grid');
        await grid.evaluate(node => { node.closest('details').open = true; });
        await grid.locator('.lps-' + screen + '-values').selectOption('0500');
        await grid.locator('[data-add-condition]').click();
        assert.match(await grid.locator('.lps-value-warning').textContent(), /501.*500/);
        await grid.locator('.lps-' + screen + '-mode').selectOption('ANY');
        await submit.click();
        await page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        assert.deepEqual(sent[0].movementFilters.operationKinds, {mode:'EXCLUDE', values:values.slice(0,500)});
        assert.deepEqual(sent[0].productFilters.groupBranches, groupBranches);
    });

    test(name + ' product search follows the field while keeping exclusions', async t => {
        const {page, submit, search, sent} = await openPage(t, screen, width, 'normal');
        const ready = () => page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        assert.equal(await search.inputValue(), 'OLD');
        for (const value of [null, '', ' NEW ', '   ', '0']) {
            // First submit the unmodified scenario, then edit only the product search.
            if (value !== null) await search.fill(value);
            const term = value === null ? 'OLD' : value.trim();
            const expected = {groupBranches, currentSuppliers};
            if (term) expected.search = term;
            const count = sent.length;
            await submit.click();
            await ready();
            assert.equal(sent.length, count + 1);
            const request = sent.at(-1);
            assert.deepEqual(request.productFilters, expected);
            assert.deepEqual(request.movementFilters, movementFilters);
            if (value === null) assert.deepEqual(request.period, period);
            if (screen === 'pa') {
                for (const format of ['csv', 'xlsx']) {
                    await page.locator('[data-lps-pa-export="' + format + '"][data-lps-pa-export-tab="products"]').click();
                    const exported = await page.evaluate(() => window.exportsSent.shift());
                    assert.deepEqual(exported.productFilters, expected);
                    assert.deepEqual(exported.movementFilters, movementFilters);
                }
            } else {
                await page.click('#lps-as-new');
                await page.click('[data-scenario-id="4"]');
                await ready();
                assert.equal(await search.inputValue(), term);
                assert.match(await page.locator('.lps-condition-set').textContent(), /Paint → Sets/);
            }
        }
    });

    test(name + ' empty PHP profile accepts new search and exclusions', async t => {
        const {page, submit, search, sent} = await openPage(t, screen, width, 'empty');
        await search.fill('0');
        await page.locator('.lps-group-tree summary').filter({hasText:'Paint'}).locator('[data-branch-action="EXCLUDE"]').click();
        const grid = page.locator('#lps-' + screen + '-movement-filter-grid');
        await grid.evaluate(node => { node.closest('details').open = true; });
        await grid.locator('.lps-' + screen + '-mode').selectOption('EXCLUDE');
        await grid.locator('.lps-' + screen + '-values').selectOption('Wholesale');
        await grid.locator('[data-add-condition]').click();
        await submit.click();
        await page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        assert.deepEqual(sent[0].productFilters, {search:'0', groupBranches:[{mode:'EXCLUDE', path:['Paint']}]});
        assert.deepEqual(sent[0].movementFilters, movementFilters);
    });

    test(name + ' missing editor cannot submit partial filters', async t => {
        const {page, form, submit, message, sent} = await openPage(t, screen, width, 'missing');
        assert(await submit.isDisabled());
        assert(await message.isVisible());
        assert.match(await message.textContent(), /filter editor/i);
        assert(await form.evaluate(f => !f.dispatchEvent(new Event('submit', {cancelable:true}))));
        for (const button of await page.locator('[data-lps-pa-export]').all()) assert(await button.isDisabled());
        assert.deepEqual(sent, []);
        assert.deepEqual(await page.evaluate(() => window.exportsSent), []);
    });

    test(name + ' unsupported tree keeps exclusions and blocks requests', async t => {
        const {page, submit, message, exportButton, sent} = await openPage(t, screen, width, 'old');
        assert.match(await page.locator('.lps-condition-set').textContent(), /Paint → Sets/);
        await submit.click();
        assert.equal(await message.textContent(), 'Tree unavailable');
        if (screen === 'pa') await exportButton.click();
        assert.deepEqual(sent, []);
        assert.deepEqual(await page.evaluate(() => window.exportsSent), []);
    });

    test(name + ' failed dictionary load then warehouse change preserves the pending profile', async t => {
        const {page, scope, submit, search, message, exportButton, sent} = await openPage(t, screen, width, 'failure');
        assert.equal(await message.textContent(), 'Offline');
        if (screen === 'pa') {
            await submit.click();
            await exportButton.click();
            assert.deepEqual(await page.evaluate(() => window.exportsSent), []);
        } else {
            assert(await submit.isDisabled());
        }
        assert.deepEqual(sent, []);
        await scope.selectOption(['5','7']);
        await page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        if (screen === 'pa') assert(await page.locator('#lps-pa-scenario-status.is-modified').isVisible());
        assert.equal(await search.inputValue(), 'OLD');
        assert.match(await page.locator('.lps-condition-set').textContent(), /Paint → Sets/);
        await submit.click();
        await page.waitForSelector('#lps-' + screen + '-warehouses:enabled');
        assert.deepEqual(sent[0].productFilters, {search:'OLD', groupBranches, currentSuppliers});
        assert.deepEqual(sent[0].movementFilters, movementFilters);
        assert.deepEqual((sent[0].context || sent[0]).warehouseIds, [5,7]);
    });
}
