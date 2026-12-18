/* Offline browser checks. Optional locally rendered guest catalogue, never live URLs. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const assets = path.resolve(__dirname, '../assets');
const site = process.env.PSU_FIXTURE_ROOT;
const guest = site && fs.readFileSync(path.resolve(site,'../guest.html'),'utf8');
const fixture = '<!doctype html><meta charset="utf-8"><form class="psu-catalog-filters" action="/" method="get">' +
    '<input type="hidden" name="product_cat" value="laki"><div><input id="psu-catalog-search" type="search" name="catalog_search"></div>' +
    '<input type="hidden" name="brand" value="test"><button type="submit">Search</button></form>';
(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [320,390,1280]) {
            const page = await browser.newPage({viewport:{width,height:780},reducedMotion:'reduce'});
            page.setDefaultTimeout(4500);
            const errors = [], sent = [];
            page.on('pageerror',err=>errors.push(err.message));
            let finish;
            const wait = new Promise(resolve=>{finish=resolve;});
            await page.route('**/*', async route=>{
                const url = new URL(route.request().url());
                if (url.hostname !== 'paint.local') return route.abort();
                if (route.request().isNavigationRequest()) {
                    if (url.searchParams.has('catalog_search')) {
                        sent.push(url.searchParams);
                        await wait;
                        return route.fulfill({contentType:'text/html',body:'Results'});
                    }
                    return route.fulfill({contentType:'text/html',body:guest || fixture});
                }
                if (url.searchParams.get('action')==='psu_catalog_suggest') {
                    await new Promise(resolve=>setTimeout(resolve,300));
                    return route.fulfill({json:{items:[]}});
                }
                if (site && /^\/wp-(?:content|includes)\/.+\.(?:css|js|woff2?)$/.test(url.pathname)) {
                    const local = path.join(site,url.pathname);
                    if (fs.existsSync(local)) return route.fulfill({path:local});
                }
                return route.fulfill({status:204,body:''});
            });
            await page.goto('http://paint.local/');
            if (!site) {
                await page.addStyleTag({path:path.join(assets,'catalog-search.css')});
                await page.evaluate(()=>{window.psuCatalogSearch={url:'/suggest',loading:'Loading',
                    empty:'Empty',submitting:'Шукаємо товари…',results:'Results'};});
                await page.addScriptTag({path:path.join(assets,'catalog-search.js')});
            }
            // Send the native GET into a separate frame so the driver can inspect
            // the pending form while the response is deliberately held back.
            await page.evaluate(()=>{
                const target=document.createElement('iframe');
                target.name='test_results';
                target.hidden=true;
                document.body.appendChild(target);
                document.getElementById('psu-catalog-search').form.target=target.name;
            });
            const input=page.locator('#psu-catalog-search');
            const button=page.locator('.psu-catalog-filters button[type=submit]');
            const initial=await button.innerText();
            await input.fill('Setacolor');
            await input.evaluate(el=>{
                const submit=()=>el.form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
                if (!submit() || submit()) throw Error('A repeated submission must be stopped');
                window.dispatchEvent(new Event('pageshow'));
            });
            assert.equal(await button.innerText(),initial,'Back restores submit');
            await input.evaluate(el=>el.form.dispatchEvent(new Event('submit',{cancelable:true})));
            await input.fill('Pebeo');
            assert.equal(await button.innerText(),initial,'Editing unlocks input');
            await input.evaluate(el=>{
                el.form.addEventListener('submit',e=>e.preventDefault(),{once:true});
                el.form.requestSubmit();
            });
            await page.waitForTimeout(70);
            assert.equal(await button.innerText(),initial,'Other submit handler cancelled');
            await page.waitForTimeout(355);
            if (width===320) await input.press('Enter',{noWaitAfter:true});
            else await button.click({noWaitAfter:true});
            await page.waitForTimeout(410);
            assert.equal(await button.innerText(),'Шукаємо товари…');
            assert.equal(await button.getAttribute('aria-disabled'),'true');
            assert.equal(await page.locator('.psu-search-progress[role=status]').textContent(),'Шукаємо товари…');
            assert(await page.locator('.psu-search-suggestions').isHidden(),'An old fetch cannot reopen suggestions');
            assert(await button.evaluate(el=>el.getBoundingClientRect().right<=innerWidth && el.scrollWidth<=el.clientWidth+1),'No horizontal overflow');
            if (process.env.PSU_SHOT && width===390 && site) {
                await page.locator('.psu-catalog-filters').screenshot({path:process.env.PSU_SHOT,timeout:3500});
            }
            assert.equal(sent.length,1);
            assert.equal(sent[0].get('catalog_search'),'Pebeo');
            if (!site) {
                assert.equal(sent[0].get('product_cat'),'laki');
                assert.equal(sent[0].get('brand'),'test');
            }
            finish();
            await page.frame({name:'test_results'}).waitForURL(/catalog_search=Pebeo/,{timeout:4000});
            assert.deepEqual(errors,[]);
            await page.close();
            console.log(width+'px search pending, Back, cancel, edit and GET passed');
        }
    } finally { await browser.close(); }
})().catch(err=>{console.error(err); process.exitCode=1;});
