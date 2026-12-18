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
const switcher = fs.readFileSync(path.join(root,'wp-content/plugins/paint-core/inc/header-allocation-switcher.php'),'utf8')
    .match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace('<?php echo wp_json_encode($nonce); ?>','"test"')
    .replace('<?php echo wp_json_encode($ajax_u); ?>','"/pref"')
    .replace('<?php echo wp_json_encode($multiple); ?>','true');
const plugin = path.join(root,'wp-content/plugins/lavka-customer-analytics');
const html = `<!doctype html><meta name="viewport" content="width=device-width">
<style>.checkout-button{display:block;padding:18px}body{margin:12px}footer{min-height:100vh}</style>
<body class="woocommerce-cart"><main><div class="woocommerce">
<form class="woocommerce-cart-form" action="/update" method="post"><table class="cart woocommerce-cart-form__contents"><tbody>${fixture.rows}</tbody></table>
<button type="submit" name="update_cart">Update</button></form>
<div class="cart-collaterals">${fixture.totals}</div></div></main><footer></footer></body>`;
async function test(browser, width) {
    const page = await browser.newPage({viewport:{width,height:844}});
    page.setDefaultTimeout(7500);
    const errors=[], calls=[], unexpected=[];
    const requests=[], journal=[];
    const optIn = width===390 || width===1280;
    let allowed=false;
    let selected=33, release;
    const gate = new Promise(resolve=>{ release=resolve; });
    page.on('pageerror',e=>errors.push(e.message));
    await page.route('**/*',async route=>{
        const req=route.request();
        if (req.url()==='https://cart.test/' && req.method()==='GET') return route.fulfill({contentType:'text/html',body:html});
        const data=Object.fromEntries(new URLSearchParams(req.postData()));
        if (allowed && req.url().includes('googletagmanager.com/gtag/js')) return route.fulfill({body:''});
        if (allowed && req.url()==='https://cart.test/analytics') {
            if (data.action==='lca_issue') journal.push(data);
            return route.fulfill({json:{success:true,data:{events:[]}}});
        }
        if (req.url()==='https://cart.test/pref') {
            const changed=data.action==='pc_set_alloc_pref' && selected!==Number(data.term_id);
            if (data.action==='pc_set_alloc_pref') selected=Number(data.term_id);
            requests.push([data.action,selected,data.mode]);
            return route.fulfill({json:{success:true,data:{warehouse_changed:changed,mode_changed:false}}});
        }
        if (req.url()==='https://cart.test/update') {
            requests.push(['form',selected,data['cart[p8][qty]']]);
            const next=selected===22 ? fixture.switched : fixture.single;
            return route.fulfill({contentType:'text/html',body:html.replace(fixture.rows,next.rows).replace(fixture.totals,next.totals)});
        }
        if (req.url()!=='https://cart.test/ajax' || data.action!=='pc_cart_update_item') {
            unexpected.push(req.url()); return route.abort();
        }
        const index=calls.length;
        calls.push([data.cart_item_key,Number(data.quantity)]);
        if(index===0) await gate;
        const replies=[...fixture.updates,fixture.single.stale,fixture.single.removed];
        if (index===fixture.updates.length) await new Promise(resolve=>setTimeout(resolve,300));
        return route.fulfill({json:{success:true,data:replies[index]}});
    });
    await page.goto('https://cart.test/');
    await page.addStyleTag({path:path.join(root,'wp-content/plugins/paint-shop-ux/assets/cart-layout.css')});
    await page.addStyleTag({content:guard.match(/\$css = '([\s\S]*?)';/)[1]});
    await page.addStyleTag({path:path.join(plugin,'assets/consent.css')});
    await page.addScriptTag({path:process.env.WP_JQUERY || path.join(root,'wp-includes/js/jquery/jquery.min.js')});
    await page.evaluate(()=>{
        jQuery.fn.block=jQuery.fn.unblock=function(){return this;};
        jQuery.scroll_to_notices=()=>{};
        window.wc_cart_params = {wc_ajax_url:'/?wc-ajax=%%endpoint%%'};
        window.pcCartGuardUpdate={ajaxUrl:'/ajax',nonce:'test',updating:'Updating',continuing:'Continuing'};
        window.lavkaAnalyticsConfig={surface:'cart',events:[],segment:'wholesale',id:'G-TEST1234',url:'/analytics',
            journalNonce:'test',labels:{message:'Дозволити Google Analytics аналізувати пошук, покупки й помилки? Ваш вибір не впливає на замовлення.',
                support:'Додатково дозволити магазину протягом 14 днів пов’язувати проблеми з обліковим записом і замовленням.',
                allow:'Дозволити аналітику',deny:'Відмовитися від аналітики',customize:'Налаштувати',close:'Закрити без змін',settings:'Налаштування аналітики'}};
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
            const controls=[...document.querySelectorAll('.lca-consent,.lca-preferences:not([hidden])')];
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
    await page.evaluate(message=>{
        window.pcCartGuardUpdate.warehouse=message;
        history.replaceState(null,'','/');
        document.querySelector('main').insertAdjacentHTML('afterbegin','<select id="pc-slu-mode"><option value="single">Лише обраний склад</option></select> <select id="pc-slu-location"><option value="33">ОПТ</option><option value="22">Одеса</option></select>');
    },fixture.single.message);
    await page.addScriptTag({content:switcher});
    const refresh=async cart=>page.evaluate(({rows,totals})=>{
        jQuery('.woocommerce-cart-form tbody').html(rows);
        jQuery('.cart_totals').replaceWith(totals);
        jQuery(document.body).trigger('updated_wc_div');
    },cart);
    const qty=page.locator('[data-cart-item-key="p8"]');
    const warning=page.locator('#pc-stock-p8');
    const summary=page.locator('.pc-cart-stock-summary');
    const checkBlocked=async()=>{
        assert.equal(await qty.inputValue(),'4');
        assert.equal(await qty.isDisabled(),true);
        assert.equal(await warning.count(),1);
        assert.equal(await warning.innerText(),fixture.single.message);
        assert.equal(await qty.getAttribute('aria-describedby'),'pc-stock-p8');
        assert.equal(await checkout.count(),0);
        assert.equal(await page.locator('.pc-cart-adjustment,.pc-cart-problem,.pc-cart-wait').count(),0);
        assert.equal(await page.evaluate(()=>new FormData(document.querySelector('form')).has('cart[p8][qty]')),false);
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
    };
    // A positive edit on a now stale cart cannot cause a deletion or a queued checkout.
    await refresh(fixture.switched);
    if (width===1280) {
        // With existing permission, detect a newly unavailable row on a totals-only update.
        allowed=true;
        await page.locator('.lca-links button').click();
        await page.locator('.lca-support input').check();
        await page.getByText('Дозволити аналітику',{exact:true}).click();
    }
    await qty.fill('3');
    await qty.press('Enter');
    await checkout.click();
    await summary.waitFor();
    await checkBlocked();
    assert.equal(await page.evaluate(()=>location.hash),'');
    assert.deepEqual(calls.slice(4),[['p8',3]]);
    // A full Woo fragment also contains the warning when the page loads.
    await refresh(fixture.single);
    await checkBlocked();
    if (width===768 && process.env.CART_HELP_SCREENSHOT) {
        await page.addStyleTag({content:'main{font:16px/1.5 system-ui;color:#302a25;padding:16px}main table{border-collapse:collapse}main .product-remove a{display:block;color:#a52c17;font-size:23px;text-decoration:none;text-align:center}main td.product-quantity::before{content:"Кількість"}main td.product-subtotal::before{content:"Сума"}main output::before{content:"Разом, ₴ · "}main output{display:block;font-weight:600;margin:12px 0}main select{font:inherit;padding:5px 10px}main button[name=update_cart]{display:none}'});
        const box=await page.locator('main').boundingBox();
        const last=await summary.boundingBox();
        await page.screenshot({clip:{...box,height:last.y+last.height-box.y+12},path:process.env.CART_HELP_SCREENSHOT});
    }
    if (width===390) {
        await page.evaluate(()=>{
            document.cookie='lca_consent=granted_v2;Path=/';
            document.cookie='lca_support=allow1;Path=/';
            jQuery(document.body).trigger('updated_wc_div');
        });
        assert.equal(await page.evaluate(()=>sessionStorage.getItem('lca_flow')),null);
        allowed=true;
        await page.locator('.lca-links button').click();
        await page.locator('.lca-support input').check();
        await page.getByText('Дозволити аналітику',{exact:true}).click();
        await refresh(fixture.single);
    }
    if (optIn) {
        await page.evaluate(()=>{
            // No-op or failed saves must never be reported as a change.
            const send=(result)=>jQuery(document).trigger('ajaxSuccess',[{}, {data:'action=pc_set_alloc_pref'},result]);
            send({success:false,data:{warehouse_changed:true}});
            send({success:true,data:{warehouse_changed:false,mode_changed:false}});
        });
    }
    await summary.locator('a[href="#pc-stock-p8"]').click();
    assert.equal(await page.evaluate(()=>document.activeElement.id),'pc-stock-p8');
    await summary.locator('a[href="#pc-slu-location"]').click();
    assert.equal(await page.evaluate(()=>document.activeElement.id),'pc-slu-location');
    await page.selectOption('#pc-slu-location','22');
    await checkout.waitFor();
    assert.equal(await qty.isEnabled(),true);
    assert.equal(await qty.inputValue(),'4');
    assert.equal(await warning.count(),0);
    assert.equal(await checkout.count(),1);
    await page.selectOption('#pc-slu-location','33');
    await summary.waitFor();
    await checkBlocked();
    assert.deepEqual(requests,[
        ['pc_set_alloc_pref',22,'single'],['pc_recalc_alloc_plans',22,undefined],['form',22,undefined],
        ['pc_set_alloc_pref',33,'single'],['pc_recalc_alloc_plans',33,undefined],['form',33,'4']
    ]);
    await page.locator('tr:has([data-cart-item-key="p8"]) .product-remove a').click();
    await checkout.waitFor();
    assert.equal(await page.locator('.cart_item').count(),1);
    assert.equal(await summary.count(),0);
    assert.equal(await page.locator('.cart_totals output').innerText(),'10');
    assert.deepEqual(calls.slice(4),[['p8',3],['p8',0]]);
    if (optIn) {
        await refresh(fixture.full);
        await refresh(fixture.full);
        assert.equal(await page.locator('.pc-cart-stock-warning').count(),30);
        const modeSent=page.waitForResponse(r=>r.request().postData()?.includes('code=stock_mode'));
        await page.evaluate(()=>{jQuery(document).trigger('ajaxSuccess',[{}, {data:'action=pc_set_alloc_pref'},
            {success:true,data:{warehouse_changed:false,mode_changed:true}}]);});
        await modeSent;
        await page.locator('.lca-preferences').click();
        await page.locator('.lca-support input').uncheck();
        await page.getByText('Дозволити аналітику',{exact:true}).click();
        await refresh(fixture.switched);
        await refresh(fixture.single);
        assert.equal(await page.evaluate(()=>sessionStorage.getItem('lca_flow')),null);
        assert.deepEqual(journal.map(x=>x.code),['stock_blocked','stock_switch','stock_cleared',
            'warehouse_change','stock_blocked','stock_removed','stock_cleared','stock_blocked','stock_mode']);
        assert.deepEqual(journal.filter(x=>x.code==='stock_blocked').map(x=>x.product_id),['8','8','4']);
        assert.equal(journal[5].requested,'4');
        assert.equal(journal[5].accepted,'0');
        assert.equal(new Set(journal.map(x=>x.lca_flow)).size,1);
        assert(journal.every(x=>!('term_id' in x)&&!('mode' in x)&&!('user_id' in x)));
        assert.equal(await page.evaluate(()=>/stock_blocked|stock_switch|stock_removed|stock_mode|warehouse_change/.test(JSON.stringify(dataLayer))),false);
    } else assert.equal(journal.length,0);
    assert.deepEqual(unexpected,[]);
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(width+'px wholesale: 120 rows, 3 warehouses, four serialized edits, one checkout, no overlap. Single: stale edit, links, switches, removal and consent checks OK');
}
(async()=>{
    const browser=await chromium.launch({channel:'chrome',headless:true});
    try {for(const width of [390,320,768,1280]) await test(browser,width);}
    finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
