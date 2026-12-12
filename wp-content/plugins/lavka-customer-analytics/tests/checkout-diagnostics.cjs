/* Offline checkout lifecycle, including the synchronous terms rejection and Woo fragment events. */
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    try {
        for (const width of [375, 1280]) {
            const page = await browser.newPage({ viewport: { width, height: 800 } });
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.route('**/*', route => {
                if (route.request().isNavigationRequest()) return route.fulfill({ contentType: 'text/html', body:
                    '<form class="checkout"><input name="payment_method" value="wayforpay" type="radio" checked><input id="terms" type="checkbox"><p hidden id="psu-terms-error">Terms</p><div class="woocommerce-NoticeGroup-checkout"><li data-lca-issue="point">private@example.invalid</li></div></form>' });
                return route.fulfill({body: route.request().url().includes('gtag/js') ? '' : '{"success":true,"data":{"events":[]}}'});
            });
            await page.goto('https://store.invalid/');
            await page.addScriptTag({path: process.env.WP_JQUERY || path.resolve(root, '../../../wp-includes/js/jquery/jquery.js')});
            await page.addScriptTag({path: path.resolve(root, '../paint-shop-ux/assets/checkout-comfort.js')});
            await page.evaluate(() => {
                window.lavkaAnalyticsConfig = {id:'G-TEST1234', segment:'retail', events:[], cart:{}, url:'/local-queue',
                    page:'https://store.invalid/checkout/', labels:{allow:'Allow',deny:'Refuse',settings:'Preferences',message:'Analytics?'}};
            });
            await page.addScriptTag({path: path.join(root,'assets/storefront.js')});
            await page.waitForFunction(() => jQuery.isReady);
            const phase = async (choice) => page.evaluate(choice => window.lavkaAnalyticsConsent(choice),choice);
            const signal = async (name) => page.evaluate(n => { jQuery(document.body).trigger(n); },name);
            const submit = async () => page.evaluate(() => jQuery('form.checkout').triggerHandler('checkout_place_order'));
            await signal('pnpm_directory_failed');
            assert.equal(await page.evaluate(() => window.dataLayer), undefined);
            await phase('granted');
            await submit();
            await page.locator('#terms').check();
            await signal('pnpm_directory_failed'); await signal('pnpm_directory_failed');
            await signal('checkout_error'); await signal('checkout_error');
            await submit();
            await page.evaluate(() => jQuery('form.checkout').triggerHandler('checkout_place_order_success',
                [{result:'success', redirect:'https://secure.wayforpay.com/pay?secret=private'}]));
            const events = await page.evaluate(() => dataLayer.filter(e => e[0] === 'event').map(e => [e[1], e[2]]));
            const names = events.map(e => e[0]);
            for (const code of ['terms','point','directory']) {
                assert.equal(names.filter(n=>n==='checkout_issue_'+code).length,1);
                assert.equal(names.filter(n=>n==='checkout_resumed_'+code).length,1);
            }
            assert.equal(names.filter(n=>n==='checkout_submit').length,2);
            for (const key of ['checkout_diag_ready','checkout_terms_checked','checkout_accepted','checkout_card_continue'])
                assert.equal(names.filter(n=>n===key).length,1);
            assert(!JSON.stringify(events).includes('private'));
            await signal('pnpm_directory_failed'); await phase('denied'); await phase('granted');
            await page.evaluate(() => jQuery('form.checkout').triggerHandler('checkout_place_order_success', [{result:'success'}]));
            assert.equal(await page.evaluate(() => dataLayer.filter(e=>e[1]==='checkout_resumed_directory').length),1);
            await page.evaluate(() => {
                jQuery('.woocommerce-NoticeGroup-checkout').empty();
                jQuery(document.body).trigger('checkout_error');
                jQuery(document).trigger('ajaxError',[{status:0,statusText:'error'},{url:'/?wc-ajax=checkout'},'error']);
            });
            await page.waitForTimeout(20);
            assert.equal(await page.evaluate(() => dataLayer.filter(e=>e[1]==='checkout_issue_connection').length),1);
            assert.equal(await page.evaluate(() => dataLayer.filter(e=>e[1]==='checkout_issue_other').length),0);
            assert.deepEqual(errors,[]);
            await page.close();
            console.log(width + 'px checkout diagnostics passed');
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
