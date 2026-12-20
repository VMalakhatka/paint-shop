/* Isolated tab, no external traffic or real diagnostics. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        const page = await browser.newPage({viewport:{width:390,height:800}});
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.route('**/*', route => route.fulfill(route.request().isNavigationRequest()
            ? {contentType:'text/html',body:'<main>Fixture</main>'} : {body:''}));
        await page.goto('https://store.invalid/cart/');
        await page.evaluate(() => {
            document.cookie='lca_consent=granted_v2;Path=/';
            document.cookie='lca_support=allow2;Path=/';
            window.lavkaAnalyticsConfig={surface:'cart',events:[],url:'/ajax',id:'G-TEST1234',segment:'retail',
                journalNonce:'only-local',journalRetry:true,labels:{allow:'Allow',deny:'Refuse',support:'Support',settings:'Preferences'}};
            window.calls={};
            window.fetch=async (url,options) => {
                const data=Object.fromEntries(options.body);
                if (data.action!=='lca_issue') return Response.json({success:true,data:{events:[]}});
                const attempts=calls[data.product_id]??=[];
                attempts.push(data);
                if (data.product_id==='1') return Response.json({success:true});
                if (data.product_id==='2') return new Response(null,{status:429});
                if (data.product_id==='3') return new Response(null,{status:403});
                if (data.product_id==='4') return new Response(null,{status:503});
                if (attempts.length===1) {
                    if (data.product_id==='5') return new Response('{');
                    if (data.product_id==='6') return new Response(null,{status:500});
                    throw new TypeError('Simulated network interruption');
                }
                return Response.json({success:true});
            };
            window.issue = product => document.dispatchEvent(new CustomEvent('pc_cart_diagnostic',
                {detail:{code:'adjusted',product,requested:4,accepted:2}}));
        });
        await page.addScriptTag({path:path.resolve(__dirname,'../assets/storefront.js')});
        await page.evaluate(()=>{
            for(let i=1;i<=7;i++) issue(i);
            lavkaAnalyticsConfig.journalRetry=false;
            issue(8);
            lavkaAnalyticsConfig.journalRetry=true;
        });
        await page.waitForTimeout(2300);
        const calls=await page.evaluate(()=>window.calls);
        assert.deepEqual(Object.values(calls).map(a=>a.length),[1,1,1,2,2,2,2,1]);
        assert.equal(calls[8][0].delivery_id,undefined,'Unmigrated server gets one legacy request');
        const ids = new Set();
        for (let i=1;i<=7;i++) {
            assert.match(calls[i][0].delivery_id,/^[0-9a-f]{32}$/);
            ids.add(calls[i][0].delivery_id);
            if(calls[i].length>1) assert.deepEqual(calls[i][0],calls[i][1],'Replay payload unchanged');
        }
        assert.equal(ids.size,7);
        assert.equal(await page.evaluate(ids=>ids.some(k=>JSON.stringify([dataLayer,sessionStorage,localStorage,document.cookie]).includes(k)),[...ids]),false);
        await page.evaluate(()=>{
            issue(9);
            window.lavkaAnalyticsConsent('granted',false);
            window.lavkaAnalyticsConsent('granted',true);
            issue(10);
            document.cookie='lca_support=allow1;Path=/';
        });
        await page.waitForTimeout(1250);
        await page.evaluate(()=>{
            issue(11);
            window.dispatchEvent(new Event('pagehide'));
        });
        await page.waitForTimeout(1250);
        assert.deepEqual(await page.evaluate(()=>[9,10,11].map(k=>calls[k].length)),[1,1,1],
            'No replay after consent withdrawal, scope reduction or leaving the page');
        assert.deepEqual(errors,[]);
        console.log('Issue delivery acknowledgements, retry bounds, scope and withdrawal passed');
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
