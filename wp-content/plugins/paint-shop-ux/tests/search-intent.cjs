/* Render the real PHP recommendations and exercise the real combobox in isolation. */
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.join(__dirname,'..');
const fixture = JSON.parse(execFileSync('php',[path.join(__dirname,'search-intent.php'),'--fixture']));
const markup = '<!doctype html><html lang="uk"><meta charset="utf-8"><style>' +
    'body{margin:0 auto;padding:16px;max-width:760px;font:16px system-ui;color:#332c26}a{color:#8e411d}input{width:100%;height:44px;font:inherit;padding:8px;box-sizing:border-box}' +
    '.demo{color:#66574a;font-size:13px}.psu-similar ul{margin-bottom:14px}</style>' +
    '<form><div><input id="psu-catalog-search" type="search" name="catalog_search"></div></form>' +
    '<main><p>Товарів не знайдено.</p>' + fixture.html +
    '<p class="demo">Навчальний приклад. Ціни умовні.</p></main></html>';
(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [390,1280]) {
            const page = await browser.newPage({viewport:{width,height:900}});
            const errors=[];
            page.on('pageerror',e=>errors.push(e.message));
            await page.route('**/*', route=>{
                const url = new URL(route.request().url());
                if (url.pathname==='/') return route.fulfill({contentType:'text/html',body:markup});
                if (url.pathname==='/ajax') {
                    const match = url.searchParams.get('catalog_search')==='KR16296';
                    return route.fulfill({json:{items:match?[fixture.related[0]]:[],related:fixture.related}});
                }
                if (url.pathname.startsWith('/img/')) {
                    const file = path.join(process.env.PSU_FIXTURE_IMAGES || '',path.basename(url.pathname));
                    if (process.env.PSU_FIXTURE_IMAGES && fs.existsSync(file)) return route.fulfill({path:file});
                    return route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><circle cx="40" cy="40" r="32" fill="#287986"/></svg>'});
                }
                return route.abort();
            });
            await page.goto('https://store.invalid/');
            await page.addStyleTag({path:path.join(root,'assets/catalog-search.css')});
            await page.evaluate(()=>{
                window.psuCatalogSearch={url:'/ajax',results:'Товари',loading:'Пошук',empty:'Нічого не знайдено',
                    related:'Точних збігів немає. Нижче наведено схожі товари.'};
            });
            await page.addScriptTag({path:path.join(root,'assets/catalog-search.js')});
            const input=page.locator('#psu-catalog-search');
            await input.fill('Фарба для скла, рідкісний колір');
            const list=page.locator('#psu-search-options li');
            await list.first().waitFor({timeout:4000});
            assert.equal(await list.count(),3);
            assert.match(await page.locator('.psu-search-status').innerText(),/схожі товари/);
            await input.press('ArrowDown');
            assert.equal(await input.getAttribute('aria-activedescendant'),'psu-search-option-0');
            await input.press('Escape');
            assert.equal(await page.locator('.psu-similar li a').count(),3);
            assert.equal(await page.locator('.psu-similar li a').first().getAttribute('href'),'/p/1/');
            assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
            if (process.env.PSU_FIXTURE_SHOT && width===1280) {
                await page.locator('main').screenshot({path:process.env.PSU_FIXTURE_SHOT});
            }
            await input.fill('KR16296');
            await list.first().waitFor({timeout:4000});
            assert.equal(await list.count(),1);
            assert(await page.locator('.psu-search-status').isHidden());
            assert.deepEqual(errors,[]);
            await page.close();
            console.log(width+'px separate alternatives, exact result, keyboard and layout passed');
        }
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
