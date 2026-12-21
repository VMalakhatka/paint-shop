/* Offline Chrome fixture. Virtual time measures debounce alone, independent of server latency. */
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const markup = '<!doctype html><meta charset="utf-8"><form><div><input id="psu-catalog-search" type="search" name="catalog_search"></div>' +
    '<input type="hidden" name="product_cat" value="glass"><input type="hidden" name="unrelated" value="omit">' +
    '<select name="brand"><option value="A">A</option><option value="B">B</option></select>' +
    '<input type="checkbox" name="location[]" value="one" checked><input type="checkbox" name="location[]" value="two" checked>' +
    '<button type="submit">Search</button></form>';
async function run(browser, width) {
    const page = await browser.newPage({viewport:{width,height:820}});
    page.setDefaultTimeout(4000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', r => r.request().isNavigationRequest()
        ? r.fulfill({contentType:'text/html',body:markup}) : r.abort());
    await page.goto('https://store.invalid/');
    await page.clock.install({time:new Date('2026-01-01T10:00:00Z')});
    await page.clock.pauseAt(new Date('2026-01-01T10:00:10Z'));
    await page.evaluate(() => {
        window.psuCatalogSearch = {url:'/ajax',results:'Results',loading:'Loading',empty:'Empty',error:'Error',related:'Related'};
        window.field = document.querySelector('input');
        window.calls = [];
        // Simulate a server that finishes even when the browser aborted the previous request.
        window.fetch = (url, opts) => new Promise(resolve => {
            calls.push({url, opts, reply(name) {
                const item = {name,sku:'TEST',price:'23',stock:'OK',image:'data:,',url:'/p/item/'};
                resolve({ok:!!name, json:async () => ({items:[item]})});
            }});
        });
    });
    await page.addScriptTag({path:path.resolve(__dirname, '../assets/catalog-search.js')});
    await page.evaluate(() => field.focus());
    const edit = (value,type='insertText') => page.evaluate(([value,inputType]) => {
        field.value = value;
        field.dispatchEvent(new InputEvent('input',{bubbles:true,inputType,isComposing:inputType==='insertCompositionText'}));
    }, [value,type]);
    const tick = ms => page.clock.runFor(ms);
    const count = () => page.evaluate(() => calls.length);
    const reply = (index,name) => page.evaluate(([i,name]) => calls[i].reply(name), [index,name]);
    const visible = () => page.evaluate(() => field.getAttribute('aria-expanded') === 'true');
    const text = () => page.evaluate(() => document.getElementById('psu-search-options').textContent);
    const status = () => page.evaluate(() => document.querySelector('.psu-search-status').textContent);

    await edit('x'); await tick(350);
    await edit('x'.repeat(101)); await tick(350);
    assert.equal(await count(),0);
    await edit(' KR16296 ', 'insertFromPaste'); await tick(40);
    assert.equal(await count(),1,'Pasted code bypasses the typing delay');
    assert.equal(await visible(), false,'Fast response does not flash a spinner');
    const first = await page.evaluate(() => [calls[0].url, calls[0].opts.cache]);
    const params = new URL(first[0],page.url()).searchParams;
    assert.equal(params.get('catalog_search'),'KR16296');
    assert.equal(params.get('brand'),'A');
    assert.deepEqual(params.getAll('location[]'),['one','two']);
    assert(!params.has('unrelated') && first[1]==='no-store');
    await edit('KR16296'); await tick(400);
    assert.equal(await count(),1,'Identical input during a request is deduplicated');
    assert.equal(await status(),'Loading');
    await reply(0,'Code');
    await page.keyboard.press('ArrowDown');
    await edit('KR16296 '); await tick(350);
    assert.equal(await count(),1,'No refresh of the same visible list');
    assert.equal(await page.evaluate(() => field.getAttribute('aria-activedescendant')),'psu-search-option-0');

    await edit('gl'); await tick(260);
    assert.equal(await text(),'','Old items removed as soon as the query changes');
    assert.equal(await count(),1,'Wait longer for very short prefixes');
    await edit('gla'); await tick(170);
    await edit('glass'); await tick(249);
    assert.equal(await count(),1);
    await tick(1);
    assert.equal(await count(),2);
    await edit('paint'); await tick(250);
    assert(await page.evaluate(() => calls[1].opts.signal.aborted));
    await reply(2,'New');
    await reply(1,'Old');
    assert.match(await text(),/^New/,'Late responses never replace newer products');
    await page.keyboard.press('Escape');
    assert.equal(await visible(),false);

    await page.evaluate(() => field.dispatchEvent(new CompositionEvent('compositionstart')));
    await edit('abc','insertCompositionText'); await tick(500);
    assert.equal(await count(),3,'No lookup during IME composition');
    assert(await page.evaluate(() => field.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',isComposing:true,cancelable:true}))));
    await page.evaluate(() => field.dispatchEvent(new CompositionEvent('compositionend')));
    await edit('abc'); await tick(300);
    assert.equal(await count(),4,'Composition commit and final input yield one request');
    await page.evaluate(() => { field.form.elements.brand.value = 'B'; });
    await reply(3,'Wrong brand');
    assert.equal(await visible(),false,'Ignore response after a silent filter change');
    await edit('abc'); await tick(250);
    assert.equal(await page.evaluate(() => new URL(calls[4].url,location.href).searchParams.get('brand')),'B');
    await page.evaluate(() => field.form.elements.brand.dispatchEvent(new Event('input',{bubbles:true})));
    await reply(4,'Stale');
    assert.equal(await visible(),false,'Changing a filter cancels the request');

    await edit('retry'); await tick(250);
    await reply(5,null);
    assert.equal(await status(),'Error');
    await edit('retry'); await tick(250);
    await reply(6,'Retried');
    assert.match(await text(),/^Retried/);
    await page.evaluate(() => field.form.reset());
    assert.equal(await visible(),false);
    await edit('pending'); await tick(250);
    await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
    await reply(7,'Too late');
    assert.equal(await visible(),false,'Back cannot resurrect stale products');
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(width+'px paste, deduplication, typing, IME, filter scope, retries and late responses passed');
}
(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [390,1280]) await run(browser,width);
    } finally { await browser.close(); }
})().catch(err => {console.error(err); process.exitCode = 1;});
