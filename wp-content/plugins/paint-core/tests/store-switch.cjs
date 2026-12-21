/* Offline integration with the PHP switcher, Woo fixture, local jQuery and translated dialogs. */
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');
const root = process.env.WP_ROOT || path.resolve(__dirname, '../../../..');
const read = file => fs.readFileSync(path.resolve(__dirname, file), 'utf8');
const css = [path.join(root, 'wp-content/themes/generatepress/assets/css/main.min.css'),
    '../../paint-shop-ux/assets/site-header.css','../assets/css/header-allocation-switcher.css'].map(read).join('\n');
const jquery = read(path.join(root, 'wp-includes/js/jquery/jquery.min.js'));
const fixture = (args, input) => execFileSync('php', [path.join(__dirname, 'store-switch.php'), ...args], {encoding:'utf8', input});
const site = 'https://store.test/';
async function test(browser, width, role, locale, js=true) {
    const mobile = width === 320;
    const page = await browser.newPage({viewport:{width,height:mobile ? 568 : 800},hasTouch:mobile,javaScriptEnabled:js});
    page.setDefaultTimeout(15000);
    const errors = [], calls = [], journal = [];
    let from = 11, stores = [], fail = false, writes = 0;
    const html = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><style>'+css+'</style>' +
        '<script src="/jquery.js"></script><body class="woocommerce-cart psu-header-page"><header class="psu-site-header">' +
        '<div class="psu-site-header__allocation">'+fixture(['--html',role,locale])+'</div></header>';
    page.on('pageerror', err => errors.push(err.message));
    await page.route('**/*', route => {
        const req = route.request();
        if (req.url() === site) return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
        if (req.url() === site+'jquery.js') return route.fulfill({contentType:'application/javascript',body:jquery});
        if (req.url() === site+'analytics') {
            const params = new URLSearchParams(req.postData());
            if (params.get('action')==='lca_issue') journal.push(params.get('code'));
            return route.fulfill({json:{success:true,data:{events:[]}}});
        }
        if (req.url().startsWith('https://www.googletagmanager.com/gtag/js')) return route.fulfill({contentType:'application/javascript',body:''});
        if (req.url() !== site+'admin-ajax.php' || req.method() !== 'POST') return route.abort();
        const post = Object.fromEntries(new URLSearchParams(req.postData()));
        calls.push(post);
        if (fail) return route.abort();
        if (post.action==='pc_recalc_alloc_plans') return route.fulfill({json:{success:true}});
        assert.equal(post.action,'pc_set_alloc_pref');
        const res = JSON.parse(fixture(['--ajax'], JSON.stringify({post,from,stores,role})));
        writes += res.writes;
        from = res.saved.term_id;
        return route.fulfill({status:res.success ? 200 : 409,json:{success:res.success,data:res.data}});
    });
    await page.goto(site);
    const select = page.locator('#pc-slu-location');
    const dialog = page.locator('#pc-store-dialog');
    const ready = () => page.locator('#pc-slu-location:enabled').waitFor();
    if (js) {
        // Exercise the real consent-gated listener. All requests stay in Playwright routes.
        await page.evaluate(segment => {
            document.cookie='lca_consent=granted_v2;Path=/';
            document.cookie='lca_support=allow2;Path=/';
            window.lavkaAnalyticsConfig={surface:'cart',segment,events:[],id:'G-TEST1234',url:'/analytics',
                nonce:'test',journalNonce:'test',labels:{settings:'Settings'}};
        }, role==='opt' ? 'wholesale' : 'retail');
        await page.addScriptTag({content:read('../../lavka-customer-analytics/assets/storefront.js')});
    }
    if (!js) {
        assert.ok(await select.isVisible());
        assert.ok(await dialog.isHidden());
        if (role==='guest') assert.ok(await select.isDisabled());
        if (role==='opt') assert.equal(await dialog.count(),0);
        assert.equal(calls.length,0);
    } else if (role==='opt') {
        assert.equal(await dialog.count(),0);
        fail = true;
        await select.selectOption('22');
        await page.locator('.pc-store-error').waitFor();
        assert.equal(await select.inputValue(),'11');
        assert.equal(calls.length,1);
        assert.equal(writes,0);
        assert.deepEqual(journal,[]);
        fail = false;
        const recorded = page.waitForResponse(r => r.url()===site+'analytics' && r.request().postData().includes('code=warehouse_change'));
        const recalculated = page.waitForResponse(r => r.url()===site+'admin-ajax.php' && r.request().postData().includes('action=pc_recalc_alloc_plans'));
        await select.selectOption('22');
        await Promise.all([recorded,recalculated]);
        assert.equal(writes,1);
        assert.equal(calls.length,3);
        assert.deepEqual(journal,['warehouse_change']);
    } else {
        const uk = locale==='uk';
        await page.evaluate(() => {
            window.changes = 0;
            jQuery(document).on('ajaxSuccess', (_,xhr,settings,res) => {
                if (res && res.success && res.data.warehouse_changed) window.changes++;
            });
        });
        // The cart was empty at render. Other tabs and AJAX can change it before selection.
        stores = [11];
        await page.evaluate(() => jQuery(document.body).trigger('updated_wc_div').length);
        await select.selectOption('22');
        await dialog.waitFor();
        assert.equal(await page.locator('dialog[open]').count(),1);
        assert.equal(await page.locator('#pc-store-title').textContent(),uk ? 'Змінити магазин?' : 'Сменить магазин?');
        assert.equal(await page.locator('#pc-store-route').textContent(),uk ? 'Київ → Одеса' : 'Киев → Одесса');
        assert.match(await page.locator('#pc-store-cod').textContent(),uk ? /кожну посилку окремо/ : /каждую посылку отдельно/);
        assert.equal(await select.inputValue(),'11');
        const stay = dialog.locator('button[value="stay"]'), go = dialog.locator('button[value="switch"]');
        assert.ok(await stay.evaluate(el => document.activeElement===el));
        assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().bottom <= innerHeight));
        assert.ok((await go.boundingBox()).height >= 44);
        assert.ok(await go.evaluate(el => el.getBoundingClientRect().bottom <= innerHeight), 'Both actions visible on a small phone');
        if (mobile) await stay.tap(); else await page.keyboard.press('Escape');
        await ready();
        assert.equal(writes,0);
        assert.equal(calls.length,1);
        assert.equal(await page.evaluate(() => window.changes),0);
        assert.ok(await select.evaluate(el => document.activeElement===el));
        await select.selectOption('22');
        await dialog.waitFor();
        if (mobile) await go.tap();
        else { await page.keyboard.press('Tab'); await page.keyboard.press('Enter'); }
        await ready();
        assert.equal(await select.inputValue(),'22');
        assert.equal(calls.length,3);
        assert.equal(calls[2].confirm_from,'11');
        assert.equal(writes,1);
        assert.equal(await page.evaluate(() => window.changes),1);
        // No warning when switching to the only city in the cart.
        await select.selectOption('11');
        await ready();
        assert.equal(from,11);
        assert.equal(calls.length,4);
        stores = [11,22];
        await select.selectOption('22');
        await dialog.waitFor();
        fail = true;
        await go.click();
        await ready();
        assert.equal(await select.inputValue(),'11');
        assert.ok(await page.locator('.pc-store-error').isVisible());
        assert.equal(writes,2);
        // A second tab changes stores between the question and its confirmation.
        fail = false;
        await select.selectOption('22');
        await dialog.waitFor();
        from = 22;
        await go.click();
        await ready();
        assert.equal(await select.inputValue(),'22');
        assert.equal(writes,2);
        assert.ok(await page.locator('.pc-store-error').isVisible());
        stores = [];
        await select.selectOption('11');
        await ready();
        assert.equal(writes,3);
        assert.equal(from,11);
        assert.equal(await page.evaluate(() => window.changes),3);
        assert.ok(await page.locator('.pc-store-error').isHidden());
        assert.deepEqual(journal,[]);
    }
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS',width,role,locale,js?'AJAX':'no JS');
}
(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        await Promise.all([test(browser,320,'guest','uk'),test(browser,1280,'customer','ru_RU')]);
        await Promise.all([test(browser,320,'guest','uk',false),test(browser,1280,'opt','uk',false),test(browser,390,'opt','uk')]);
    } finally { await browser.close(); }
})().catch(err => {console.error(err); process.exitCode = 1;});
