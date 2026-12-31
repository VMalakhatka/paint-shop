/* Offline tests for the first visit, search, withdrawal, and the next Woo page. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '..');
const ux = path.join(root,'../paint-shop-ux/assets');
const fixtures = {
    item: '<div class="product psu-product"><div class="psu-product__hero">' +
        '<div class="psu-product__gallery" style="height:460px"></div><div class="psu-product__purchase summary">' +
        '<form class="cart"><button class="single_add_to_cart_button button">До кошика</button></form>' +
        '<div class="product_meta">Артикул</div><div class="psu-cooperation-note"><a class="psu-cooperation-link" href="#makers">Для майстрів</a></div>' +
        '</div></div><div class="psu-product__details">Опис</div></div>',
    catalog: '<form><input id="psu-catalog-search" aria-expanded="false"><button>Search</button></form>' +
        '<ul class="products" style="height:1200px"><li class="product">Item</li></ul><nav>Pages</nav>',
    checkout: '<form class="checkout"><button>Order</button></form>',
    cart: '<div class="woocommerce"><form class="woocommerce-cart-form"></form><div class="cart_totals">Total</div></div>',
    empty: '<div class="woocommerce"><p class="cart-empty">Empty</p></div>',
    block: '<div class="wc-block-cart">Cart block</div>',
    other: '<article>Content</article>'
};
const labels = {
    settings:'Налаштування аналітики', close:'Закрити без змін', allow:'Дозволити аналітику', deny:'Відмовитися від аналітики',
    message:'Дозволити Google Analytics аналізувати пошук, покупки й помилки? Ваш вибір не впливає на замовлення.',
    customize:'Налаштувати', privacy:'Про cookies', details:'Докладніше', support:'Журнал підтримки',
    legacy:'Лише базова аналітика', blocked:'Вибір не збережено'
};
async function test(browser, width) {
    const page = await browser.newPage({viewport:{width,height:width === 320 ? 568 : 844}});
    page.setDefaultTimeout(4000);
    const errors = [], external = [], reads = [];
    page.on('pageerror', e=>errors.push(e.message));
    await page.route('**/*', route=>{
        const request = route.request();
        if (request.isNavigationRequest()) {
            const key = new URL(request.url()).pathname.split('/')[1];
            return route.fulfill({contentType:'text/html', body:
                '<!doctype html><meta name="viewport" content="width=device-width"><body class="psu-storefront woocommerce ' +
                (key==='item' ? 'psu-product-page' : '')+'"><div id="page"><div id="content"><div id="primary" class="psu-product-content">' +
                '<main id="main">'+fixtures[key]+'</main></div></div></div><footer>Footer</footer>' +
                '<div class="psu-mobile-cart-space"></div><div hidden class="psu-mobile-cart" id="psu-mobile-cart">Cart</div>'});
        }
        if (request.url() === 'https://store.invalid/ajax') {
            reads.push(Object.fromEntries(new URLSearchParams(request.postData())));
            return route.fulfill({json:{success:true,data:{events:[]}}});
        }
        external.push(new URL(request.url()).hostname);
        return route.fulfill({body:''});
    });
    async function open(surface, blocked=false) {
        await page.goto('https://store.invalid/'+surface+'/');
        for (const style of ['storefront','single-product','cooperation-links','mobile-cart'])
            await page.addStyleTag({path:path.join(ux,style+'.css')});
        await page.addStyleTag({path:path.join(root,'assets/consent.css')});
        await page.evaluate(({surface,labels,blocked})=>{
            window.lavkaAnalyticsConfig={surface,labels,events:[],url:'/ajax',privacy:'/privacy/',id:'G-TEST1234',
                page:'https://store.invalid/',segment:'retail'};
            if (surface==='catalog') window.lavkaAnalyticsConfig.observation='miss_glass.test';
            if (surface==='checkout') {
                window.lavkaAnalyticsConfig.observation='checkout_open.test';
                window.lavkaAnalyticsConfig.help='/account/yak-zamovyty/#analytics-preferences';
                window.lavkaAnalyticsConfig.labels.help='Як налаштувати аналітику';
            }
            if (blocked) Object.defineProperty(document,'cookie',{
                get(){ throw new Error('Blocked'); }, set(){ throw new Error('Blocked'); }
            });
        },{surface:['empty','block'].includes(surface)?'cart':surface,labels,blocked});
        await page.addScriptTag({path:path.join(root,'assets/storefront.js')});
    }
    const box=page.locator('.lca-consent');
    const prefs=page.locator('.lca-preferences');
    const input=page.locator('#psu-catalog-search');
    const toggle=page.locator('.lca-links button');
    const accept=page.getByRole('button',{name:labels.allow,exact:true});
    const deny=page.getByRole('button',{name:labels.deny,exact:true});
    const cookies=()=>page.evaluate(()=>document.cookie);
    async function inlineAfter(anchor) {
        const check = await page.evaluate(selector=>{
            const current = [...document.querySelectorAll('.lca-consent, .lca-preferences')].filter(el=>!el.hidden);
            const [el] = current, rect = el.getBoundingClientRect();
            const before = document.querySelector(selector);
            return current.length===1 && !el.closest('form, ul.products, .cart_totals') &&
                el.parentElement===before.parentElement && rect.top>=before.getBoundingClientRect().bottom &&
                rect.height>=44 && getComputedStyle(el).position==='static' && getComputedStyle(el).overflowY==='visible' &&
                rect.left>=0 && rect.right<=innerWidth && document.documentElement.scrollWidth<=innerWidth;
        },anchor);
        assert(check, width+'px: one in-flow control after '+anchor);
    }
    for (const [surface,anchor] of Object.entries({cart:'main > .woocommerce', empty:'main > .woocommerce',
        block:'main > .wc-block-cart', other:'article'})) {
        await open(surface);
        await inlineAfter(anchor);
        await box.locator('.lca-close').click();
        await inlineAfter(anchor);
    }
    await open('item');
    const position=()=>page.evaluate(()=>['.single_add_to_cart_button','.product_meta','.psu-cooperation-link'].map(s=>{
        const el=document.querySelector(s);
        el.scrollIntoView({block:'center'});
        const r=el.getBoundingClientRect();
        if (!el.contains(document.elementFromPoint(r.left+r.width/2,r.top+r.height/2))) throw new Error(s+' is covered');
        return r.top+scrollY;
    }));
    const initial=await position();
    await inlineAfter('.psu-cooperation-note');
    await toggle.click();
    await inlineAfter('.psu-cooperation-note');
    assert.deepEqual(await position(),initial);
    await deny.click();
    await inlineAfter('.psu-cooperation-note');
    assert.deepEqual(await position(),initial);
    await open('item');
    await inlineAfter('.psu-cooperation-note');
    await prefs.click();
    await inlineAfter('.psu-cooperation-note');
    await page.context().clearCookies();
    await open('catalog');
    assert.equal(await prefs.isVisible(),false);
    assert.equal(await page.locator('.lca-support').isVisible(),false);
    assert.equal(await page.locator('.lca-links a').getAttribute('href'),'/privacy/');
    const a=await accept.boundingBox(), d=await deny.boundingBox();
    assert(a.height>=44 && a.height===d.height && a.y===d.y && a.width===d.width);
    assert((await box.boundingBox()).height<=210);
    await inlineAfter('main > nav');
    const beforeSearch=await box.boundingBox();
    await input.focus();
    assert.deepEqual(await box.boundingBox(),beforeSearch);
    await input.evaluate(el=>{el.setAttribute('aria-expanded','true');el.blur();});
    assert.deepEqual(await box.boundingBox(),beforeSearch);
    await input.evaluate(el=>el.setAttribute('aria-expanded','false'));
    if (width<768) {
        await page.evaluate(()=>{
            document.body.classList.add('psu-mobile-cart-visible');
            document.querySelector('#psu-mobile-cart').hidden=false;
            scrollTo(0,document.documentElement.scrollHeight);
        });
        const consent=await box.boundingBox(), cart=await page.locator('#psu-mobile-cart').boundingBox();
        assert(consent.y+consent.height<=cart.y);
    }
    await toggle.click();
    await inlineAfter('main > nav');
    assert.equal(await toggle.getAttribute('aria-expanded'),'true');
    const support=page.locator('.lca-support input');
    assert.equal(await support.isChecked(),false);
    await support.check();
    await support.press('Escape');
    assert(await prefs.evaluate(e=>document.activeElement===e));
    assert.equal(await cookies(),'');
    await input.focus();
    await inlineAfter('main > nav');
    await input.blur();
    await prefs.click();
    assert.equal(await support.isChecked(),false);
    await deny.click();
    assert.equal(await cookies(),'lca_consent=denied');
    await open('catalog');
    assert.equal(await box.count(),0);
    assert.deepEqual(external,[]);
    assert.deepEqual(reads,[],'No consent telemetry before a positive choice');
    await prefs.click();
    const firstRead=page.waitForResponse('**/ajax');
    await accept.click();
    assert.equal(await cookies(),'lca_consent=granted_v2');
    await inlineAfter('main > nav');
    await firstRead;
    assert.equal(reads[0].grant_saved,'1');
    assert.equal(reads[0].observation,'miss_glass.test');
    assert.equal(await page.evaluate(()=>JSON.stringify(window.dataLayer).includes('miss_glass')),false);
    const formRead=page.waitForResponse('**/ajax');
    await open('checkout');
    await formRead;
    assert.equal(reads[1].observation,'checkout_open.test');
    assert.equal(reads[1].grant_saved,undefined);
    assert.equal(await box.count(),0);
    const field=page.locator('input[name="lca_attribution"]');
    assert.equal(JSON.parse(await field.inputValue()).device,'desktop');
    await page.waitForFunction(()=>JSON.parse(document.querySelector('[name=lca_attribution]').value).tag_loaded===true);
    assert.equal(JSON.parse(await field.inputValue()).tag_failed,false);
    assert.equal(await page.evaluate(()=>window.dataLayer.filter(a=>a[1]==='checkout_diag_ready').length),1);
    await prefs.click();
    assert.equal(await box.locator('#lca-details a').getAttribute('href'),'/account/yak-zamovyty/#analytics-preferences');
    assert(await box.evaluate(e=>!e.closest('form') && e.getBoundingClientRect().top>=document.querySelector('form').getBoundingClientRect().bottom));
    await deny.click();
    assert.equal(await field.count(),0);
    assert.equal(await cookies(),'lca_consent=denied');
    await page.evaluate(()=>{ document.cookie='lca_consent=granted;Path=/'; });
    await open('catalog');
    await prefs.click();
    assert(await page.getByText(labels.legacy).isVisible());
    await box.locator('.lca-close').click();
    assert.equal(await cookies(),'lca_consent=granted');
    await page.context().clearCookies();
    await open('catalog',true);
    await accept.click();
    assert(await box.getByRole('status').isVisible());
    assert.equal(await page.evaluate(()=>!!window.gtag),false);
    await deny.click();
    assert.equal(await page.evaluate(()=>!!window.gtag),false);
    assert.equal(await box.getByRole('status').count(),1);
    await box.locator('.lca-close').click();
    assert.equal(reads.filter(r=>r.grant_saved).length,1);
    assert.equal(reads.filter(r=>r.observation).length,2,'No detailed metrics for old permission or blocked cookies');
    await page.route('https://www.googletagmanager.com/**',r=>r.abort('blockedbyclient'));
    await page.context().addCookies([{url:'https://store.invalid', name:'lca_consent',value:'granted_v2'}]);
    await open('checkout');
    await page.waitForFunction(()=>JSON.parse(document.querySelector('[name=lca_attribution]')?.value || '{}').tag_failed===true);
    assert.equal(JSON.parse(await field.inputValue()).tag_loaded,false);
    assert.equal(await page.locator('form.checkout button').isEnabled(),true);
    assert.deepEqual(errors,[]);
    assert(external.every(host=>host==='www.googletagmanager.com'));
    await page.close();
    console.log(width+'px: inline item, catalog, search, cart, checkout, pages, legacy scope and blocked cookies passed');
}
(async()=>{
    const browser=await chromium.launch({channel:'chrome',headless:true});
    try { for (const width of [320,390,1280]) await test(browser,width); }
    finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
