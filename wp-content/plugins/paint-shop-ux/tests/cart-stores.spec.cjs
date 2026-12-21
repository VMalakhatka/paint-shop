/** Offline classic Woo layout. PHP fixture supplies actual server-rendered summary and row markers. */
const path = require('node:path');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const plugin = path.resolve(__dirname, '..');
const wp = process.env.WP_ROOT || path.resolve(plugin, '../../..');
const fixture = JSON.parse(execFileSync('php', [path.join(__dirname, 'cart-stores.php'), '--html']));
const products = [
    ['blue','Фарба акрилова, синя', 120, 2, '#395e9e'],
    ['red','Фарба для скла, кармін', 160, 1, '#ad3e45'],
    ['lime','Фарба акрилова, зелена', 120, 1, '#629050'],
    ['gold','Контур для скла, золотий', 140, 1, '#c18e2b']
];
function row([key,name,price,qty,color]) {
    return `<tr class="cart_item" data-key="${key}">
        <td class="product-remove"><a class="remove" href="#">×</a></td>
        <td class="product-thumbnail"><span style="display:inline-block;width:38px;height:38px;border-radius:50%;background:${color}"></span></td>
        <td class="product-name"><a href="#">${name}</a>${fixture.markers[key]}</td>
        <td class="product-price" data-title="Ціна">${price},00 ₴</td>
        <td class="product-quantity" data-title="Кількість"><div class="quantity"><input class="qty" type="number" value="${qty}" name="cart[${key}][qty]"></div></td>
        <td class="product-subtotal" data-title="Проміжний підсумок">${price*qty},00 ₴</td></tr>`;
}
const markup = `<!doctype html><html lang="uk"><meta charset="utf-8"><body class="woocommerce-cart woocommerce-page">
<main id="content" class="woocommerce"><h1>Кошик</h1>
<form class="woocommerce-cart-form"><table class="shop_table shop_table_responsive cart">
<thead><tr><th class="product-remove"></th><th class="product-thumbnail"></th><th class="product-name">Товар</th>
<th class="product-price">Ціна</th><th class="product-quantity">Кількість</th><th class="product-subtotal">Сума</th></tr></thead>
<tbody>${products.map(row).join('')}<tr><td class="actions" colspan="6"><button type="button">Оновити кошик</button></td></tr></tbody>
</table></form><div class="cart_totals">${fixture.initial}</div></main></body></html>`;

(async () => {
    const browser = await chromium.launch({headless:true, executablePath:process.env.CHROME_BIN || undefined, args:['--disable-background-networking']});
    try {
        const page = await browser.newPage();
        await page.route('**/*', route => route.abort());
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.setContent(markup);
        for (const file of ['woocommerce-layout','woocommerce-smallscreen','woocommerce']) {
            const css = await page.addStyleTag({path:path.join(wp, 'wp-content/plugins/woocommerce/assets/css', file+'.css')});
            if (file==='woocommerce-smallscreen') await css.evaluate(el => el.media='(max-width:768px)');
        }
        await page.addStyleTag({content:'body{margin:0;font:16px/1.45 system-ui;color:#302a25}main{max-width:950px;padding:12px;margin:auto}h1{font-size:28px;margin:6px 0 18px}a{color:#8f4329}button{padding:9px 14px;border:1px solid #ccc;border-radius:5px;background:white}'});
        await page.addStyleTag({path:path.join(plugin, 'assets/cart-layout.css')});
        await page.addScriptTag({path:path.join(wp, 'wp-includes/js/jquery/jquery.min.js')});
        await page.evaluate(() => {
            window.rows = Array.from(document.querySelectorAll('tr.cart_item'));
            window.originalInputs = Array.from(document.querySelectorAll('input.qty'));
            window.blurs = 0;
            window.originalInputs.forEach(input => input.addEventListener('blur', () => window.blurs++));
        });
        assert(await page.locator('.psu-cart-stores').isVisible(), 'Useful summary without JS');
        await page.addScriptTag({path:path.join(plugin, 'assets/cart-stores.js')});
        await page.locator('.psu-cart-store-heading').first().waitFor();
        const keys = () => page.locator('tr.cart_item').evaluateAll(rows => rows.map(row=>row.dataset.key));
        const grouped = ['blue','lime','red','gold'];
        assert.deepEqual(await keys(),grouped);
        assert.equal(await page.locator('.psu-cart-store-heading').count(),2);
        for (const width of [320,390,768,1024]) {
            await page.setViewportSize({width,height:920});
            assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth), 'No horizontal overflow '+width);
            assert(await page.locator('.psu-cart-store-heading').first().isVisible());
            assert.equal(await page.locator('input.qty:visible').count(),4);
        }
        if (process.env.CART_STORES_PREVIEW) await page.locator('#content').screenshot({path:process.env.CART_STORES_PREVIEW});
        const update = async html => page.evaluate(html => {
            jQuery('.cart_totals').replaceWith('<div class="cart_totals">'+html+'</div>');
            jQuery(document.body).trigger('updated_cart_totals').trigger('updated_wc_div');
        }, html);
        await page.locator('[data-key="blue"] input').fill('3');
        await update(fixture.updated);
        assert.match(await page.locator('.psu-cart-store-heading').first().textContent(),/480,00/);
        await update(fixture.split);
        assert.equal(await page.locator('.psu-cart-store-heading').count(),3);
        assert.deepEqual(await keys(),['red','gold','lime','blue']);
        assert.equal(await page.locator('[data-key="blue"] input').inputValue(),'3');
        assert(await page.evaluate(()=>window.blurs===0 && document.activeElement===window.originalInputs[0]), 'No blur while regrouping');
        await update(fixture.partial);
        assert.equal(await page.locator('.psu-cart-store-heading .amount').count(),0);
        await update('');
        assert.deepEqual(await keys(),products.map(item=>item[0]));
        assert.equal(await page.locator('.psu-cart-store-heading,.psu-cart-stores__intro').count(),0);
        assert(await page.evaluate(()=>window.rows.every(row=>row.isConnected) && window.originalInputs.every(input=>input.isConnected)));
        assert.equal(await page.locator('.woocommerce-cart-form .actions').count(),1);
        await update(fixture.initial);
        await page.evaluate(() => {
            const form = document.querySelector('.woocommerce-cart-form');
            const replacement = form.cloneNode(true);
            replacement.querySelector('[data-psu-cart-line]').remove();
            form.replaceWith(replacement);
            jQuery(document.body).trigger('updated_wc_div');
        });
        assert(await page.locator('.psu-cart-stores').isVisible(), 'Restore summary when replacement rows no longer match');
        assert.equal(await page.locator('.psu-cart-store-heading').count(),0);
        assert.deepEqual(errors,[]);
        console.log('Cart stores browser checks passed');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error); process.exitCode=1;});
