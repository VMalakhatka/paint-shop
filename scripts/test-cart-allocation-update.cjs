const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '..');
const php = fs.readFileSync(path.join(root, 'wp-content/mu-plugins/pc-cart-guard.php'), 'utf8');
const script = php.match(/<<<'JS'\n([\s\S]*?)\nJS/)[1];
(async () => {
  const browser = await chromium.launch({headless: true, ...(process.env.CHROME_PATH ? {executablePath: process.env.CHROME_PATH} : {})});
  try {
    for (const width of [390, 1280]) {
      const page = await browser.newPage({viewport: {width, height: 850}});
      page.on('pageerror', error => console.error('Browser error:', error.message));
      await page.setContent(`<form class="woocommerce-cart-form"><table><tr class="cart_item"><td class="product-name"><a>Product</a><dl class="variation"><dt>Allocation</dt><dd>Kyiv - 1</dd><dt>Color</dt><dd>Red</dd></dl></td><td><input class="qty pc-cart-qty" name="cart[test][qty]" value="1" min="0" max="10"></td><td class="product-subtotal">10</td></tr></table></form><div class="cart_totals">10</div>`);
      await page.addScriptTag({path: process.env.WP_JQUERY || path.join(root, 'wp-includes/js/jquery/jquery.min.js')});
      await page.evaluate(() => {
        window.pcCartGuardUpdate = {ajaxUrl: '/unused', nonce: 'test', updating: 'Updating'};
        window.requests = 0;
        window.sent = [];
        jQuery.ajax = ({data}) => {
          window.requests++;
          window.sent.push([data.cart_item_key, data.quantity]);
          const qty = window.clampQty ?? Number(data.quantity);
          const metadata = window.emptyMetadata ? '' : `<dl class="variation"><dt>Allocation</dt><dd>${qty > 2 ? 'Kyiv - 2, Odesa - ' + (qty - 2) : 'Kyiv - ' + qty}</dd><dt>Color</dt><dd>Red</dd></dl>`;
          const deferred = jQuery.Deferred();
          const resolve = () => deferred.resolve({success: true, data: {cart_item_key: data.cart_item_key, quantity: qty, allowed_max: 10, subtotal_html: String(qty * 10), item_data_html: metadata, totals_html: `<div class="cart_totals">${qty * 10}</div>`, cart_empty: false}});
          if (window.hold) window.release = resolve;
          else setTimeout(resolve, 10);
          return deferred.promise();
        };
      });
      await page.addScriptTag({content: script});
      await page.evaluate(() => new Promise(resolve => jQuery(resolve)));
      const change = async (qty, expected) => {
        const previous = await page.evaluate(() => window.requests);
        await page.locator('input.qty').fill(String(qty));
        await page.locator('input.qty').dispatchEvent('change');
        await page.waitForFunction(p => window.requests > p && !document.querySelector('.pc-cart-item-updating'), previous);
        assert.equal(await page.locator('.product-subtotal').textContent(), String(expected * 10));
        assert.equal(await page.locator('input.qty').inputValue(), String(expected));
      };
      const field = page.locator('input.qty');
      const sent = () => page.evaluate(() => window.sent);
      await field.focus();
      await field.blur();
      await field.fill('4');
      await field.fill('');
      await page.waitForTimeout(540);
      await field.blur();
      await page.waitForTimeout(50);
      assert.equal(await field.inputValue(), '1');
      assert.deepEqual(await sent(), []);
      await change(3, 3);
      await field.blur();
      await page.waitForTimeout(80);
      assert.deepEqual(await sent(), [['test', 3]]);
      assert.match(await page.locator('.product-name').textContent(), /Kyiv - 2, Odesa - 1/);
      await change(1, 1);
      assert.equal(await page.locator('dl.variation').count(), 1);
      assert.match(await page.locator('.product-name').textContent(), /Kyiv - 1/);
      assert.match(await page.locator('.product-name').textContent(), /ColorRed/);
      assert.equal(await page.locator('.product-name a').textContent(), 'Product');
      await page.evaluate(() => { window.clampQty = 2; });
      await change(5, 2);
      assert.match(await page.locator('.product-name').textContent(), /Kyiv - 2/);
      await page.screenshot({path: `/tmp/cart-allocation-${width}.png`});
      await page.evaluate(() => { window.emptyMetadata = true; window.clampQty = null; });
      await change(1, 1);
      assert.equal(await page.locator('dl.variation').count(), 0);

      // Reverting to the original value while a new quantity is in flight must be sent.
      await page.evaluate(() => { window.hold = true; window.sent = []; });
      await field.fill('6');
      await field.blur();
      await page.waitForFunction(() => window.release);
      await field.focus();
      await field.blur();
      await field.fill('5');
      await field.fill('1');
      await page.evaluate(() => { window.hold = false; window.release(); });
      assert.equal(await field.inputValue(), '1');
      await page.waitForFunction(() => window.sent.length === 2 && !document.querySelector('.pc-cart-item-updating'));
      assert.equal(await page.locator('.cart_totals').textContent(), '10');
      assert.deepEqual(await sent(), [['test', 6], ['test', 1]]);

      // Two products share the serialized queue. Undoing a queued edit cancels it.
      await page.evaluate(() => {
        window.hold = true;
        window.release = null;
        window.sent = [];
        jQuery('.cart_item').clone().appendTo('tbody').find('input').attr('name', 'cart[second][qty]');
      });
      await field.first().fill('4');
      await field.first().blur();
      await page.waitForFunction(() => window.release);
      await field.last().fill('5');
      await field.last().blur();
      await page.waitForTimeout(60);
      await field.last().fill('1');
      await field.last().blur();
      await page.evaluate(() => { window.hold = false; window.release(); });
      await page.waitForTimeout(80);
      assert.deepEqual(await sent(), [['test', 4]]);
      await field.last().fill('0');
      await field.last().blur();
      await page.waitForFunction(() => document.querySelectorAll('.cart_item').length === 1);
      assert.deepEqual(await sent(), [['test', 4], ['second', 0]]);
      assert.equal(await field.inputValue(), '4');

      // An unknown outcome must never replay all quantities through the form.
      await page.evaluate(() => {
        window.fallbacks = 0;
        jQuery('form').on('submit', event => { event.preventDefault(); window.fallbacks++; });
        jQuery.ajax = () => jQuery.Deferred().reject({status: 503}).promise();
      });
      await field.fill('2');
      await field.blur();
      await page.waitForSelector('.pc-cart-retry');
      assert.equal(await field.inputValue(), '2');
      assert.equal(await page.evaluate(() => window.fallbacks), 0);
      assert.equal(await page.locator('.pc-cart-item-updating, .pc-cart-item-status').count(), 0);
      await page.close();
      console.log(`Cart allocation DOM ${width}px: OK`);
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
