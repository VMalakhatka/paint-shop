/* Offline integration with PHP-built responses and the classic Woo success/redirect branch. */
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');
const data = JSON.parse(execFileSync('php',[path.join(__dirname,'order-events.php'),'--json'],{encoding:'utf8'}));
const root = path.resolve(__dirname,'..');
const woo = fs.readFileSync(process.env.WP_WOO_CHECKOUT || path.join(root,'../woocommerce/assets/js/frontend/checkout.js'),'utf8');
const branch = woo.match(/if \(\s*'success' === result\.result &&\s*\$form\.triggerHandler\([\s\S]*?\n\s*} else if \( 'failure' === result\.result/);
assert(branch,'Review the WooCommerce success branch before updating this test');
const success = branch[0].split(' else if')[0];
async function run(browser,width) {
    const page = await browser.newPage({viewport:{width,height:800}});
    page.setDefaultTimeout(4500);
    const errors=[], sent=[];
    let next=[], calls=0;
    page.on('pageerror', e=>errors.push(e.message));
    await page.route('**/*',async route=>{
        const req=route.request(), url = new URL(req.url());
        if (req.isNavigationRequest()) return route.fulfill({contentType:'text/html',body:
            url.pathname==='/checkout/' ? '<form class="checkout"><input name="payment_method" type="radio" checked value="wayforpay"></form>' : '<main>OK</main>'});
        if (url.hostname==='www.googletagmanager.com') return route.fulfill({contentType:'application/javascript',body:'window.tagTestReady=true;'});
        if (url.pathname==='/ajax') {
            assert(!req.headers().referer,'Do not send a receipt key as referrer');
            calls++;
            return route.fulfill({json:{success:true,data:next.shift()||{events:[]}}});
        }
        throw new Error('Unexpected request');
    });
    async function open(pathname, events=[], receipt=false) {
        await page.goto('https://store.invalid'+pathname);
        await page.addScriptTag({path:process.env.WP_JQUERY || path.resolve(root,'../../../wp-includes/js/jquery/jquery.min.js')});
        await page.evaluate(({events,receipt})=>{
            window.lavkaAnalyticsConfig={id:'G-TEST1234',segment:'wholesale',url:'/ajax',events,receipt,
                page:receipt?'https://store.invalid/analytics/order-receipt/':'https://store.invalid/checkout/',
                labels:{settings:'Settings',message:'Analytics?',allow:'Allow',deny:'Refuse',close:'Close',customize:'Customize'}};
            document.cookie='lca_consent=granted_v2;Path=/';
            window.gtag=(...args)=>{
                if (args[0]==='event' && ['purchase','payment_confirmed'].includes(args[1])) {
                    const log=JSON.parse(sessionStorage.getItem('test')||'[]');
                    log.push([args[1],args[2]]);
                    sessionStorage.setItem('test',JSON.stringify(log));
                }
            };
        },{events,receipt});
        const flushed=page.waitForResponse(r=>r.url().endsWith('/ajax'));
        await page.addScriptTag({path:path.join(root,'assets/storefront.js')});
        await flushed;
        await page.waitForFunction(()=>window.tagTestReady);
        await page.waitForTimeout(60);
    }
    const log=()=>page.evaluate(()=>JSON.parse(sessionStorage.getItem('test')||'[]'));
    async function redirect(result) {
        await page.evaluate(({success,result})=>{
            const checkout = new Function('$form','result','wc_checkout_form',success);
            checkout(jQuery('form.checkout'),result,{});
        },{success,result});
        await page.waitForURL(result.redirect);
    }
    await open('/checkout/');
    await page.evaluate(result=>{
        const checkout=jQuery('form.checkout');
        for (const invalid of [{...result,result:'failure'}, {...result,order_id:61},{result:'success'}])
            checkout.triggerHandler('checkout_place_order_success',[invalid]);
    },data.result);
    assert.deepEqual(await log(),[]);
    data.result.lca_purchase.unexpected='private';
    data.result.lca_purchase.items[0].note='private';
    await redirect(data.result);
    assert.equal(await page.evaluate(()=>typeof window.gtag),'undefined','No tag on the account');
    assert.deepEqual((await log()).map(v=>v[0]),['purchase']);
    next=[data.recover];
    await open('/catalog/');
    assert.equal((await log()).length,1,'Recovery does not duplicate the checkout event');
    await open('/checkout/');
    await redirect(data.cardResult);
    await page.goto('https://store.invalid/return/');
    assert.deepEqual((await log()).map(v=>v[0]),['purchase','purchase'],'No payment on bank redirect');
    next=[data.first,data.late];
    const before=calls;
    await open('/checkout/order-received/?key=private',data.first.events,true);
    await page.waitForFunction(()=>JSON.parse(sessionStorage.getItem('test')).length===3,null,{timeout:8500});
    assert.equal(calls,before+2,'One extra request for a late notification');
    await open('/checkout/order-received/?key=private',data.early,true);
    sent.push(...await log());
    assert.deepEqual(sent.map(([name,p])=>[name,p.transaction_id,p.value]),
        [['purchase','woo-50',40],['purchase','woo-60',40],['payment_confirmed','woo-60',50]]);
    assert(!/private|folio_checkout_order|bank.invalid|my-account|reference|key=/.test(JSON.stringify(sent)));
    await open('/checkout/');
    await page.evaluate(()=>window.lavkaAnalyticsConsent('denied'));
    const declined={...data.result,order_id:70,lca_purchase:{...data.result.lca_purchase,transaction_id:'woo-70'}};
    await redirect(declined);
    assert.equal((await log()).length,3,'No checkout events after withdrawal');
    await open('/checkout/');
    await page.evaluate(()=>{window.gtag=()=>{throw new Error('Unreachable tag');};});
    await redirect(declined);
    assert.deepEqual(errors,[],'Tag failures cannot break Woo navigation');
    console.log(width+'px: real Woo redirect, no account tag, split, payment, recovery, dedup and withdrawal passed');
    await page.close();
}
(async()=>{
    const browser=await chromium.launch({channel:'chrome',headless:true});
    try { for (const width of [390,1280]) await run(browser,width); }
    finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
