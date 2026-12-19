/* Offline integration. Set WP_ROOT to a local WordPress installation with WooCommerce. */
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const {chromium} = require('playwright');
const root = process.env.WP_ROOT || path.resolve(__dirname, '../../../..');
const read = file => readFileSync(path.resolve(__dirname, file), 'utf8');
const fragment = execFileSync('php', [path.join(__dirname, 'catalog-actions.php'), '--html'], {encoding:'utf8'});
const css = ['../../paint-core/assets/css/catalog-qty.css','../assets/storefront.css','../assets/catalog-cards.css'].map(read).join('\n');
const html = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width">' +
    '<style>'+css+'</style><body class="woocommerce psu-catalog psu-storefront"><div id="content"><main id="main">'+fragment+'</main></div>' +
    '<script>var wc_add_to_cart_params={wc_ajax_url:"/?wc-ajax=%%endpoint%%",cart_redirect_after_add:"no",is_cart:true};</script>' +
    '<script src="/jquery.js"></script><script src="/woo.js"></script><script src="/qty.js"></script>';
const files = {
    '/jquery.js': read(path.join(root, 'wp-includes/js/jquery/jquery.min.js')),
    '/woo.js': read(path.join(root, 'wp-content/plugins/woocommerce/assets/js/frontend/add-to-cart.js')),
    '/qty.js': read('../../paint-core/assets/js/catalog-qty.js')
};
(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    let posts = [];
    const server = http.createServer((req, res) => {
        const url = new URL(req.url, site);
        if (req.method === 'POST') {
            let body = '';
            req.on('data', chunk => body += chunk);
            req.on('end', () => {
                posts.push([url.pathname, url.searchParams.get('wc-ajax'), new URLSearchParams(body)]);
                if (url.searchParams.get('wc-ajax') === 'add_to_cart') {
                    res.writeHead(200, {'Content-Type':'application/json'});
                    res.end(JSON.stringify({fragments:{},cart_hash:'test'}));
                } else {
                    res.writeHead(302, {Location:entry});
                    res.end();
                }
            });
            return;
        }
        const file = files[url.pathname];
        res.writeHead(200, {'Content-Type':file?'application/javascript':'text/html; charset=utf-8'});
        res.end(file || html.replaceAll('https://store.test/', site + '/'));
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const site = 'http://127.0.0.1:' + server.address().port;
    const entry = site + '/category/paint/page/3/?pp=24';
    try {
        for (const width of [320,390,1280]) for (const js of [true,false]) {
            const page = await browser.newPage({javaScriptEnabled:js,viewport:{width,height:800},hasTouch:width<600});
            page.setDefaultTimeout(4500);
            const errors = [];
            posts = [];
            page.on('pageerror', e => errors.push(e.message));
            await page.route('**/*', route => new URL(route.request().url()).origin === site ? route.continue() : route.abort());
            await page.goto(entry);
            if (js) await page.evaluate(() => new Promise(resolve => jQuery(() => resolve(true))));
            const card = page.locator('li.product').first();
            const button = card.getByRole('button',{name:'Add paint'});
            assert.equal(await page.locator('a[href*="add-to-cart"], .psu-per-page a').count(),0);
            assert.equal(await page.locator('li.product').nth(1).locator('button[name="add-to-cart"]').isDisabled(),true);
            assert.equal(await page.locator('li.product').nth(3).locator('a').getAttribute('href'),'/p/choices/');
            assert.equal(posts.length,0);
            if (js) {
                await card.locator('.loop-qty-plus').click();
                assert.equal(await button.getAttribute('data-quantity'),'2');
                if (width < 600) await button.tap(); else await button.press('Enter');
                await card.getByText('(2)',{exact:true}).waitFor();
                assert.equal(posts[0][1],'add_to_cart');
                assert.equal(posts[0][2].get('product_id'),'98');
                assert.equal(await card.locator('.loop-qty').getAttribute('max'),'1');
                assert.equal(await button.getAttribute('data-quantity'),'1');
                assert.equal(page.url(),entry);
            } else {
                await card.locator('.loop-qty').fill('2');
                await Promise.all([page.waitForNavigation(),button.click()]);
                assert.equal(posts[0][0],'/category/paint/page/3/');
                assert.equal(posts[0][2].get('add-to-cart'),'98');
                assert.equal(posts[0][2].get('pc_loop_buy'),'1');
                await page.reload();
            }
            assert.equal(posts[0][2].get('quantity'),'2');
            assert.equal(posts.length,1);
            for (const n of ['12','48','24']) {
                await Promise.all([page.waitForNavigation(),page.locator('.psu-per-page button[value="'+n+'"]').click()]);
                const u = new URL(page.url());
                assert.equal(u.pathname,'/category/paint/');
                assert.deepEqual(u.searchParams.getAll('pp'),[n]);
                assert.deepEqual(u.searchParams.getAll('location[]'),['one','two']);
                assert.equal(u.searchParams.get('unit'),'50 ml');
                assert.equal(u.searchParams.get('catalog_search'),'Blue&Red');
                assert.equal(u.searchParams.get('orderby'),'price');
                assert.equal(u.searchParams.get('in_stock'),'1');
                for (const k of ['per_page','paged','add-to-cart','_wpnonce']) assert(!u.searchParams.has(k));
            }
            assert.equal(posts.length,1);
            if (js) {
                // Starting on a fresh card, take the full remaining stock in one click.
                await page.evaluate(() => new Promise(resolve => jQuery(() => resolve(true))));
                await card.locator('.loop-qty-plus').click();
                await card.locator('.loop-qty-plus').click();
                await button.click();
                await card.locator('button[name="add-to-cart"]:disabled').waitFor();
                assert.equal(posts.length,2);
                assert.equal(posts[1][2].get('quantity'),'3');
                assert.equal(await card.locator('.loop-qty').isDisabled(),true);
            }
            assert.deepEqual(errors,[]);
            await page.close();
            console.log('PASS',width,js?'Woo AJAX':'native POST','and 12/24/48');
        }
    } finally { server.close(); await browser.close(); }
})().catch(err => {console.error(err); process.exitCode = 1;});
