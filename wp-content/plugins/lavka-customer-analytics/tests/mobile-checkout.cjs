/* Offline integration. Use Woo's installed classic checkout, AJAX and fragment handlers.
 * All URLs are intercepted, including the mock Folio redirect and analytics transport. */
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');
const ux = path.resolve(root, '../paint-shop-ux/assets');
const woo = process.env.WP_WOO_CHECKOUT || path.resolve(root, '../woocommerce/assets/js/frontend/checkout.js');
const assets = path.resolve(path.dirname(woo), '../..');
const codes = JSON.parse(execFileSync('php',['-r',
    'define("ABSPATH",__DIR__);require $argv[1];echo json_encode(Lavka_Checkout_Report::ISSUES);',
    path.join(root,'checkout-report.php')],{encoding:'utf8'}));
const notice = fs.readFileSync(path.resolve(root,'../../mu-plugins/pc-folio-order-link.php'),'utf8')
    .split('function pc_folio_render_checkout_processing_message(): void')[1]
    .split('<script>')[1].split('</script>')[0].replace(/<\?php.*?\?>/g, '"Зачекайте"');
const payment = `<div class="woocommerce-checkout-payment" id="payment">
<ul class="payment_methods"><li><input type="radio" name="payment_method" id="payment_method_wayforpay" value="wayforpay" checked>
<label for="payment_method_wayforpay">Карткою</label></li></ul>
<div class="form-row place-order"><div class="woocommerce-terms-and-conditions-wrapper">
<label for="terms"><input id="terms" name="terms" type="checkbox" class="input-checkbox">Я погоджуюся з умовами магазину</label>
<p id="psu-terms-error" hidden>Прийміть умови магазину</p></div>
<button class="button alt" id="place_order" type="submit" data-value="Підтвердити замовлення">Підтвердити замовлення</button></div></div>`;
const html = `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<body class="woocommerce woocommerce-checkout"><main class="woocommerce"><form class="checkout woocommerce-checkout" method="post">
<p class="form-row validate-required validate-phone"><label for="billing_phone">Телефон</label>
<input type="tel" class="input-text" id="billing_phone" name="billing_phone" value="private-sentinel"></p>
<div style="height:600px"></div><div id="order_review">
<label><input name="shipping_method[0]" type="radio" class="shipping_method" value="pickup" checked>Самовивіз</label>
<label><input name="shipping_method[0]" type="radio" class="shipping_method" id="shipping_method_0_np" value="np">Нова пошта</label>
${payment}</div></form></main></body>`;
async function test(browser,width,height) {
    const mobile = width<1024;
    const page=await browser.newPage({viewport:{width,height},isMobile:mobile,hasTouch:true,
        userAgent:mobile?'Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Mobile':'Mozilla/5.0 (X11; Linux x86_64)'});
    page.setDefaultTimeout(4800);
    const errors=[], journal=[], submissions=[], snapshots=[];
    let nextReview='ok', nextSubmit='invalid', reviewCount=0;
    page.on('pageerror',e=>{errors.push(e.message); console.error(e.message);});
    await page.route('**/*',async r=>{
        const req=r.request(), u=new URL(req.url()), ajax=u.searchParams.get('wc-ajax');
        if (u.hostname==='www.googletagmanager.com') return r.fulfill({body:''});
        if (u.hostname!=='shop.invalid') return r.abort();
        if (req.isNavigationRequest()) return r.fulfill({contentType:'text/html',body:u.pathname==='/checkout/'?html:'OK'});
        if (ajax==='update_order_review') {
            reviewCount++;
            if(nextReview==='fail') { nextReview='ok'; return r.fulfill({status:503,body:'unavailable'}); }
            return r.fulfill({json:{result:'success',has_errors:false,fragments:{'.woocommerce-checkout-payment':payment}}});
        }
        if (ajax==='checkout') {
            const post = new URLSearchParams(req.postData());
            submissions.push(post.get('lca_flow'));
            const cookies=await req.headerValue('cookie')||'';
            const attribution=JSON.parse(post.get('lca_attribution')||'null');
            snapshots.push([/(?:^|;\s*)lca_consent=granted_v2(?:;|$)/.test(cookies),
                /(?:^|;\s*)lca_support=allow2(?:;|$)/.test(cookies),attribution?.device]);
            if(nextSubmit==='server') return r.fulfill({status:503,body:'private-sentinel'});
            if(nextSubmit==='malformed') return r.fulfill({status:200,body:'private-sentinel'});
            if(nextSubmit==='success') return r.fulfill({json:{result:'success',redirect:'/my-account/orders/'}});
            return r.fulfill({json:{result:'failure',messages:'<ul class="woocommerce-error"><li data-id="billing_phone" data-lca-issue="phone">Перевірте номер телефону</li><li data-lca-issue="point">Виберіть відділення</li><li data-lca-issue="private-sentinel">Підказка</li></ul>'}});
        }
        if (u.pathname==='/ajax') {
            const post=Object.fromEntries(new URLSearchParams(req.postData()));
            if(post.action==='lca_issue') journal.push(post);
            return r.fulfill({json:{success:true,data:{events:[]}}});
        }
        return r.abort();
    });
    async function open(){
        await page.goto('https://shop.invalid/checkout/');
        for(const file of ['woocommerce-layout','woocommerce',...(width<=768?['woocommerce-smallscreen']:[])])
            await page.addStyleTag({path:path.join(assets,'css',file+'.css')});
        await page.addStyleTag({path:path.join(ux,'checkout-comfort.css')});
        await page.addStyleTag({path:path.join(root,'assets/consent.css')});
        await page.addScriptTag({path:process.env.WP_JQUERY || path.resolve(root,'../../../wp-includes/js/jquery/jquery.min.js')});
        await page.addScriptTag({path:path.join(assets,'js/jquery-blockui/jquery.blockUI.js')});
        await page.evaluate(codes=>{
            window.Cookies={get(){}, set(){}};
            window.wc_checkout_params={wc_ajax_url:'/?wc-ajax=%%endpoint%%',checkout_url:'/?wc-ajax=checkout',
                is_checkout:'1',i18n_checkout_error:'Перевірте замовлення'};
            window.psuCheckoutReview={updating:'Оновлюємо суму…',failed:'Не вдалося оновити суму',retry:'Оновити суму'};
            window.lavkaAnalyticsConfig={id:'G-TEST1234',surface:'checkout',segment:'retail',cart:{},events:[],
                issueCodes:codes,url:'/ajax',journalNonce:'fixture',page:'https://shop.invalid/checkout/',
                labels:{settings:'Налаштування',message:'Дозволити аналітику?',customize:'Налаштувати',support:'Журнал',
                    allow:'Дозволити',deny:'Відмовитися',close:'Закрити'}};
            window.gtag=(...args)=>{
                if(args[0]==='event'){
                    const items=JSON.parse(sessionStorage.getItem('test-log')||'[]');
                    items.push(args.slice(1)); sessionStorage.setItem('test-log',JSON.stringify(items));
                }
            };
            window.counts={review:0};
            jQuery(document.body).on('updated_checkout',()=>counts.review++);
        },codes);
        for(const file of [path.join(assets,'js/frontend/woocommerce.js'),
            path.join(assets,'js/frontend/utils/custom-place-order-button.js'),woo,path.join(ux,'checkout-comfort.js'),path.join(root,'assets/storefront.js')])
            await page.addScriptTag({path:file});
        await page.addScriptTag({content:notice});
        await page.waitForFunction(()=>counts.review>0 && !jQuery.active);
    }
    const names=()=>page.evaluate(()=>JSON.parse(sessionStorage.getItem('test-log')||'[]').map(e=>e[0]));
    const count=async key=>(await names()).filter(k=>k===key).length;
    const idle=()=>page.waitForFunction(()=>!jQuery.active && !document.querySelector('.processing, .blockOverlay'));
    const button=page.locator('#place_order');
    async function visibleButton(){
        // Woo animates the scroll to validation notices after unblocking the form.
        // Wait for that scroll to finish before bringing the submit button back.
        await page.waitForFunction(()=>!jQuery('html,body').is(':animated'));
        await button.scrollIntoViewIfNeeded();
        const layout=await button.evaluate(b=>{
            const box=b.getBoundingClientRect();
            const top=document.elementFromPoint(box.x+box.width/2,box.y+box.height/2);
            return {hit:b.contains(top),width:document.documentElement.scrollWidth,window:innerWidth,
                top:box.y, height:innerHeight, covering:top?.className};
        });
        assert(layout.hit && layout.width<=layout.window,JSON.stringify(layout));
    }
    await open();
    await visibleButton();
    await button.tap();
    assert.equal(submissions.length,0);
    assert.deepEqual(await names(),[]);
    assert.equal(journal.length,0);
    assert(await page.locator('#psu-terms-error').isVisible());
    await page.getByRole('button',{name:'Налаштувати',exact:true}).tap();
    await page.locator('.lca-support input').check();
    await page.getByRole('button',{name:'Дозволити',exact:true}).tap();
    await button.tap();
    assert.equal(await count('checkout_issue_terms'),1);
    assert.equal(await count('checkout_submit'),1);
    await page.locator('#terms').check();
    nextReview='fail';
    await page.locator('#shipping_method_0_np').check();
    await page.locator('.psu-review-error button').waitFor();
    await page.locator('.psu-review-error button').tap();
    await page.waitForFunction(()=>counts.review===2 && !jQuery.active);
    await idle();
    assert(await page.locator('#terms').isChecked(),'Terms retained after replacing payment block');
    assert.equal(await count('checkout_issue_review'),1);
    assert.equal(await count('checkout_review_fixed'),1);
    await visibleButton();
    await button.tap();
    await page.locator('#billing_phone_description').waitFor();
    await idle();
    assert.equal(await count('checkout_issue_phone'),1);
    assert.equal(await count('checkout_issue_point'),1);
    assert.equal(await page.locator('#billing_phone').getAttribute('aria-invalid'),'true');
    const flow=submissions[0];
    assert.match(flow,/^[a-f0-9]{32}$/);
    await open(); // Reload without handing off any personal data.
    await page.locator('#terms').check();
    await page.locator('#billing_phone').fill('0000000000');
    for (const [mode,code] of [['server','server'],['malformed','bad_response']]) {
        nextSubmit=mode;
        await button.tap();
        await page.waitForFunction(k=>JSON.parse(sessionStorage.getItem('test-log')).some(e=>e[0]===k),'checkout_issue_'+code);
        await idle();
        assert.equal(await page.locator('#billing_phone').inputValue(),'0000000000');
        await visibleButton();
    }
    assert.equal(await count('checkout_issue_other'),0);
    nextSubmit='success';
    await Promise.all([page.waitForURL('**/my-account/orders/'),button.tap()]);
    assert.equal(submissions.length,4,'Exactly one request per real attempt');
    assert(submissions.every(f=>f===flow));
    assert.deepEqual(snapshots,Array(4).fill([true,true,mobile?'mobile':'desktop']),
        'Each classic Woo submission carries the real browser choice and device across reloads');
    const recorded=await page.evaluate(()=>[sessionStorage.getItem('test-log'),sessionStorage.getItem('lca_problems'),sessionStorage.getItem('lca_flow')]);
    assert.deepEqual(recorded.slice(1),[null,null]);
    assert(!recorded[0].includes(flow) && !recorded[0].includes('private-sentinel') && !JSON.stringify(journal).includes('private-sentinel'));
    for (const reason of ['terms','review','phone','point','server','bad_response']) {
        assert.equal(await count('checkout_resumed_'+reason),1,reason);
        assert.equal(journal.filter(j=>j.code===reason).length,1,reason);
    }
    assert.equal(await count('checkout_error'),3);
    assert.equal(await count('checkout_interrupted'),1,'Multiple causes count as one problem cycle');
    assert.equal(await count('checkout_retry'),4);
    assert.equal(await count('checkout_recovered'),1);
    assert.equal(await count('checkout_accepted'),1);
    assert.equal(journal[0].lca_device,mobile?'mobile':'desktop');
    assert.equal(reviewCount,4);
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(width+'×'+height+' Woo checkout: inline consent, terms, shipping retry, phone/branch, 503, invalid JSON, reload and Folio redirect passed');
}
(async()=>{
    const browser=await chromium.launch({channel:'chrome',headless:true});
    try {
        for(const [w,h] of [[320,568],[360,800],[375,667],[390,844],[412,915],[844,390],[1280,800]])
            await test(browser,w,h);
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
