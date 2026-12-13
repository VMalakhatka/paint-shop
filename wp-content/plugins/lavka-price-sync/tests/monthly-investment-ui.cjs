const {chromium} = require('playwright');
const path = require('path'), assert = require('node:assert/strict');

(async () => {
    const browser = await chromium.launch({headless:true, executablePath:process.env.CHROME_BINARY ||
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'});
    for (const width of [1440,390]) for (const scenario of [true,false]) {
        const page = await browser.newPage({viewport:{width,height:900}});
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        const supplier = scenario ? 'supplierChoice' : 'supplier';
        await page.setContent(`<form id="lps-investment-form" action="https://example.test/admin.php">
          <input name="from" value="2026-01"><input name="to" value="2026-11">
          <input name="warehouses[]" type="checkbox" checked value="7">
          <input name="oneOffSales" value="INCLUDE">
          <select name="${supplier}"><option>Kreul</option><option>Pebeo</option></select>
          ${scenario ? '<input type="hidden" name="catalogueScope" value="scenario"><div id="lps-investment-saved-groups">Excluded Я_НЕИСП</div><div id="lps-investment-custom-groups" hidden><button type="button" id="lps-investment-restore">Restore</button></div>' : ''}
          <div id="lps-investment-tree" data-paths='[["Paint","Basic"],["Я_НЕИСП","Basic"]]'></div>
          <input type="hidden" name="branches" value='[{"mode":"EXCLUDE","path":["Paint"]}]'>
          <button type="submit">Show</button><span hidden id="lps-investment-changed">Refresh</span>
        </form><div id="lps-investment-result">XLSX</div>`);
        await page.evaluate(() => {
            window.sent = [];
            document.querySelector('form').addEventListener('submit',e=>{
                e.preventDefault();
                sent.push(Object.fromEntries(new FormData(e.target)));
            });
        });
        await page.addStyleTag({path:path.join(__dirname,'../assets/analytics-conditions.css')});
        for (const script of ['analytics-conditions','monthly-investment']) {
            await page.addScriptTag({path:path.join(__dirname,'../assets/'+script+'.js')});
        }
        const search = page.locator('.lps-tree-search');
        await search.fill('Я_НЕИСП');
        await search.press('Enter');
        assert.equal(await page.evaluate(()=>sent.length),0);
        const only = page.locator('[data-branch-action="ONLY"]').first();
        await only.focus();
        assert(await page.locator('#lps-investment-result').isVisible());
        await only.click();
        assert(await page.locator('#lps-investment-result').isHidden());
        assert(await page.locator('#lps-investment-changed').isVisible());
        if (scenario) assert(await page.locator('#lps-investment-saved-groups').isHidden());
        await page.locator('select').selectOption('Pebeo');
        const request = await page.evaluate(()=>sent.at(-1));
        assert.deepEqual(JSON.parse(request.branches),[{mode:'INCLUDE',path:['Я_НЕИСП']}]);
        assert.equal(request.catalogueScope,scenario?'custom':undefined);
        assert.equal(request[supplier],'Pebeo');
        assert.equal(request['warehouses[]'],'7');
        assert.equal(request.oneOffSales,'INCLUDE');
        assert.equal(request.from,'2026-01');
        assert.equal(request.to,'2026-11');
        await page.locator('[data-clear-groups]').click();
        await page.locator('button[type=submit]').click();
        assert.equal(await page.evaluate(()=>sent.at(-1).branches),'[]');
        if (scenario) {
            assert.equal(await page.evaluate(()=>sent.at(-1).catalogueScope),'custom');
            await page.locator('[data-branch-action="INCLUDE"]').first().click();
            await page.locator('#lps-investment-restore').click();
            assert(await page.locator('#lps-investment-saved-groups').isVisible());
            await page.locator('button[type=submit]').click();
            const restored = await page.evaluate(()=>sent.at(-1));
            assert.equal(restored.catalogueScope,'scenario');
            assert.equal(restored.branches,'[]');
            assert.equal(restored.supplierChoice,'Pebeo');
        }
        assert.deepEqual(errors,[]);
        await page.close();
    }
    await browser.close();
    console.log('PASS: monthly branch override, clear, restore, supplier switch, reset and XLSX state, desktop/mobile');
})().catch(error=>{console.error(error);process.exit(1);});
