const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const css = file => readFileSync(path.join(__dirname, '../../wp-content', file), 'utf8');
const mobileCart = css('plugins/paint-shop-ux/assets/mobile-cart.css');
const consent = css('plugins/lavka-customer-analytics/assets/consent.css');
const footer = css('mu-plugins/lavka-ajax-json-compat/mobile-footer.css');
const markup = '<meta name="viewport" content="width=device-width, initial-scale=1">' +
    '<style>body{margin:0}.page{height:180vh} #checkout{display:block;padding:14px}</style>' +
    '<body class="psu-mobile-cart-visible"><main class="page"></main><button id="checkout">Checkout</button>' +
    '<div class="psu-mobile-cart-space"></div><div class="psu-mobile-cart"><b>1</b>' +
    '<a class="psu-mobile-cart__link" href="#cart">Cart</a></div><button class="lca-preferences">Settings</button>' +
    '<div id="gps-license-footer" style="position:fixed;bottom:0;left:0;right:0;z-index:2147483647;' +
    'box-sizing:border-box;width:100%;background:#1f2937;color:white;text-align:center;padding:6px 12px">' +
    'Patched PHP for CentOS 7 by GetPageSpeed - free for personal and evaluation use. ' +
    '<a href="#license">Commercial use requires a subscription</a></div>';

test('Mobile controls and host notice are independently tappable', async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN});
    try {
        for (const [width, height, touch] of [[320,640,true], [390,844,true], [844,390,true], [1280,800,false]]) {
            const page = await browser.newPage({viewport:{width,height}, hasTouch:touch, isMobile:touch});
            try {
                await page.setContent(markup);
                await page.addStyleTag({content: mobileCart + consent});
                await page.addStyleTag({content: footer});
                const notice = page.locator('#gps-license-footer');
                assert.equal(await notice.evaluate(el => getComputedStyle(el).position), touch ? 'static' : 'fixed');
                if (!touch) continue;
                if (width < 768) {
                    const cart = page.locator('.psu-mobile-cart__link');
                    await cart.tap({timeout:2000});
                    assert.equal(await page.evaluate(() => location.hash), '#cart');
                }
                await page.evaluate(() => scrollTo(0, document.documentElement.scrollHeight));
                assert.ok(await notice.evaluate(el => el.getBoundingClientRect().top >= 0 &&
                    el.getBoundingClientRect().bottom <= innerHeight && el.scrollWidth <= innerWidth));
                await notice.getByRole('link').tap({timeout:2000});
                assert.equal(await page.evaluate(() => location.hash), '#license');
                // The checkout itself has no floating catalog cart.
                await page.evaluate(() => {
                    document.body.classList.remove('psu-mobile-cart-visible');
                    document.querySelector('.psu-mobile-cart').remove();
                    document.querySelector('#checkout').onclick = e => { e.target.dataset.tapped = 'yes'; };
                });
                await page.locator('#checkout').tap({timeout:2000});
                assert.equal(await page.locator('#checkout').getAttribute('data-tapped'), 'yes');
            } finally { await page.close(); }
        }
    } finally { await browser.close(); }
});
