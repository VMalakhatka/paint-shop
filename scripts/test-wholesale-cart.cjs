// Offline integration: responses come from the real PHP allocation and cart callbacks.
// External analytics, the Woo database, the order endpoint and payment are never used.
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '..');
const fixture = JSON.parse(execFileSync('php', [path.join(__dirname,'tests/wholesale-cart.php'),'--json'], {encoding:'utf8'}));
const guard = fs.readFileSync(path.join(root,'wp-content/mu-plugins/pc-cart-guard.php'),'utf8');
const plugin = path.join(root,'wp-content/plugins/lavka-customer-analytics');
const html = `<!doctype html><meta name="viewport" content="width=device-width">
<style>.checkout-button{display:block;padding:18px}body{margin:12px}footer{min-height:100vh}</style>
<body class="woocommerce-cart"><main><div class="woocommerce">
<form class="woocommerce-cart-form" method="post"><table class="cart"><tbody>${fixture.rows}</tbody></table>
<button type="submit" name="update_cart">Update</button></form>
<div class="cart-collaterals">${fixture.totals}</div></div></main><footer></footer></body>`;
async function test(browser, width) {
    const page = await browser.newPage({viewport:{width,height:844}});
    page.setDefaultTimeout(7500);
    const errors=[], calls=[], unexpected=[];
    let release;
    const gate = new Promise(resolve=>{ release=resolve; });
    page.on('pageerror',e=>errors.push(e.message));
    await page.route('**/*',async route=>{
        const req=route.request();
        if (req.url()==='https://cart.test/' && req.method()==='GET') return route.fulfill({contentType:'text/html',body:html});
        const data=Object.fromEntries(new URLSearchParams(req.postData()));
        if (req.url()!=='https://cart.test/ajax' || data.action!=='pc_cart_update_item') {
            unexpected.push(req.url()); return route.abort();
        }
        const index=calls.length;
        calls.push([data.cart_item_key,Number(data.quantity)]);
        if(index===0) await gate;
        return route.fulfill({json:{success:true,data:fixture.updates[index]}});
    });
    await page.goto('https://cart.test/');
    await page.addStyleTag({path:path.join(root,'wp-content/plugins/paint-shop-ux/assets/cart-layout.css')});
    await page.addStyleTag({content:guard.match(/\$css = '([\s\S]*?)';/)[1]});
    await page.addStyleTag({path:path.join(plugin,'assets/consent.css')});
    await page.addScriptTag({path:process.env.WP_JQUERY || path.join(root,'wp-includes/js/jquery/jquery.min.js')});
    await page.evaluate(()=>{
        window.wc_cart_params = {wc_ajax_url:'/?wc-ajax=%%endpoint%%'};
        window.pcCartGuardUpdate={ajaxUrl:'/ajax',nonce:'test',updating:'Updating',continuing:'Continuing'};
        window.lavkaAnalyticsConfig={surface:'cart',events:[],segment:'wholesale',id:'G-TEST1234',url:'/analytics',
            journalNonce:'test',labels:{message:'Дозволити аналітику покупок, швидкості, помилок і повторних натискань?',
                support:'Додатково дозволити магазину протягом 14 днів пов’язувати проблеми з обліковим записом і замовленням.',
                allow:'Дозволити аналітику',deny:'Відмовитися від аналітики',settings:'Налаштування аналітики'}};
        window.transitions=0;
        window.addEventListener('hashchange',()=>window.transitions++);
    });
    await page.addScriptTag({path:process.env.WP_WOO_CART || path.join(root,'wp-content/plugins/woocommerce/assets/js/frontend/cart.js')});
    await page.addScriptTag({content:guard.match(/<<<'JS'\n([\s\S]*?)\nJS/)[1]});
    await page.addScriptTag({path:path.join(plugin,'assets/storefront.js')});
    await page.evaluate(()=>new Promise(resolve=>jQuery(resolve)));
    const checkout=page.locator('.checkout-button');
    const verifyLayout=async()=>{
        assert.equal(await page.locator('.lca-consent').count(),1);
        assert.equal(await page.locator('.lca-preferences').count(),1);
        assert.equal(await page.locator('.lca-support input').isChecked(),false);
        assert.equal(await page.locator('form .lca-consent, .cart_totals .lca-preferences').count(),0);
        const ok=await checkout.evaluate(button=>{
            const controls=[...document.querySelectorAll('.lca-consent,.lca-preferences')];
            if (document.documentElement.scrollWidth>innerWidth ||
                controls.some(e=>getComputedStyle(e).position!=='static'||e.getBoundingClientRect().top<button.getBoundingClientRect().bottom)) return false;
            return [0.2,0.5,0.81,0.93].every(f=>{
                scrollBy(0,button.getBoundingClientRect().top-innerHeight*f);
                const r=button.getBoundingClientRect();
                return [0.15,0.5,0.85].every(x=>button.contains(document.elementFromPoint(r.left+x*r.width,r.top+r.height/2)));
            });
        });
        assert(ok,'Consent controls must not cover checkout at any tested scroll position');
    };
    await verifyLayout();
    for(const {cart_item_key:key,quantity} of fixture.updates) {
        const input=page.locator('[data-cart-item-key="'+key+'"]');
        await input.fill(String(quantity));
        await input.press('Enter');
    }
    await checkout.click();
    assert.equal(await page.evaluate(()=>location.hash),'');
    assert.equal(await page.locator('.pc-cart-wait').innerText(),'Continuing');
    assert.deepEqual(calls,[['p1',9]]);
    release();
    await page.waitForFunction(()=>window.transitions===1);
    assert.deepEqual(calls,[['p1',9],['p60',8],['p119',1],['p120',7]]);
    assert.equal(await page.locator('.cart_item').count(),120);
    assert.equal(await page.locator('.cart_totals output').innerText(),'7210');
    for (const [key,label] of [['p1','OPT — 2, Kyiv — 3, Odesa — 4'],['p60','Kyiv — 3, Odesa — 5'],
        ['p119','OPT — 1'],['p120','Kyiv — 3, Odesa — 4']]) {
        assert.equal(await page.locator('tr:has([data-cart-item-key="'+key+'"]) dd').innerText(),label);
    }
    await verifyLayout();
    assert.equal(await page.evaluate(()=>location.hash),'#checkout');
    assert.deepEqual(unexpected,[]);
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(width+'px wholesale: 120 rows, 3 warehouses, four serialized edits, one checkout, no overlap or telemetry OK');
}
(async()=>{
    const browser=await chromium.launch({channel:'chrome',headless:true});
    try {for(const width of [390,320,768,1280]) await test(browser,width);}
    finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
