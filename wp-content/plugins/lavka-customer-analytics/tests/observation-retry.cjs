/* Synthetic responses only. Verify a retry carries the right counters and nothing is sent on withdrawal. */
const assert=require('node:assert/strict');
const path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE || 'playwright');
(async()=>{
    const browser=await chromium.launch({channel:'chrome',headless:true});
    try {
        await Promise.all(['network','lost-json','write-failed','withdrawn','denied'].map(async mode=>{
            const page=await browser.newPage({viewport:{width:390,height:844}});
            const errors=[];
            page.on('pageerror',e=>errors.push(e.name));
            await page.route('**/*',r=>r.fulfill(r.request().isNavigationRequest()
                ? {contentType:'text/html',body:'<main><form class="checkout"></form></main>'}:{body:''}));
            await page.goto('https://store.invalid/checkout/');
            await page.addScriptTag({path:process.env.WP_JQUERY || path.resolve(__dirname,'../../../../wp-includes/js/jquery/jquery.js')});
            await page.evaluate(mode=>{
                window.lavkaAnalyticsConfig={surface:'checkout',delivery:true,events:[],id:'G-TEST1234',
                    nonce:'test',page:'https://store.invalid/checkout/',url:'/ajax',segment:'retail',
                    observation:'checkout_open.test',labels:{allow:'Allow',deny:'Refuse',settings:'Preferences',message:'Analytics?'}};
                window.calls=[];
                window.fetch=async (url,options)=>{
                    calls.push(Object.fromEntries(options.body));
                    if (mode==='network' && calls.length===1) throw new TypeError('offline');
                    if (mode==='lost-json' && calls.length===1) return new Response('{');
                    return Response.json({success:true,data:{observation_saved:mode!=='network'&&mode!=='lost-json'?false:true,
                        events:calls.length===1 ? [{id:'cart',name:'add_to_cart',params:{currency:'UAH',value:5,items:[]}}] : []}});
                };
            },mode);
            await page.addScriptTag({path:path.resolve(__dirname,'../assets/storefront.js')});
            await page.locator('.lca-actions button').nth(mode==='denied'?1:0).click();
            if(mode==='withdrawn')await page.evaluate(()=>window.lavkaAnalyticsConsent('denied'));
            await page.waitForTimeout(2060);
            const calls=await page.evaluate(()=>window.calls);
            assert.deepEqual(errors,[]);
            assert.equal(calls.length,mode==='denied'?0:2,mode+' bounded requests');
            if(mode!=='denied'){
                assert.equal(calls[0].grant_saved,'1');
                assert.equal(calls[0].observation,'checkout_open.test');
                if(mode==='withdrawn') assert.deepEqual(calls[1],{action:'lca_events',nonce:'test'});
                else {
                    assert.match(calls[0].batch,/^[a-f0-9]{32}$/);
                    assert.deepEqual(calls[1],{...calls[0],retry:'1',...(mode==='write-failed'?{observation_only:'1'}:{})});
                }
            }
            if(mode==='write-failed')assert.equal(await page.evaluate(()=>dataLayer.filter(r=>r[1]==='add_to_cart').length),1);
            await page.close();
            console.log('PASS '+mode);
        }));
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
