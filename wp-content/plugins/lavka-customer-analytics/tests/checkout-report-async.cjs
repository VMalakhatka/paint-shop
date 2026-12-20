/* Offline admin page and server-rendered fragments. No real orders or Google calls. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixtures = JSON.parse(execFileSync('php', [path.join(__dirname, 'checkout-report-async.php'), '--fixtures']));

(async () => {
    const browser = await chromium.launch({channel: 'chrome', headless: true});
    try {
        for (const width of [390, 1366]) {
            const page = await browser.newPage({viewport: {width, height: 850}});
            page.setDefaultTimeout(5000);
            const errors = [], calls = [];
            page.on('pageerror', e => errors.push(e.message));
            let allowFirst;
            const firstWaiting = new Promise(resolve => { allowFirst = resolve; });
            await page.route('**/*', async route => {
                const req = route.request();
                if (req.url() === 'https://store.invalid/report') {
                    return route.fulfill({contentType: 'text/html', body: '<!doctype html><meta charset="utf-8">' + fixtures.cold});
                }
                assert.equal(req.url(), 'https://store.invalid/wp-admin/admin-ajax.php');
                assert.equal(req.method(), 'POST');
                calls.push(req.postData());
                if (calls.length === 1) {
                    await firstWaiting;
                    return route.fulfill({json: fixtures.first});
                }
                if (calls.length === 2) return route.fulfill({status: 409});
                return route.fulfill({json: fixtures.second});
            });
            await page.goto('https://store.invalid/report');
            await page.addScriptTag({path: path.join(__dirname, '../assets/checkout-report.js')});
            const loader = page.locator('#lca-ga-loader');
            const button = loader.locator('button');
            await loader.getByText('Loading GA4 data…').waitFor();
            assert(await page.getByText('Orders and card payments', {exact: true}).isVisible());
            assert(await button.isDisabled());
            await loader.evaluate(el => el.requestSubmit());
            allowFirst();
            await loader.getByText(/could not be refreshed/).waitFor();
            assert.equal(calls.length, 2);
            assert.equal(await page.getByText(/7 \/ 42/).count(), 1);
            await button.click();
            await loader.waitFor({state: 'hidden'});
            assert.equal(await page.getByText(/7 \/ 42/).count(), 2);
            assert.equal(calls.length, 3);
            for (const [i, body] of calls.entries()) {
                for (const value of ['lca_checkout_ga', 'nonce-lca_checkout_ga:wholesale:2024-03-03', 'wholesale', '2024-03-03']) {
                    assert(body.includes('\r\n\r\n' + value + '\r\n'));
                }
                assert(body.includes('\r\n\r\n' + (i ? '1' : '0') + '\r\n'));
            }
            assert.deepEqual(errors, []);
            await page.close();
        }
        console.log('Async report browser checks passed at 390 and 1366 px');
    } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
