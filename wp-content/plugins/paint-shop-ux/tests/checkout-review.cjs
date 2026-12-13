/* Offline Woo fragment/overlay contract. No order endpoint or analytics transport. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const assets = path.resolve(__dirname, '../assets');

(async () => {
    const browser = await chromium.launch({channel:'chrome', headless:true});
    try {
        for (const width of [320, 390, 1280]) {
            const page = await browser.newPage({viewport:{width,height:620},hasTouch:true});
            const errors = [];
            page.on('pageerror', e => errors.push(e.message));
            await page.setContent(
                '<form class="checkout"><input type="radio" name="shipping_method[0]" id="shipping_method_0_pickup" checked>' +
                '<div style="height:1300px"></div><div class="woocommerce-checkout-payment" style="position:relative">' +
                '<div class="woocommerce-terms-and-conditions-wrapper"><label><input id="terms" type="checkbox" checked>Terms</label></div>' +
                '<button id="place_order" type="submit">Card</button></div><div style="height:500px"></div></form>');
            await page.addScriptTag({path:process.env.WP_JQUERY || path.resolve(assets,'../../../../wp-includes/js/jquery/jquery.js')});
            await page.addStyleTag({path:path.join(assets,'checkout-comfort.css')});
            await page.evaluate(() => {
                window.psuCheckoutReview = {updating:'Updating', failed:'Failed', retry:'Recalculate'};
                window.counts = {blocked:0, sent:0, updates:0};
                const $ = jQuery;
                $(document.body).on('psu_review_blocked', () => counts.blocked++)
                    .on('update_checkout', () => counts.updates++);
                document.addEventListener('submit', event => {event.preventDefault(); counts.sent++;}, true);
                window.begin = () => {
                    const radio = document.querySelector('input[type=radio]');
                    radio.focus();
                    window.args = {current_target:radio};
                    $(document.body).trigger('update_checkout', [args]);
                    window.req = {};
                    $(document).trigger('ajaxSend', [req, {url:'/?wc-ajax=update_order_review'}]);
                    $('.woocommerce-checkout-payment').append('<div class="blockOverlay" style="position:absolute;inset:0"></div>');
                    document.querySelector('#place_order').scrollIntoView({block:'center'});
                };
            });
            await page.addScriptTag({path:path.join(assets,'checkout-comfort.js')});
            await page.evaluate(() => new Promise(resolve => jQuery(() => resolve(true))));
            await page.evaluate(() => begin());
            const button = page.locator('#place_order');
            assert.equal(await button.textContent(),'Updating');
            assert.equal(await page.locator('#terms').evaluate(x=>x.offsetWidth),24);
            const box = await button.boundingBox();
            await page.touchscreen.tap(box.x+4,box.y-10);
            assert.equal(await page.evaluate(()=>counts.blocked),0,'ignore the overlay outside the button');
            await page.touchscreen.tap(box.x+5,box.y+5);
            await page.evaluate(() => document.querySelector('form').requestSubmit());
            assert.deepEqual(await page.evaluate(()=>counts),{blocked:1,sent:0,updates:1});
            await page.evaluate(() => {
                const $ = jQuery;
                $('input[type=radio]').replaceWith($('input[type=radio]').clone());
                if (args.current_target) document.getElementById(args.current_target.id).focus();
                $('.blockOverlay').remove();
                $(document.body).trigger('updated_checkout',[{has_errors:false}]);
                $(document).trigger('ajaxComplete',[req]);
            });
            assert.equal(await page.evaluate(()=>document.activeElement.id),'shipping_method_0_pickup');
            assert.equal((await button.boundingBox()).y, box.y, 'no jump back to delivery');
            assert.equal(await button.textContent(),'Card');
            assert.equal(await button.getAttribute('aria-disabled'),null);
            await page.evaluate(() => {
                begin();
                const old = req;
                begin();
                jQuery(document).trigger('ajaxComplete',[old]);
            });
            assert.equal(await button.textContent(),'Updating','superseded response must not unlock');
            await page.evaluate(() => {
                jQuery(document).trigger('ajaxError',[req,{},'failed']).trigger('ajaxComplete',[req]);
                document.querySelector('form').requestSubmit();
            });
            await page.locator('.psu-review-error button').click();
            assert.equal(await page.evaluate(()=>counts.sent),0);
            assert.equal(await page.evaluate(()=>counts.updates),4);
            await page.evaluate(() => {
                begin();
                jQuery('.blockOverlay').remove();
                jQuery('#place_order').text('Pay on delivery');
                jQuery(document.body).trigger('updated_checkout',[{has_errors:false}]);
                jQuery(document).trigger('ajaxComplete',[req]);
            });
            assert.equal(await page.locator('.psu-review-error').count(),0);
            assert.equal(await button.textContent(),'Pay on delivery');
            await button.click();
            assert.equal(await page.evaluate(()=>counts.sent),1);
            assert.deepEqual(errors,[]);
            await page.close();
            console.log(width+'px checkout recalculation passed');
        }
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
