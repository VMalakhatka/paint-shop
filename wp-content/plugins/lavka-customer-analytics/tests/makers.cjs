/* Offline Chrome checks. Requests are intercepted, including the tag and both AJAX actions. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '..');
const landing = path.join(root, '../../../content/makers-landing');
const labels = {
    settings:'Налаштування аналітики', close:'Закрити без змін', allow:'Дозволити аналітику', deny:'Відмовитися від аналітики',
    message:'Дозволити Google Analytics аналізувати пошук, покупки й помилки? Ваш вибір не впливає на замовлення.',
    customize:'Налаштувати', privacy:'Про cookies', details:'Докладніше', support:'Журнал підтримки'
};
async function test(browser, width) {
    const page = await browser.newPage({viewport:{width,height:900}});
    page.setDefaultTimeout(4000);
    const errors = [], batches = [], headers = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', route => {
        const request = route.request();
        if (request.isNavigationRequest()) {
            const maker = new URL(request.url()).pathname === '/dlia-maistriv/';
            return route.fulfill({contentType:'text/html',body:
                '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><body class="psu-public-page">' +
                '<nav id="psu-primary-menu"><span class="psu-makers-link"><a href="/dlia-maistriv?utm_campaign=offer">Menu</a></span></nav>' +
                '<main id="main"><div class="psu-page-prose">' +
                (maker ? fs.readFileSync(path.join(landing,'page.html'),'utf8').replace(/\{\{asset:[^}]+\}\}/g,
                    'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22/%3E') :
                    '<div style="height:1100px"></div><a class="psu-makers-banner" href="/dlia-maistriv/">' +
                    '<span class="psu-makers-banner__action">Знижка</span></a>') +
                '</div></main><div style="height:900px"></div><footer class="psu-site-footer__cooperation">' +
                '<a href="/school/">School</a><a href="/dlia-maistriv/">Footer</a></footer>'
            });
        }
        if (request.url() === 'https://store.invalid/ajax') {
            const args = new URLSearchParams(request.postData());
            if (args.get('action') === 'pcoe_maker_event') {
                headers.push(request.headers());
                batches.push(Object.fromEntries(args));
            }
            return route.fulfill({json:{success:true,data:{events:[]}}});
        }
        return route.fulfill({body:''});
    });
    async function open(maker=false, receipt=false) {
        await page.goto('https://store.invalid/' + (maker ? 'dlia-maistriv/' : '') + '?s=private@example.invalid&key=secret');
        await page.addStyleTag({path:path.join(root, '../paint-shop-ux/assets/makers-banner.css')});
        await page.addStyleTag({path:path.join(landing,'style.css')});
        await page.addStyleTag({path:path.join(root,'assets/consent.css')});
        await page.evaluate(({labels,receipt}) => {
            document.addEventListener('click', e => { if (e.target.closest('a')) e.preventDefault(); });
            window.lavkaAnalyticsConfig = {labels,receipt,events:[],surface:'other',url:'/ajax',privacy:'/privacy/',
                id:'G-TEST1234',page:location.origin + location.pathname,segment:'retail',
                makerUrl:'https://store.invalid/dlia-maistriv/',makerNonce:'test'};
        },{labels,receipt});
        await page.addScriptTag({path:path.join(root,'assets/storefront.js')});
    }
    const names = () => page.evaluate(() => (window.dataLayer || []).filter(a=>a[0]==='event' && a[1].startsWith('maker_')).map(a=>a[1]));
    const hide = () => page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
    const click = selector => page.locator(selector).click();
    const card = page.locator('a.psu-makers-banner');
    const reveal = () => card.evaluate(el=>el.scrollIntoView({block:'center'}));
    const top = '.lm-hero .lm-button';
    const bottom = '.lm-contact .lm-button';
    async function inlineAfter(selector) {
        const checks = await page.locator(selector).evaluate(el => {
            const box = document.querySelector('.lca-consent');
            const r = box.getBoundingClientRect(), x = box.querySelector('.lca-close').getBoundingClientRect();
            return {position:getComputedStyle(box).position, outside:!box.closest('form'),
                after:r.top >= el.getBoundingClientRect().bottom, inside:x.left >= r.left && x.right <= r.right &&
                x.top >= r.top && x.bottom <= r.bottom, visible:r.right <= innerWidth && r.left >= 0,
                width:document.documentElement.scrollWidth};
        });
        assert.deepEqual(checks,{position:'static',outside:true,after:true,inside:true,visible:true,width});
    }
    await open(true);
    await inlineAfter(top);
    await click('.lca-links button');
    await inlineAfter(top);
    await click(top);
    await click(bottom);
    assert.deepEqual(await names(),[]);
    await click('.lca-actions button:last-child');
    await open();
    await reveal();
    await click('.psu-makers-banner__action');
    assert.deepEqual(await names(),[]);
    await page.evaluate(()=>{ document.cookie='lca_consent=granted;Path=/'; });
    await open(true);
    await click(top);
    await hide();
    assert.deepEqual(await names(),[]);
    assert.deepEqual(batches,[]);
    await page.context().clearCookies();
    await open();
    await inlineAfter('a.psu-makers-banner');
    await reveal();
    await click('.lca-actions button:first-child');
    await page.waitForFunction(()=>window.dataLayer.some(a=>a[1]==='maker_banner_view'));
    const impression = page.waitForResponse(r=>(r.request().postData() || '').includes('pcoe_maker_event'));
    await hide();
    await impression;
    assert.deepEqual(batches.map(b=>b.events),['banner_view']);
    // Fresh document starts with a banner entirely below the fold.
    await open();
    const start = batches.length;
    await card.evaluate(async el=>{
        window.scrollBy(0,el.getBoundingClientRect().top-innerHeight + el.offsetHeight / 3);
        await new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(done)));
    });
    await hide();
    assert.deepEqual(await names(),[]);
    await reveal();
    await page.waitForFunction(()=>window.dataLayer.some(a=>a[1]==='maker_banner_view'));
    const request = page.waitForRequest(r=>(r.postData() || '').includes('pcoe_maker_event'));
    await click('.psu-makers-banner__action');
    await request;
    await click('.psu-makers-banner__action');
    await click('footer a[href="/school/"]');
    await click('.psu-makers-link a');
    await click('footer a[href="/dlia-maistriv/"]');
    await hide();
    assert.deepEqual(await names(),['maker_banner_view','maker_banner_click','maker_menu_click','maker_footer_click']);
    assert.deepEqual(batches.slice(start).map(b=>b.events),['banner_view,banner_click','menu_click','footer_click']);
    await open(true);
    await click(top);
    await click(top);
    await click(bottom);
    await hide();
    assert.deepEqual(await names(),['maker_landing_view','maker_cta_top','maker_cta_bottom']);
    assert.deepEqual(batches.slice(-2).map(b=>b.events),['landing_view,cta_top','cta_bottom']);
    const data = await page.evaluate(()=>JSON.stringify(window.dataLayer.filter(a=>a[0]==='event' && a[1].startsWith('maker_'))));
    assert(!/private@|my-account|secret|pcoe_chat/.test(data));
    await open(true);
    const n = batches.length;
    await click('.lca-preferences');
    await click('.lca-actions button:last-child');
    await click(top);
    await hide();
    assert.equal(batches.length, n, 'Revocation drops even a pending impression');
    await page.evaluate(()=>{ document.cookie='lca_consent=granted_v2;Path=/'; });
    await open(true,true);
    await click(top);
    await hide();
    assert.deepEqual(await names(),[]);
    assert.equal(batches.length,n);
    assert(headers.every(h=>!h.referer));
    assert(batches.every(b=> b.nonce === 'test' && Object.keys(b).length === 3));
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(width+'px: non-overlapping consent, genuine impressions, distinct links, batching and withdrawal passed');
}
(async()=>{
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try { for (const width of [320,390,1366]) await test(browser,width); }
    finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
