const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {chromium} = require('playwright');

const paths = Array.from({length:101}, (_, i) => ['G' + String(i + 1).padStart(3, '0')]);
const branches = paths.slice(0, 100).map(path => ({mode:'INCLUDE', path}));
const scenario = {
    id:4, name:'Test', schemaVersion:4, version:3, status:'active', visibility:'shared', canEdit:true,
    profile:{schemaVersion:4, context:{warehouseIds:[5]}, period:{mode:'ROLLING_DAYS', days:30},
        productFilters:{groupBranches:branches}}
};
const warehouses = [{id:5, name:'Test', analyticsSchemaVersion:7}];
const assets = name => path.join(__dirname, '../assets', name);
const limitMessage = 'Use at most 100 valid group branches.';

async function openEditor(page, screen) {
    await page.addInitScript(message => { window.LPS_CONDITIONS_I18N = {branchLimit:message}; }, limitMessage);
    const monthly = screen === 'investment';
    const fixture = screen === 'analytics' ? 'profit-comparison-ui.php' : 'warehouse-usage-ui.php';
    const html = monthly ? `<form id="lps-investment-form">
        <select name="supplier"></select>
        <div id="lps-investment-tree" data-paths='${JSON.stringify(paths)}'></div>
        <input type="hidden" name="branches" value='${JSON.stringify(branches)}'>
        <span id="lps-investment-changed" hidden>Refresh</span>
        </form><div id="lps-investment-result">XLSX</div>`
        : execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, fixture)], {encoding:'utf8'});

    await page.route('https://fixture.local/report', route => route.fulfill({contentType:'text/html', body:html}));
    await page.route('https://fixture.local/api', route => {
        const op = new URLSearchParams(route.request().postData()).get('operation');
        let data;
        if (op === 'v4_capabilities') {
            data = {warehouses, analyticsSchemaVersion:7, compatibleGeneration:true, filters:{}, dictionaries:{},
                features:{groupHierarchy:{supported:true, version:1, paths}}};
        } else if (op === 'v4_bootstrap' || op === 'bootstrap') {
            data = {warehouses, warehouseDirectoryReady:true, serverDate:'2026-10-17', scenarios:[scenario], items:[scenario]};
        } else if (op === 'revisions') {
            data = {items:[]};
        } else {
            throw new Error('Unexpected request: ' + op);
        }
        return route.fulfill({json:{success:true, data}});
    });
    await page.goto('https://fixture.local/report');
    await page.addStyleTag({path:assets('analytics-conditions.css')});
    if (monthly) {
        await page.addScriptTag({path:assets('analytics-conditions.js')});
        await page.addScriptTag({path:assets('monthly-investment.js')});
    } else if (screen === 'analytics') {
        await page.selectOption('#lps-pa-scenario-select:enabled', '4');
    } else {
        await page.click('[data-scenario-id="4"]:enabled');
    }
    await page.waitForFunction(() => document.querySelectorAll('.lps-condition').length === 100);
    await page.locator('.lps-conditions').evaluate(box => {
        window.changes = 0;
        box.addEventListener('change', () => window.changes++);
    });
}

async function checkLimit(page, screen) {
    const action = (index, mode) => page.locator(`[data-branch-action="${mode}"]`).nth(index);
    const warning = page.locator('.lps-tree-warning');
    const rows = page.locator('.lps-condition');
    const startingRows = await rows.allTextContents();
    await action(100, 'EXCLUDE').click();
    assert.equal(await page.evaluate(() => window.changes), 0, screen + ': rejected branch emitted change');
    assert.equal(await warning.textContent(), limitMessage);
    assert.equal(await warning.getAttribute('role'), 'alert');
    assert(await warning.evaluate(node => {
        const rect = node.getBoundingClientRect();
        return rect.height > 0 && rect.top >= 0 && rect.bottom <= innerHeight;
    }), 'Warning outside the viewport');
    assert.deepEqual(await rows.allTextContents(), startingRows);
    if (screen === 'analytics') {
        assert.equal(await page.locator('#lps-pa-scenario-status').evaluate(el => el.classList.contains('is-modified')), false);
    }
    if (screen === 'investment') {
        assert(await page.locator('#lps-investment-result').isVisible());
        assert(await page.locator('#lps-investment-changed').isHidden());
        assert.deepEqual(JSON.parse(await page.inputValue('[name=branches]')), branches);
    }

    await action(99, 'EXCLUDE').click();
    assert.equal(await rows.count(), 100);
    assert.equal(await page.locator('.lps-condition.exclude').count(), 1);
    assert.equal(await warning.textContent(), '');
    await action(100, 'INCLUDE').press('Enter');
    assert.equal(await warning.textContent(), limitMessage);
    assert.equal(await page.evaluate(() => window.changes), 1);
    await rows.last().getByRole('button', {name:'remove', exact:true}).click();
    assert.equal(await rows.count(), 99);
    assert.equal(await warning.textContent(), '');
    await action(100, 'INCLUDE').click();
    assert.equal(await rows.count(), 100);
    assert.match(await rows.last().textContent(), /G101/);
    await action(99, 'INCLUDE').click();
    assert.equal(await warning.textContent(), limitMessage);
    await action(99, 'ONLY').click();
    assert.equal(await warning.textContent(), '');
    assert.equal(await rows.count(), 1);
    assert.match(await rows.first().textContent(), /G100/);
    assert.equal(await page.evaluate(() => window.changes), 4);
}

(async () => {
    const browser = await chromium.launch({headless:true, executablePath:process.env.CHROME_BINARY ||
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'});
    try {
        for (const width of [1440,390]) for (const screen of ['analytics','scenarios','investment']) {
            const page = await browser.newPage({viewport:{width,height:800}});
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await openEditor(page, screen);
            await checkLimit(page, screen);
            assert.deepEqual(errors, []);
            await page.close();
            console.log('PASS: 99/100/101, switch, remove, retry and ONLY', screen, width);
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
