/* Offline classic checkout. Exercise real jQuery's JSON converter and global AJAX events. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');

(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [375,1280]) {
            const page = await browser.newPage({viewport:{width,height:750}});
            const errors = [], unexpected = [];
            page.on('pageerror', e => errors.push(e.message));
            await page.route('**/*', route => {
                const req = route.request(), url = new URL(req.url());
                if (url.hostname === 'shop.invalid' && req.isNavigationRequest())
                    return route.fulfill({contentType:'text/html',body:'<form class="checkout"></form>'});
                if (url.hostname === 'www.googletagmanager.com')
                    return route.fulfill({contentType:'text/javascript',body:''});
                if (url.hostname === 'shop.invalid' && url.pathname === '/queue')
                    return route.fulfill({json:{success:true,data:{events:[]}}});
                unexpected.push(url.pathname);
                return route.abort();
            });
            async function open(consent) {
                await page.goto('https://shop.invalid/checkout/');
                await page.addScriptTag({path:process.env.WP_JQUERY || path.resolve(root,'../../../wp-includes/js/jquery/jquery.js')});
                await page.evaluate(consent => {
                    sessionStorage.clear();
                    document.cookie = 'lca_consent=' + consent + ';Path=/';
                    window.lavkaAnalyticsConfig = {id:'G-TEST1234',segment:'retail',surface:'checkout',events:[],
                        url:'/queue',issueCodes:['review'],page:location.href,labels:{settings:'Settings'}};
                    jQuery.ajaxTransport('+json', settings => {
                        if (settings.url !== '/?wc-ajax=update_order_review') return;
                        return {
                            send(headers, finish) {
                                if (settings.fixture !== null) finish(200, 'OK', {text:settings.fixture});
                            },
                            abort() {}
                        };
                    });
                }, consent);
                await page.addScriptTag({path:path.join(root,'assets/storefront.js')});
            }
            const request = (fixture, cancel) => page.evaluate(({fixture,cancel}) => {
                const xhr = jQuery.ajax({url:'/?wc-ajax=update_order_review',method:'POST',dataType:'json',fixture,
                    success:data => jQuery(document.body).trigger('updated_checkout',[data])});
                if (cancel) xhr.abort(cancel);
                return [xhr.status,xhr.statusText,xhr.state()];
            }, {fixture,cancel});
            const signals = () => page.evaluate(() => (window.dataLayer || []).filter(e => e[0] === 'event' &&
                /^(ux_review_|checkout_(issue_review|review_fixed|submit|interrupted))/.test(e[1])).map(e=>e[1]));
            const good = '{"result":"success"}', broken = '{"private-sentinel"';
            for (const consent of ['denied','granted']) {
                await open(consent);
                await request(broken);
                await request(good);
                assert.deepEqual(await signals(),[]);
            }
            for (const body of [broken,'{"result":"success","has_errors":true}','{"result":"failure"}','{"success":false}']) {
                await open('granted_v2');
                for (const cancel of ['abort','canceled']) await request(null,cancel);
                assert.deepEqual(await signals(),[]);
                assert.deepEqual(await request(body),[200,'OK',body === broken ? 'rejected' : 'resolved']);
                await request(body);
                assert.deepEqual(await signals(),['checkout_interrupted','checkout_issue_review','ux_review_failed']);
                await request(good);
                await request(good);
                const after = await signals();
                assert.equal(after.filter(k => /^ux_review_(fast|mid|slow)$/.test(k)).length,2);
                assert.equal(after.filter(k => k === 'checkout_review_fixed').length,1);
                assert(!after.includes('checkout_submit'));
                assert(!await page.evaluate(() => JSON.stringify(dataLayer).includes('private-sentinel')));
            }
            await open('granted_v2');
            for (let i=0; i<4; i++) await request(good);
            await request(broken);
            const capped = await signals();
            assert.equal(capped.filter(k => /^ux_review_(fast|mid|slow)$/.test(k)).length,3);
            assert.equal(capped.filter(k => k === 'ux_review_failed').length,1);
            await page.evaluate(() => window.lavkaAnalyticsConsent('denied'));
            await request(good);
            assert.deepEqual(await signals(),capped);
            assert.deepEqual(unexpected,[]);
            assert.deepEqual(errors,[]);
            await page.close();
            console.log(width+'px review outcomes, recovery, cancellation, consent and timing cap passed');
        }
    } finally { await browser.close(); }
})().catch(err => {console.error(err); process.exitCode = 1;});
