/* Synthetic storefront, complete network isolation. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [390,1280]) {
            const page = await browser.newPage({viewport:{width,height:800}});
            const errors=[];
            page.on('pageerror', e=>errors.push(e.message));
            await page.route('**/*', route=>route.fulfill(route.request().isNavigationRequest()
                ? {contentType:'text/html',body:'<main>Fixture</main>'}:{body:''}));
            await page.goto('https://store.invalid/shop/');
            await page.addScriptTag({path:process.env.WP_JQUERY || path.resolve(__dirname,'../../../../wp-includes/js/jquery/jquery.js')});
            await page.evaluate(()=>{
                window.lavkaAnalyticsConfig={surface:'catalog',delivery:true,events:[],id:'G-TEST1234',
                    nonce:'test',page:'https://store.invalid/shop/',url:'/ajax',segment:'retail',
                    labels:{allow:'Allow',deny:'Refuse',settings:'Preferences',message:'Analytics?'}};
                document.cookie='lca_consent=granted_v2;Path=/';
                window.calls=[];
                window.fetch=async (url,options)=>{
                    const data=Object.fromEntries(options.body);
                    calls.push(data);
                    switch (calls.length) {
                        case 1:throw new TypeError('network');
                        case 3:return new Response('{');
                        case 5:return new Response(null,{status:403});
                        case 6:case 7:case 8:return new Response(null,{status:503});
                    }
                    return Response.json({success:true,data:{receipt:'c'.repeat(32),events:[
                        {id:'stable',name:'add_to_cart',params:{currency:'UAH',value:5,items:[]}}
                    ]}});
                };
            });
            await page.addScriptTag({path:path.resolve(__dirname,'../assets/storefront.js')});
            const waitForCount=n=>page.waitForFunction(n=>calls.length>=n,n,{timeout:3500});
            const change=()=>page.evaluate(()=>{jQuery(document.body).trigger('added_to_cart');});
            await waitForCount(2);
            await page.waitForFunction(()=>sessionStorage.getItem('lca_received')?.startsWith('c'.repeat(32)+'.'));
            await change();
            await waitForCount(4);
            await page.waitForTimeout(100);
            await change();
            await waitForCount(5);
            await page.waitForTimeout(1150);
            assert.equal(await page.evaluate(()=>calls.length),5,'No 403 retry');
            await change();
            await waitForCount(7);
            await page.waitForTimeout(1150);
            assert.equal(await page.evaluate(()=>calls.length),7,'Retry is bounded');
            await change();
            await waitForCount(8);
            await page.evaluate(()=>window.lavkaAnalyticsConsent('denied'));
            await page.waitForTimeout(1100);
            const [calls, events, ack]=await page.evaluate(()=>[window.calls,
                dataLayer.filter(e=>e[0]==='event'&&e[1]==='add_to_cart').length,sessionStorage.getItem('lca_received')]);
            assert.equal(calls.length,9,'Only the withdrawal request, no retry after opt-out');
            assert.equal(ack,null);
            assert.equal(events,1,'Duplicate suppressed');
            assert(!calls[8].batch && !calls[8].received);
            assert(calls.every(r=>r.action==='lca_events'),'No cart mutations');
            for (const i of [0,2,5]) {
                assert.match(calls[i].batch,/^[a-f0-9]{32}$/);
                assert.deepEqual(calls[i+1],{...calls[i],retry:'1'});
            }
            assert.notEqual(calls[0].batch,calls[2].batch);
            assert.equal(calls[2].received,'c'.repeat(32));
            assert.deepEqual(errors,[]);
            await page.close();
            console.log(width+'px queue retries, receipt, duplicate suppression and withdrawal passed');
        }
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
