// Inputs are the local courier-pickup-local.php fixture and WordPress jquery.min.js.
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
(async () => {
    const html = fs.readFileSync(process.argv[2], 'utf8');
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [1280,390]) {
            const page = await browser.newPage({viewport:{width,height:900}});
            page.setDefaultTimeout(4500);
            let loads=0;
            const requests=[], errors=[];
            const pickup='Забір за даними НП (київський час) · 18.12.2026 · 14:00–16:00';
            page.on('pageerror', e=>errors.push(e.message));
            await page.route('**/*',async route=>{
                const req=route.request();
                if (req.url()==='https://test.invalid/') {
                    ++loads;
                    return route.fulfill({contentType:'text/html', body:html});
                }
                if (req.url()!=='https://test.invalid/ajax') return route.abort();
                const data=new URLSearchParams(req.postData());
                requests.push([req.method(),data.get('command'),data.get('id')]);
                if (requests.length===1) return route.fulfill({json:{success:true,data:{read:true,pickup,lines:['Готово до виконання','<b>3 TTN</b>']}}});
                if (requests.length===2) return route.fulfill({status:409,json:{success:false,data:{message:'TTN list incomplete'}}});
                return route.abort();
            });
            await page.goto('https://test.invalid/');
            await page.addScriptTag({path:process.argv[3]});
            await page.addScriptTag({content:'window.pnpmCourier={url:"/ajax",nonce:"test",busy:"Loading",refreshFailed:"Check failed"}'});
            await page.addScriptTag({path:path.resolve(__dirname,'../assets/courier.js')});
            await page.addStyleTag({path:path.resolve(__dirname,'../assets/transfers.css')});
            const weight=page.locator('.pnpm-pickup-weight').first();
            await weight.fill('13');
            const selector='[data-courier-command="refresh"]';
            const cards=page.locator('section').filter({has:page.locator(selector)});
            const card=cards.first(), button=card.locator(selector), id=await button.getAttribute('data-id');
            const output=card.locator('.pnpm-courier-result'), status=card.locator('.pnpm-courier-status');
            const other=await cards.nth(1).innerText();
            const time=output.locator('.pnpm-courier-time');
            assert.match(await time.innerText(),/08:00–18:00|15:00–17:00/);
            await button.click();
            await output.getByText('Готово до виконання',{exact:true}).waitFor();
            assert.deepEqual(await output.locator('p').allTextContents(),['Готово до виконання','<b>3 TTN</b>']);
            assert.equal(await output.locator('b').count(),0);
            assert.equal(await time.innerText(),pickup);
            assert.ok(await time.evaluate(el=>el.scrollWidth<=el.clientWidth && getComputedStyle(el).display==='block'));
            for (const reason of ['TTN list incomplete','Check failed']) {
                await button.click();
                await status.filter({hasText:reason}).waitFor();
                assert.equal(await button.isEnabled(),true);
                assert.equal(await time.innerText(),pickup);
                assert.deepEqual(await output.locator('p').allTextContents(),['Готово до виконання','<b>3 TTN</b>']);
            }
            assert.deepEqual(requests,Array(3).fill(['POST','refresh',id]));
            assert.equal(await cards.nth(1).innerText(),other);
            assert.equal(await weight.inputValue(),'13');
            assert.equal(loads,1);
            assert.deepEqual(errors,[]);
            await page.close();
            console.log('Courier refresh passed at '+width+'px');
        }
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
