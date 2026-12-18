/* Offline tests for the first visit, search, withdrawal, and the next Woo page. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '..');
const labels = {
    settings:'Налаштування аналітики', close:'Закрити без змін', allow:'Дозволити аналітику', deny:'Відмовитися від аналітики',
    message:'Дозволити Google Analytics аналізувати пошук, покупки й помилки? Ваш вибір не впливає на замовлення.',
    customize:'Налаштувати', privacy:'Про cookies', details:'Докладніше', support:'Журнал підтримки',
    legacy:'Лише базова аналітика', blocked:'Вибір не збережено'
};
async function test(browser, width) {
    const page = await browser.newPage({viewport:{width,height:width === 320 ? 568 : 844}});
    page.setDefaultTimeout(4000);
    const errors = [], external = [];
    page.on('pageerror', e=>errors.push(e.message));
    await page.route('**/*', route=>{
        const request = route.request();
        if (request.isNavigationRequest()) return route.fulfill({contentType:'text/html', body:
            '<!doctype html><meta name="viewport" content="width=device-width"><main>' +
            (request.url().endsWith('/checkout/') ? '<form class="checkout"><button>Order</button></form>' :
                '<input id="psu-catalog-search" aria-expanded="false"><button>Search</button>') +
            '</main><div class="psu-mobile-cart" id="psu-mobile-cart">Cart</div>'});
        if (request.url() === 'https://store.invalid/ajax') return route.fulfill({json:{success:true,data:{events:[]}}});
        external.push(new URL(request.url()).hostname);
        return route.fulfill({body:''});
    });
    async function open(surface, blocked=false) {
        await page.goto('https://store.invalid/'+surface+'/');
        await page.addStyleTag({path:path.join(root,'../paint-shop-ux/assets/mobile-cart.css')});
        await page.addStyleTag({path:path.join(root,'assets/consent.css')});
        await page.evaluate(({surface,labels,blocked})=>{
            window.lavkaAnalyticsConfig={surface,labels,events:[],url:'/ajax',privacy:'/privacy/',id:'G-TEST1234',
                page:'https://store.invalid/',segment:'retail'};
            if (surface==='checkout') {
                window.lavkaAnalyticsConfig.help='/account/yak-zamovyty/#analytics-preferences';
                window.lavkaAnalyticsConfig.labels.help='Як налаштувати аналітику';
            }
            if (blocked) Object.defineProperty(document,'cookie',{
                get(){ throw new Error('Blocked'); }, set(){ throw new Error('Blocked'); }
            });
        },{surface,labels,blocked});
        await page.addScriptTag({path:path.join(root,'assets/storefront.js')});
    }
    const box=page.locator('.lca-consent');
    const prefs=page.locator('.lca-preferences');
    const input=page.locator('#psu-catalog-search');
    const toggle=page.locator('.lca-links button');
    const accept=page.getByRole('button',{name:labels.allow,exact:true});
    const deny=page.getByRole('button',{name:labels.deny,exact:true});
    const cookies=()=>page.evaluate(()=>document.cookie);
    await open('catalog');
    assert.equal(await prefs.isVisible(),false);
    assert.equal(await page.locator('.lca-support').isVisible(),false);
    assert.equal(await page.locator('.lca-links a').getAttribute('href'),'/privacy/');
    const a=await accept.boundingBox(), d=await deny.boundingBox();
    assert(a.height>=44 && a.height===d.height && a.y===d.y && a.width===d.width);
    assert((await box.boundingBox()).height<=210);
    assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await input.focus();
    assert.equal(await box.isVisible(),false);
    await input.evaluate(el=>{el.setAttribute('aria-expanded','true');el.blur();});
    assert.equal(await box.isVisible(),false);
    await input.evaluate(el=>el.setAttribute('aria-expanded','false'));
    if (width<768) {
        await page.evaluate(()=>document.body.classList.add('psu-mobile-cart-visible'));
        const consent=await box.boundingBox(), cart=await page.locator('#psu-mobile-cart').boundingBox();
        assert(consent.y+consent.height<=cart.y);
    }
    await toggle.click();
    assert.equal(await toggle.getAttribute('aria-expanded'),'true');
    const support=page.locator('.lca-support input');
    assert.equal(await support.isChecked(),false);
    await support.check();
    await support.press('Escape');
    assert(await prefs.evaluate(e=>document.activeElement===e));
    assert.equal(await cookies(),'');
    await input.focus();
    assert.equal(await prefs.isVisible(),false);
    await input.blur();
    await prefs.click();
    assert.equal(await support.isChecked(),false);
    await deny.click();
    assert.equal(await cookies(),'lca_consent=denied');
    await open('catalog');
    assert.equal(await box.count(),0);
    assert.deepEqual(external,[]);
    await prefs.click();
    await accept.click();
    assert.equal(await cookies(),'lca_consent=granted_v2');
    await open('checkout');
    assert.equal(await box.count(),0);
    const field=page.locator('input[name="lca_attribution"]');
    assert.equal(JSON.parse(await field.inputValue()).device,'desktop');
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
    assert.deepEqual(errors,[]);
    assert(external.every(host=>host==='www.googletagmanager.com'));
    await page.close();
    console.log(width+'px: choices, search, mobile cart, checkout, legacy scope and blocked cookies passed');
}
(async()=>{
    const browser=await chromium.launch({channel:'chrome',headless:true});
    try { for (const width of [320,390,1280]) await test(browser,width); }
    finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
