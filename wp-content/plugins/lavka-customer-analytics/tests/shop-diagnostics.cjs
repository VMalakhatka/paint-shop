/* Synthetic storefront navigation. Local HTML, blocked analytics, no payments. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');
const fs = require('node:fs');
const faults = fs.readFileSync(path.join(root,'assets/script-faults.js'),'utf8') +
    '(' + JSON.stringify({search:'plugins/paint-shop-ux/assets/catalog-search.js', item:'plugins/paint-shop-ux/assets/single-product.js'}) + ');';

(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [375,1280]) {
            const page = await browser.newPage({viewport:{width,height:750}});
            const errors = [], external = [];
            page.on('pageerror', e => errors.push(e.message));
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.hostname !== 'store.invalid') {
                    external.push(url.hostname);
                    return route.fulfill({contentType:'text/javascript',body:''});
                }
                if (!route.request().isNavigationRequest()) return route.fulfill({json:{success:true,data:{events:[]}}});
                return route.fulfill({contentType:'text/html',body:
                    '<form class="checkout"><button type="button" class="single_add_to_cart_button">Add</button>' +
                    '<button type="button" id="place_order">Order</button></form>' +
                    '<form onsubmit="return false"><input id="psu-catalog-search" value="sensitive"><button type="submit">Search</button></form>'});
            });
            async function visit(surface,events=[],extra={}) {
                await page.goto('https://store.invalid/shop/?key=sensitive',{waitUntil:'load'});
                await page.addScriptTag({content:faults});
                if (extra.earlyFault) await page.evaluate(() => {
                    const url = location.origin + '/wp-content/plugins/paint-shop-ux/assets/catalog-search.js?private=sensitive';
                    for (let n=0;n<3;n++) window.dispatchEvent(new ErrorEvent('error',{filename:url,error:new TypeError('sensitive')}));
                });
                await page.addScriptTag({path:process.env.WP_JQUERY || path.resolve(root,'../../../wp-includes/js/jquery/jquery.js')});
                await page.evaluate(({surface,events,extra}) => {
                    window.lavkaAnalyticsConfig = {id:'G-TEST1234', segment:'wholesale', surface, events, url:'/local-queue',
                        page:'https://store.invalid/shop/',labels:{allow:'Allow',deny:'Deny',settings:'Settings',message:'Allow?'},...extra};
                },{surface,events,extra});
                await page.addScriptTag({path:path.join(root,'assets/storefront.js')});
            }
            const metrics = () => page.evaluate(() => (window.dataLayer||[]).filter(e=>e[0]==='event' && e[1].startsWith('ux_')).map(e=>[e[1],e[2]]));
            const names = async () => (await metrics()).map(e=>e[0]);
            const fault = () => page.evaluate(() => {
                for (let i=0;i<2;i++) window.dispatchEvent(new ErrorEvent('error',{message:'sensitive',filename:'https://private.invalid/'}));
                window.dispatchEvent(new Event('unhandledrejection'));
            });
            await visit('catalog',[],{earlyFault:true});
            await fault(); assert.deepEqual(external,[]); assert.deepEqual(await names(),[]);
            await page.evaluate(() => {document.cookie = 'lca_consent=granted;Path=/';});
            await visit('checkout'); await fault();
            await page.evaluate(() => jQuery(document.body).trigger('psu_review_blocked'));
            assert.deepEqual(await names(),[], 'Old grant keeps legacy scope');
            await page.evaluate(() => window.lavkaAnalyticsConsent('granted'));
            await visit('item',[{name:'view_item',params:{}}],{earlyFault:true});
            await page.evaluate(() => {
                const event = new Event('unhandledrejection');
                event.reason = {name:'ReferenceError', stack:'fn@https://store.invalid/wp-content/plugins/paint-shop-ux/assets/single-product.js?private=sensitive:14:2'};
                window.dispatchEvent(event);
                const image = document.createElement('img');
                document.body.appendChild(image);
                image.dispatchEvent(new Event('error'));
                window.dispatchEvent(new ErrorEvent('error',{filename:'https://private.invalid/wp-content/plugins/paint-shop-ux/assets/catalog-search.js', error:{name:'sensitive'}}));
            });
            await fault();
            assert.deepEqual((await names()).filter(n=>n.startsWith('ux_jsd_')),[
                'ux_jsd_item_search_type','ux_jsd_item_item_reference','ux_jsd_item_external_error'
            ],'Early fault, Safari promise frame, cross-origin fallback, deduplication and cap');
            await page.locator('.single_add_to_cart_button').dblclick();
            await page.locator('#place_order').click();
            await page.evaluate(() => jQuery(document.body).trigger('psu_terms_blocked'));
            await page.locator('button[type=submit]').dblclick();
            await page.waitForTimeout(3200);
            let got=await names();
            assert.equal(got.filter(n=>n==='ux_js_item').length,1);
            assert.equal(got.filter(n=>n.startsWith('ux_load_')).length,1);
            for (const signal of ['repeat_add','quiet_add','repeat_search','quiet_search']) assert(got.includes('ux_'+signal),signal);
            assert(!got.includes('ux_quiet_checkout'));
            const json = JSON.stringify(await metrics());
            assert(!/sensitive|private\.invalid|stack|filename/.test(json));
            assert((await metrics()).every(e=>e[1].customer_segment==='wholesale'));
            await visit('catalog');
            await page.evaluate(() => {
                const script = document.createElement('script');
                script.type = 'application/json';
                script.src = '/wp-content/plugins/paint-shop-ux/assets/catalog-search.min.js?token=sensitive';
                document.body.appendChild(script);
                script.dispatchEvent(new Event('error'));
                document.getElementById('psu-catalog-search').form.setAttribute('aria-busy','true');
            });
            await page.locator('button[type=submit]').click();
            await page.waitForTimeout(3150);
            assert((await names()).includes('ux_jsd_catalog_search_load'));
            assert((await names()).includes('ux_search_wait') && !(await names()).includes('ux_quiet_search'));
            await visit('cart',[{name:'add_to_cart',params:{}},{name:'view_search_results',params:{search_empty:true}}],{filtered:true});
            await page.evaluate(() => {
                const request = (url,data,status=200,statusText='OK') => {
                    const xhr={status,statusText};
                    jQuery(document).trigger('ajaxSend',[xhr,{url,data}]);
                    jQuery(document).trigger('ajaxComplete',[xhr,{url,data}]);
                };
                for (let i=0;i<5;i++) request('/ajax','action=pc_cart_update_item&secret=sensitive');
                request('/ajax','action=pc_cart_update_item',403);
                request('/ajax','action=pc_cart_refresh_nonce');
                for (const code of ['recovered','recovered','cart_failed','manual','changed','private','adjusted']) {
                    document.dispatchEvent(new CustomEvent('pc_cart_diagnostic',
                        {detail:{code,product:981724,requested:387,accepted:302,note:'sensitive'}}));
                }
                request('/?wc-ajax=update_order_review','',0,'abort');
                request('/?wc-ajax=update_order_review','',500);
                request('/?wc-ajax=update_order_review','');
            });
            got=await names();
            assert.equal(got.filter(n=>n==='ux_cart_fast').length,3);
            assert.deepEqual(got.filter(n=>n.startsWith('ux_cart_') && n!=='ux_cart_fast'),
                ['ux_cart_watch','ux_cart_failed','ux_cart_retry','ux_cart_auto','ux_cart_unconfirmed','ux_cart_manual','ux_cart_reload']);
            assert(!/981724|requested|accepted|sensitive|ux_private/.test(JSON.stringify(await metrics())));
            for (const signal of ['item_add_fast','review_failed','review_fast','empty_filtered']) assert(got.includes('ux_'+signal),signal);
            await visit('checkout',[{name:'view_search_results',params:{search_empty:false}},{name:'begin_checkout',params:{items:[{item_id:'SAMPLE'}],currency:'UAH',value:55}}]);
            await page.evaluate(() => jQuery(document.body).trigger('psu_review_blocked').trigger('psu_review_blocked'));
            assert.equal((await names()).filter(e=>e==='ux_blocked_checkout').length,1);
            assert(!await page.evaluate(() => dataLayer.some(e=>e[1]==='checkout_submit')));
            await page.evaluate(() => jQuery('form.checkout').triggerHandler('checkout_place_order'));
            assert.equal(await page.evaluate(() => dataLayer.find(e=>e[1]==='add_shipping_info')[2].items[0].item_id),'SAMPLE');
            await page.evaluate(() => jQuery('form.checkout').triggerHandler('checkout_place_order_success',[{result:'success'}]));
            got=await names();
            for (const signal of ['search_recovered','add_checkout_fast','checkout_done_fast']) assert(got.includes('ux_'+signal),signal);
            await page.evaluate(() => sessionStorage.setItem('lca_ux_clock', JSON.stringify({segment:'wholesale', add:Date.now()-1900000})));
            await visit('checkout',[{name:'begin_checkout',params:{}}]);
            assert(!(await names()).some(n=>n.startsWith('ux_add_checkout_')));
            await page.locator('#place_order').click();
            await page.evaluate(() => window.lavkaAnalyticsConsent('denied'));
            const stopped = await names();
            await page.evaluate(() => jQuery(document.body).trigger('psu_review_blocked'));
            await fault();
            assert.equal(await page.evaluate(()=>sessionStorage.getItem('lca_ux_clock')),null);
            assert.deepEqual(await names(),stopped);
            await visit('cart');
            await page.evaluate(()=>window.lavkaAnalyticsConsent('granted'));
            await page.evaluate(()=>window.lavkaAnalyticsConsent('denied'));
            const paused=await names();
            await fault();
            await page.evaluate(()=>document.dispatchEvent(new CustomEvent('pc_cart_diagnostic',{detail:{code:'manual'}})));
            assert.deepEqual(await names(),paused);
            await visit('other'); await fault(); assert.deepEqual(await names(),[]);
            await page.evaluate(() => window.lavkaAnalyticsConsent('granted'));
            await visit('checkout',[],{receipt:true}); await fault(); assert.deepEqual(await names(),[]);
            assert.deepEqual(errors,[]);
            assert(external.every(domain=>domain==='www.googletagmanager.com'));
            await page.close();
            console.log(width+'px diagnostics, consent, redaction, stage timing and limits passed');
        }
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
