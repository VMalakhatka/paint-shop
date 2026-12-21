/* Offline integration with local WP jQuery, Woo tabs and the shipped Ukrainian translation. */
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');

const root = process.env.WP_ROOT || path.resolve(__dirname, '../../../..');
const read = file => readFileSync(path.resolve(__dirname, file), 'utf8');
const woo = path.join(root, 'wp-content/plugins/woocommerce/assets');
const [link, form] = JSON.parse(execFileSync('php', [path.join(__dirname, 'product-review-ui.php'), '--fixture']));
const css = [path.join(root, 'wp-content/themes/generatepress/assets/css/main.min.css'),
    path.join(woo, 'css/woocommerce.css'), '../assets/storefront.css', '../assets/single-product.css', '../assets/product-reviews.css'].map(read).join('\n');
const html = '<!doctype html><html lang="uk"><meta charset="utf-8"><meta name="viewport" content="width=device-width">' +
    '<style>' + css + '</style><body class="woocommerce single-product psu-storefront psu-product-page">' +
    '<div id="content"><div class="psu-product-content"><main id="main" class="psu-product-main"><article class="product psu-product">' +
    '<div class="summary" style="float:none;width:auto;height:650px"><h1 class="product_title">Лак</h1>' + link + '</div>' +
    '<div class="psu-product__details"><div class="woocommerce-tabs wc-tabs-wrapper"><ul class="tabs wc-tabs">' +
    '<li><a href="#tab-description" role="tab">Опис</a></li><li class="reviews_tab"><a href="#tab-reviews" role="tab">Відгуки</a></li></ul>' +
    '<div class="panel wc-tab" id="tab-description">Лак</div><div class="panel wc-tab" id="tab-reviews">' +
    '<div id="reviews">' + form + '</div></div></div></div></article></main></div></div>' +
    '<script>var wc_single_product_params = {};</script><script src="/jquery.js"></script><script src="/woo.js"></script></body></html>';
const start = 'https://store.test/product/';
const scripts = {
    '/jquery.js': read(path.join(root, 'wp-includes/js/jquery/jquery.min.js')),
    '/woo.js': read(path.join(woo, 'js/frontend/single-product.js'))
};

(async () => {
    const browser = await chromium.launch({channel:'chrome', headless:true});
    try {
        for (const width of [320, 1280]) for (const js of [true, false]) {
            const page = await browser.newPage({javaScriptEnabled:js, viewport:{width, height:800}, hasTouch:width < 600});
            page.setDefaultTimeout(15000);
            const errors = [], posts = [];
            page.on('pageerror', e => errors.push(e.message));
            await page.route('**/*', route => {
                const req = route.request();
                const url = new URL(req.url());
                if (url.origin !== new URL(start).origin) return route.abort();
                if (scripts[url.pathname]) return route.fulfill({contentType:'application/javascript', body:scripts[url.pathname]});
                if (url.pathname === '/wp-admin/admin-post.php' && req.method() === 'POST') {
                    posts.push(new URLSearchParams(req.postData()));
                    return route.fulfill({status:200, body:'OK'});
                }
                if (url.pathname === '/product/') return route.fulfill({contentType:'text/html; charset=utf-8', body:html});
                return route.abort();
            });
            await page.goto(start);
            if (js) {
                await page.locator('#tab-description:visible').waitFor();
                await page.locator('#tab-reviews').waitFor({state:'hidden'});
            }
            await page.getByRole('link', {name:'Залишити перший відгук'}).click();
            await page.waitForURL(start + '#reviews');
            const panel = page.locator('#reviews');
            await panel.waitFor();
            assert.ok(await panel.evaluate(el => el.getBoundingClientRect().top >= -1 && el.getBoundingClientRect().top < innerHeight));
            if (js) {
                await page.locator('li.reviews_tab.active').waitFor();
                await page.reload();
                await page.locator('li.reviews_tab.active').waitFor();
            }
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            const field = page.locator('textarea');
            const submit = page.getByRole('button');
            assert.equal(await field.getAttribute('maxlength'), '3000');
            assert.equal(await page.locator('.psu-review-help').getAttribute('href'), '/help/#vidhuky');
            assert.equal(await page.locator('input:checked').count(), 0);
            await submit.click();
            assert.equal(posts.length, 0);
            const third = page.getByRole('radio', {name:'3 з 5'});
            assert.ok((await third.boundingBox()).width >= 44);
            if (width < 600) await third.tap(); else await third.click();
            assert.ok(await third.isChecked());
            await third.press('ArrowRight');
            assert.ok(await page.getByRole('radio', {name:'4 з 5'}).isChecked());
            assert.equal(await page.locator('.psu-review-stars svg').evaluateAll(nodes =>
                nodes.filter(n => getComputedStyle(n).fill !== 'none').length), 4);
            await field.fill('Досвід використання лаку');
            if (process.env.PSU_REVIEW_SCREENSHOT && width === 1280 && js) {
                await field.blur();
                await page.locator('.psu-review-form').screenshot({path:process.env.PSU_REVIEW_SCREENSHOT});
            }
            await Promise.all([page.waitForNavigation(),submit.click()]);
            assert.equal(posts.length, 1);
            assert.deepEqual(Object.fromEntries(posts[0]), {action:'psu_product_review', product_id:'33', review_id:'0',
                psu_review_nonce:'psu_product_review_33_0', rating:'4', review_text:'Досвід використання лаку'});
            assert.deepEqual(errors, []);
            await page.close();
            console.log('PASS', width, js ? 'Woo tabs' : 'no JS', 'review form');
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
