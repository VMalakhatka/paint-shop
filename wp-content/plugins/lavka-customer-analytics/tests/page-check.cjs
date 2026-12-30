/* Local PHP configuration and parser-order fixtures only. No live shop, Google or Woo writes. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');
const fixture = JSON.parse(execFileSync('php', [path.join(__dirname, 'page-check.php'), '--fixture']));
const jquery = process.env.WP_JQUERY || path.resolve(root, '../../../wp-includes/js/jquery/jquery.js');

(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const [mode,permission,flags] of [
            ['full','granted_v2','111'], ['cut','granted_v2','010'], ['no-jquery','granted_v2','110'],
            ['no-supervisor','granted_v2','101'], ['missing-all','granted_v2','000'],
            ['late-consent','','111'], ['no-supervisor','denied',''], ['no-supervisor','granted',''],
            ['full','granted',''], ['cut','',''], ['withdraw','granted_v2','']
        ]) {
            const cut = ['cut','missing-all'].includes(mode);
            const missing = ['no-supervisor','missing-all','withdraw'].includes(mode);
            const page = await browser.newPage({viewport:{width:cut ? 375 : 1366,height:840}});
            const errors=[], calls=[];
            if (permission) await page.context().addCookies([{url:'https://shop.invalid/',name:'lca_consent',value:permission}]);
            const html = '<!doctype html><html><body><script>' + fixture.inline + '</script>' +
                '<script defer src="/storefront.js"></script><main>Catalog' +
                (cut ? '<section><p>Cut here' : '</main><footer></footer>' +
                    (mode==='no-jquery' ? '' : '<script defer src="/jquery.js"></script>') +
                    (mode==='withdraw' ? '<script>document.cookie="lca_consent=denied; path=/"</script>' : '') +
                    fixture.end + '</body></html>');
            page.on('pageerror', err => errors.push(err.name));
            await page.route('**/*', route => {
                const req=route.request(), url = new URL(req.url());
                if (url.hostname === 'www.googletagmanager.com') return route.fulfill({contentType:'text/javascript',body:''});
                if (url.hostname !== 'shop.invalid') return route.abort();
                if (url.pathname === '/') return route.fulfill({contentType:'text/html',body:html});
                if (url.pathname === '/storefront.js') return missing ? route.abort() :
                    route.fulfill({path:path.join(root,'assets/storefront.js')});
                if (url.pathname === '/jquery.js') return route.fulfill({path:jquery});
                if (url.pathname === '/admin-ajax.php') {
                    calls.push({ref:req.headers().referer, params:Object.fromEntries(new URLSearchParams(req.postData()))});
                    return route.fulfill({json:{success:true, data:{events:[]}}});
                }
                return route.abort();
            });
            await page.goto('https://shop.invalid/?private=hidden');
            if (mode === 'late-consent') {
                assert.equal(calls.length,0);
                await page.getByText('Allow analytics',{exact:true}).click();
            }
            await page.waitForLoadState('networkidle');
            assert.deepEqual(errors, [], mode);
            assert.equal(calls.length, flags || (permission==='granted' && !missing) ? 1 : 0, mode);
            if (calls.length) {
                const {ref,params} = calls[0];
                assert.equal(ref, undefined);
                assert.equal(params.page_check, flags ? 'home.test.'+flags : undefined, mode);
                assert.equal(params.action, 'lca_events');
                assert.equal(params.observation_only, missing ? '1' : undefined);
                if (missing) assert.deepEqual(Object.keys(params).sort(), ['action','nonce','observation_only','page_check']);
                assert(!JSON.stringify(params).includes('hidden'));
            }
            await page.close();
        }
        console.log('PASS: PHP and browser page signals, missing assets, truncated markup, basic and updated consent, withdrawal');
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
