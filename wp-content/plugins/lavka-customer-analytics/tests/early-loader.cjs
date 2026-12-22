/* Offline only. Serve the HTML in parser order, including a response ending
 * in the catalog before jQuery and wp_footer. No network or Woo account. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');
const jquery = process.env.WP_JQUERY || path.resolve(root, '../../../wp-includes/js/jquery/jquery.js');
const labels = {settings:'Preferences', close:'Close', customize:'Customize', message:'Analytics?', allow:'Allow', deny:'Refuse'};
(async () => {
    const browser = await chromium.launch({channel:'chrome', headless:true});
    try {
        for (const mode of ['complete', 'truncated', 'truncated-return', 'stripped-defer', 'duplicate']) {
            const cut = mode.startsWith('truncated');
            const returning = mode === 'truncated-return';
            const page = await browser.newPage({viewport:{width:cut ? 390 : 1440, height:800}});
            if (returning) await page.context().addCookies([{
                name:'lca_consent', value:'granted_v2', url:'https://store.invalid/'
            }]);
            const errors = [];
            page.on('pageerror', err => errors.push(err.name));
            const cfg = {id:'G-TEST1234', segment:'retail', page:'https://store.invalid/',
                surface:cut ? 'catalog' : 'checkout', events:[], nonce:'test', url:'/ajax', labels};
            const script = '<script src="/storefront.js"' + (mode === 'stripped-defer' ? '' : ' defer') + '></script>';
            const html = '<!doctype html><html><head></head><body><script>window.lavkaAnalyticsConfig=' +
                JSON.stringify(cfg) + ';</script>' + script + (mode === 'duplicate' ? script : '') +
                '<main>' + (cut ? '<section><p>Catalog fragment' :
                    '<form class="checkout"></form></main><footer></footer><script defer src="/jquery.js"></script></body></html>');
            let google = 0, queue = 0;
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.hostname === 'www.googletagmanager.com') {
                    ++google;
                    return route.fulfill({contentType:'text/javascript', body:''});
                }
                if (url.hostname !== 'store.invalid') return route.abort();
                if (url.pathname === '/') return route.fulfill({contentType:'text/html', body:html});
                if (url.pathname === '/storefront.js') return route.fulfill({path:path.join(root,'assets/storefront.js')});
                if (url.pathname === '/jquery.js') return route.fulfill({path:jquery});
                if (url.pathname === '/ajax') {
                    ++queue;
                    return route.fulfill({json:{success:true, data:{events:[]}}});
                }
                return route.abort();
            });
            const responses = Promise.all([page.waitForResponse('**/ajax'),
                page.waitForResponse(r => new URL(r.url()).hostname === 'www.googletagmanager.com')]);
            await page.goto('https://store.invalid/');
            assert.equal(await page.locator('main .lca-consent').count(), returning ? 0 : 1, mode);
            assert.equal(await page.locator('.lca-preferences').count(), 1, mode);
            if (!returning) {
                assert.deepEqual([google,queue], [0,0], 'No outbound requests before consent');
                await page.getByText('Refuse', {exact:true}).click();
                assert.deepEqual([google,queue], [0,0], 'Refusal');
                await page.getByText('Preferences', {exact:true}).click();
                await page.getByText('Allow', {exact:true}).click();
            }
            await responses;
            await page.waitForFunction(() => window.dataLayer.some(row => row[1] === 'page_view'));
            assert.deepEqual([google,queue], [1,1], 'One startup after consent');
            if (!cut) {
                assert.equal(await page.locator('form.checkout input[name=lca_attribution]').count(), 1, mode);
                const submits = await page.evaluate(() => {
                    window.jQuery('form.checkout').triggerHandler('checkout_place_order');
                    return window.dataLayer.filter(event => event[1] === 'checkout_submit').length;
                });
                assert.equal(submits, 1, 'Late jQuery subscription exactly once');
            }
            assert.deepEqual(errors, [], mode);
            await page.close();
        }
        console.log('PASS: early consent, incomplete HTML, stripped defer, duplicate script and late jQuery');
    } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
