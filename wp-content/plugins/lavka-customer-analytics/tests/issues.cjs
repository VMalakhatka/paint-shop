/* Offline opt-in and cart -> checkout correlation. Block every external request. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '..');
(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [390,1280]) {
            const page = await browser.newPage({viewport:{width,height:820}});
            const journal = [], errors = [];
            page.on('pageerror', e=>errors.push(e.message));
            await page.route('**/*', route=>{
                const r=route.request();
                if (r.isNavigationRequest()) return route.fulfill({contentType:'text/html',body:
                    r.url().endsWith('/cart') ? '<main>Cart</main>' : '<form class="checkout"><div class="woocommerce-NoticeGroup-checkout"><li data-lca-issue="city">private@example.invalid</li></div></form>'});
                if (r.url().includes('gtag/js')) return route.fulfill({body:''});
                const data = Object.fromEntries(new URLSearchParams(r.postData()));
                if (data.action==='lca_issue') journal.push(data);
                return route.fulfill({json:{success:true,data:{events:[]}}});
            });
            async function open(surface) {
                await page.goto('https://store.invalid/'+surface);
                await page.addScriptTag({path:process.env.WP_JQUERY || path.resolve(root,'../../../wp-includes/js/jquery/jquery.js')});
                await page.evaluate(surface=>{
                    window.lavkaAnalyticsConfig={surface,events:[],url:'/ajax',id:'G-TEST1234',segment:'retail',
                        journalNonce:'only-local',labels:{allow:'Allow',deny:'Refuse',support:'Local support',earlierSupport:'Earlier consent active',message:'Analytics',settings:'Preferences'}};
                    if (surface==='cart') document.cookie='lca_consent=granted_v2;Path=/';
                },surface);
                await page.addScriptTag({path:path.join(root,'assets/storefront.js')});
            }
            const adjustment=()=>page.evaluate(()=>document.dispatchEvent(new CustomEvent('pc_cart_diagnostic',
                {detail:{code:'adjusted',product:42,requested:25,accepted:20,email:'private@example.invalid'}})));
            await open('cart');
            await adjustment();
            await page.evaluate(()=>{document.cookie='lca_support=allow1;Path=/';});
            await page.locator('.lca-preferences').click();
            assert.equal(await page.getByText('Earlier consent active').count(),1);
            const check=page.locator('.lca-support input');
            assert.equal(await check.isChecked(),false);
            await check.check();
            await page.getByText('Allow',{exact:true}).click();
            assert.equal(journal.length,0);
            const wait=()=>page.waitForResponse(r=>r.request().postData()?.includes('action=lca_issue'),{timeout:3000});
            await Promise.all([wait(),adjustment()]);
            assert.equal(journal.length,1);
            const flow = journal[0].lca_flow;
            assert.match(flow,/^[0-9a-f]{32}$/);
            assert.deepEqual([journal[0].product_id,journal[0].requested,journal[0].accepted],['42','25','20']);
            assert.equal(JSON.stringify(journal).includes('private'),false);
            assert.equal(await page.evaluate(()=>JSON.stringify(dataLayer).includes('adjusted')),false);
            await open('checkout');
            const input=page.locator('input[name="lca_flow"]');
            assert.equal(await input.inputValue(),flow);
            const issue=()=>page.evaluate(()=>jQuery(document.body).trigger('checkout_error').length);
            await Promise.all([wait(),issue()]);
            assert.equal(journal[1].code,'city');
            assert.equal(journal[1].lca_flow,flow);
            assert.equal(JSON.stringify(journal).includes('private'),false);
            assert.equal(await page.evaluate(f=>JSON.stringify(dataLayer).includes(f),flow),false);
            await page.evaluate(()=>{jQuery('form.checkout').triggerHandler('checkout_place_order_success',[{result:'success'}]);});
            assert.equal(await input.count(),0);
            await Promise.all([wait(),issue()]);
            assert.notEqual(journal[2].lca_flow,flow);
            await page.evaluate(()=>{
                sessionStorage.setItem('lca_flow','a'.repeat(32)+'.'+(Date.now()-1800001));
                jQuery('form.checkout').triggerHandler('checkout_place_order');
            });
            assert.equal(await input.count(),0);
            await page.locator('.lca-preferences').click();
            await check.uncheck();
            await page.getByText('Allow',{exact:true}).click();
            assert.equal(await input.count(),0);
            await page.evaluate(()=>{
                jQuery('form.checkout').triggerHandler('checkout_place_order_success',[{result:'success'}]);
                jQuery(document.body).trigger('psu_terms_blocked');
            });
            await issue();
            assert.equal(await page.evaluate(()=>sessionStorage.getItem('lca_flow')),null);
            assert.equal(journal.length,3);
            // A previous analytics-only observation must not suppress a new incident
            // after separate opt-in. The original observation must never be replayed.
            await page.evaluate(()=>window.lavkaAnalyticsConsent('granted',true));
            assert.equal(await input.count(),0,'No historical issue on opt-in');
            await Promise.all([wait(),issue()]);
            await issue();
            assert.equal(journal[3].code,'city');
            assert.notEqual(journal[3].lca_flow,journal[2].lca_flow);
            assert.equal(await page.evaluate(()=>dataLayer.filter(e=>e[1]==='checkout_issue_city').length),3,
                'GA deduplication is independent of support permission');
            // With cookies but unavailable tab storage, correlate within this document only.
            await page.evaluate(()=>{
                window.lavkaAnalyticsConsent('denied');
                Object.defineProperty(window,'sessionStorage',{get(){throw new DOMException('disabled','SecurityError');}});
                window.lavkaAnalyticsConsent('granted',true);
            });
            await Promise.all([wait(),issue()]);
            const inMemory=await input.inputValue();
            await Promise.all([wait(),page.evaluate(()=>{jQuery('form.checkout').triggerHandler('checkout_place_order');})]);
            assert.equal(await input.inputValue(),inMemory);
            assert.deepEqual(journal.slice(3).map(e=>e.code),['city','city','retry']);
            assert.equal(journal[4].lca_flow,inMemory);
            assert.equal(journal[5].lca_flow,inMemory);
            await page.evaluate(()=>window.lavkaAnalyticsConsent('granted',false));
            assert.equal(await input.count(),0);
            assert.equal(await page.evaluate(f=>JSON.stringify(dataLayer).includes(f),inMemory),false);
            assert.deepEqual(errors,[]);
            await page.close();
            console.log(width+'px support consent, withdrawal, correlation and isolation passed');
        }
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
