// Offline integration: real jQuery, classic cart handlers and a synthetic same-origin AJAX service.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '..');
const php = fs.readFileSync(path.join(root, 'wp-content/mu-plugins/pc-cart-guard.php'), 'utf8');
const script = php.match(/<<<'JS'\n([\s\S]*?)\nJS/)[1];
const css = php.match(/\$css = '([\s\S]*?)';/)[1];
const wc = process.env.WP_WOO_CART || path.join(root, 'wp-content/plugins/woocommerce/assets/js/frontend/cart.js');
const row = id => `<tr class="cart_item"><td class="product-remove"><a href="#remove">×</a></td>
<td class="product-name">Product ${id}</td><td class="product-quantity"><div class="quantity">
<input type="number" class="qty pc-cart-qty" name="cart[${id}][qty]" data-product-id="${id==='a'?42:43}" data-cart-item-key="${id}" value="1" min="0" max="20"></div></td>
<td class="product-subtotal">10</td></tr>`;
const totals = '<div class="cart_totals"><div class="wc-proceed-to-checkout"><a href="#checkout" class="checkout-button">Checkout</a></div></div>';
const html = `<!doctype html><meta name="viewport" content="width=device-width"><body class="woocommerce-cart">
<div class="woocommerce-notices-wrapper"></div><form class="woocommerce-cart-form" method="post" action="/cart">
<table class="cart"><tbody>${row('a')}${row('b')}</tbody></table>
<button type="submit" name="update_cart">Update</button></form>${totals}`;
const update = 'pc_cart_update_item', refresh = 'pc_cart_refresh_nonce';
const deny = [403, '-1'];
const fresh = nonce => [200, {success:true, data:{nonce}}];

async function scenario(browser, width) {
  const page = await browser.newPage({viewport:{width,height:855}, isMobile:width < 500, hasTouch:width < 500});
  page.setDefaultTimeout(4500);
  const errors = [], calls = [], responses = [], unrelated = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('**/*', async route => {
    const req = route.request();
    if (req.url() === 'https://cart.test/' && req.method() === 'GET') return route.fulfill({contentType:'text/html',body:html});
    if (req.url() !== 'https://cart.test/ajax' || req.method() !== 'POST') {
      unrelated.push(req.url()); return route.abort();
    }
    const {action,cart_item_key:key,quantity,nonce,confirmed_quantity} = Object.fromEntries(new URLSearchParams(req.postData()));
    calls.push([action,key,quantity ?? confirmed_quantity,nonce]);
    if (req.headers()['x-requested-with'] !== 'XMLHttpRequest' || req.headers().origin !== 'https://cart.test') errors.push('bad origin');
    const reply = await responses.shift();
    if (reply === 'disconnect') return route.abort('failed');
    const [status,data] = reply || [200,{success:true,data:{cart_item_key:key,quantity:Number(quantity),allowed_max:20,
      subtotal_html:String(Number(quantity)*10),totals_html:totals,cart_empty:false}}];
    return route.fulfill({status, contentType:'application/json',body:typeof data === 'string' ? data : JSON.stringify(data)});
  });
  await page.goto('https://cart.test/');
  await page.addStyleTag({path:path.join(root,'wp-content/plugins/paint-shop-ux/assets/cart-layout.css')});
  await page.addStyleTag({content:css});
  await page.addScriptTag({path:process.env.WP_JQUERY || path.join(root,'wp-includes/js/jquery/jquery.min.js')});
  await page.evaluate(() => {
    window.pcCartGuardUpdate = {ajaxUrl:'/ajax',nonce:'old',updating:'Updating',retry:'Recalculate',failed:'Check quantity',changed:'Reload',unsaved:'Check item'};
    window.signals = [];
    document.addEventListener('pc_cart_diagnostic', e => window.signals.push(e.detail));
    Object.assign(window.pcCartGuardUpdate, {
      continuing:'Updating, please wait…', review:'Check the adjusted quantity',
      adjusted:'You entered %1$d. Available: %2$d.'
    });
    window.wc_cart_params = {wc_ajax_url:'/?wc-ajax=%%endpoint%%'};
    window.forms = 0;
    document.addEventListener('submit',e=>{window.forms++;e.preventDefault();},true);
  });
  if (fs.existsSync(wc)) await page.addScriptTag({path:wc});
  await page.addScriptTag({content:script});
  await page.evaluate(() => new Promise(resolve => jQuery(resolve)));
  const a = page.locator('input.qty').first(), b = page.locator('input.qty').last();
  const retry = page.locator('.pc-cart-retry'), checkout = page.locator('.checkout-button');
  const idle = () => page.waitForFunction(()=>!document.body.classList.contains('pc-cart-unsaved'));
  const edit = async (field,value) => { await field.fill(value); await field.press('Enter'); };
  const failed = async () => {
    await retry.waitFor();
    assert.equal(await page.locator('.pc-cart-item-updating,.pc-cart-item-status').count(),0);
    assert.equal(await page.locator('.pc-cart-problem').count(),1);
  };

  // Keep the queue locked during renewal and collapse in-flight edits to the newest value.
  let release;
  const renewal = page.waitForRequest(req=>req.postData()?.includes('action='+refresh));
  responses.push(deny,new Promise(resolve=>{release=resolve;}));
  await edit(a,'2');
  await renewal;
  await page.waitForFunction(()=>window.jQuery.active === 1);
  assert.deepEqual(calls,[[update,'a','2','old'],[refresh,'a','1',undefined]]);
  await edit(b,'4'); await edit(a,'5');
  await checkout.click();
  assert.equal(await page.evaluate(()=>location.hash),'');
  release(fresh('next'));
  await idle();
  assert.deepEqual(calls.slice(2),[[update,'a','5','next'],[update,'b','4','next']]);
  assert.equal(await a.inputValue(),'5');
  assert.equal(await page.locator('.product-subtotal').first().textContent(),'50');

  await page.waitForURL('https://cart.test/#checkout');
  assert.equal(await page.evaluate(()=>window.signals[0].code),'recovered');
  await page.evaluate(()=>history.replaceState(null,'','/'));

  // A second denial must stop, including on blur/Enter or a second checkout click.
  responses.push(deny,fresh('last'),deny);
  await edit(a,'7'); await failed();
  await checkout.click(); await a.press('Enter');
  await page.locator('[name=update_cart]').evaluate(button=>{button.disabled=false; button.click();});
  assert.equal(await a.inputValue(),'7');
  assert.equal(await page.evaluate(()=>location.hash),'');
  assert.equal(calls.length,7);
  await edit(b,'6'); await edit(a,'8');
  await retry.click(); await idle();
  assert.deepEqual(calls.slice(7),[[update,'a','8','last'],[update,'b','6','last']]);

  for (const [i,response] of [[403,'denied'],[409,{data:{notices:'Limit'}}],[503,'unavailable'],
      [200,'bad JSON'],[200,{success:false}], 'disconnect'].entries()) {
    const n=calls.length, qty=String(i+9);
    responses.push(response);
    await edit(a,qty); await failed();
    if (i===1) assert.equal(await page.locator('.woocommerce-notices-wrapper').textContent(),'Limit');
    await a.focus(); await a.blur(); await page.waitForTimeout(45);
    assert.equal(await a.inputValue(),qty);
    assert.deepEqual(calls.slice(n),[[update,'a',qty,'last']]);
    await retry.click(); await idle();
    assert.equal(calls.length,n+2);
  }

  // Shorten the actual jQuery timeout in this fixture only. Do not retry
  // a write after losing its response, even if the shopper leaves the field.
  await page.evaluate(() => {
    let once = true;
    jQuery.ajaxPrefilter(options => {
      if (once && options.timeout === 20000) { options.timeout = 100; once = false; }
    });
  });
  const beforeTimeout = calls.length;
  let finishTimeout;
  responses.push(new Promise(resolve=>{finishTimeout=resolve;}));
  await edit(a,'15'); await failed();
  await a.focus(); await a.blur();
  assert.equal(await a.inputValue(),'15');
  assert.equal(calls.length,beforeTimeout+1);
  finishTimeout('disconnect');
  const fit = await retry.evaluate(button => {
    button.textContent = 'Перерахувати кошик';
    const box = button.getBoundingClientRect();
    return box.left >= 0 && box.right <= innerWidth && box.height >= 44 && button.scrollWidth <= button.clientWidth;
  });
  assert.equal(fit,true);
  await retry.click(); await idle();

  // Undo the edit during renewal. There is no reason to write the old value.
  const undoStart = calls.length;
  const waiting = page.waitForRequest(req=>req.postData()?.includes('action='+refresh));
  responses.push(deny,new Promise(resolve=>{release=resolve;}));
  await edit(a,'12'); await waiting;
  await edit(a,'15'); release(fresh('undo'));
  await idle();
  assert.deepEqual(calls.slice(undoStart),[[update,'a','12','last'],[refresh,'a','15',undefined]]);

  // A pre-flight stock cap is visible and cancels automatic navigation.
  const signals = () => page.evaluate(()=>window.signals);
  let hold;
  responses.push(new Promise(resolve=>{hold=resolve;}));
  await edit(a,'25');
  await page.waitForFunction(()=>window.jQuery.active === 1);
  const warning = page.locator('.pc-cart-adjustment');
  assert.match(await warning.innerText(), /25.+20/);
  assert.equal(await a.inputValue(),'20');
  await checkout.click();
  hold([200,{success:true,data:{cart_item_key:'a',quantity:20,allowed_max:20,totals_html:totals}}]);
  await idle();
  assert.equal(await page.evaluate(()=>location.hash),'');
  assert.deepEqual((await signals()).at(-1),{code:'adjusted',product:42,requested:25,accepted:20});
  assert.equal(await page.locator('.pc-cart-wait').innerText(),'Check the adjusted quantity');
  // No AJAX is necessary for a cap equal to the last saved quantity.
  const beforeCap = calls.length;
  await edit(a,'27'); await idle();
  assert.equal(calls.length,beforeCap);
  assert.equal((await signals()).at(-1).requested,27);
  assert.match(await warning.innerText(), /27.+20/);
  assert.ok((await signals()).some(s=>s.code==='cart_failed' && s.accepted===null));
  assert.ok((await signals()).some(s=>s.code==='manual'));

  // A server-side cap can also arrive after checkout was clicked.
  responses.push(new Promise(resolve=>{hold=resolve;}));
  await edit(a,'19');
  await page.waitForFunction(()=>window.jQuery.active === 1);
  assert.equal(await warning.count(),0);
  await checkout.click();
  assert.match(await page.locator('.pc-cart-wait').innerText(),/please wait/);
  hold([200,{success:true,data:{cart_item_key:'a',quantity:18,allowed_max:18,totals_html:totals}}]);
  await idle();
  assert.equal(await page.evaluate(()=>location.hash),'');
  assert.match(await warning.innerText(),/19.+18/);
  assert.deepEqual((await signals()).at(-1),{code:'adjusted',product:42,requested:19,accepted:18});
  await edit(a,'15'); await idle();
  assert.equal(await warning.count(),0);

  // A new edit cancels the old intent. A failed write must never resume on manual retry.
  responses.push(new Promise(resolve=>{hold=resolve;}));
  await edit(a,'14'); await page.waitForFunction(()=>window.jQuery.active === 1);
  await checkout.click(); await edit(a,'15');
  hold([200,{success:true,data:{cart_item_key:'a',quantity:14,allowed_max:18,totals_html:totals}}]);
  await idle();
  assert.equal(await page.evaluate(()=>location.hash),'');
  responses.push(new Promise(resolve=>{hold=resolve;}));
  await edit(a,'16'); await page.waitForFunction(()=>window.jQuery.active === 1);
  await checkout.click(); hold([503,'unavailable']); await failed();
  await edit(a,'15'); await retry.click(); await idle();
  assert.equal(await page.evaluate(()=>location.hash),'');

  // A notice about another warehouse line must be read before continuing.
  responses.push(new Promise(resolve=>{hold=resolve;}));
  await edit(a,'14'); await page.waitForFunction(()=>window.jQuery.active === 1);
  await checkout.click();
  hold([200,{success:true,data:{cart_item_key:'a',quantity:14,allowed_max:18,
    totals_html:totals,notices_html:'Check the other line'}}]);
  await idle();
  assert.equal(await page.evaluate(()=>location.hash),'');
  assert.match(await page.locator('.woocommerce-notices-wrapper').innerText(),/other line/);
  await edit(a,'15'); await idle();

  // Removal must remain an absolute zero after a denied update.
  responses.push(deny,fresh('renewed'));
  await page.locator('.product-remove a').last().click(); await idle();
  assert.deepEqual(calls.slice(-3),[[update,'b','0','undo'],[refresh,'b','6',undefined],[update,'b','0','renewed']]);
  assert.equal(await page.locator('.cart_item').count(),1);
  await checkout.click();
  assert.equal(await page.evaluate(()=>location.hash),'#checkout');
  // Another tab changed this line. Do not silently overwrite it.
  responses.push(deny,[409,{success:false,data:{code:'cart_changed'}}]);
  await edit(a,'16'); await page.locator('.pc-cart-problem').waitFor();
  assert.equal(await retry.count(),0);
  assert.equal(await a.inputValue(),'16');
  assert.equal(await page.locator('.pc-cart-problem').textContent(),'Reload');
  assert.deepEqual(calls.slice(-2),[[update,'a','16','renewed'],[refresh,'a','15',undefined]]);
  assert.equal(await page.evaluate(()=>window.forms),0);
  assert.deepEqual(unrelated,[]); assert.deepEqual(errors,[]);
  await page.close();
  console.log(`Cart recovery ${width}px: OK (Woo cart.js: ${fs.existsSync(wc)})`);
}
(async()=>{
  const browser = await chromium.launch({headless:true,executablePath:process.env.CHROME_PATH || undefined});
  try { for (const width of [390,1280]) await scenario(browser,width); }
  finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
