// Pass the isolated WP fixture from office-transfers-local.php. No carrier requests.
const {chromium}=require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
(async()=>{
    const pageHtml=fs.readFileSync(process.argv[2],'utf8');
    const script=fs.readFileSync(path.resolve(__dirname,'../assets/accounts.js'),'utf8');
    const browser=await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [1280,390]) {
            const page=await browser.newPage({viewport:{width,height:900}});
            page.setDefaultTimeout(4500);
            let creates=0, previews=0, book=[];
            const errors=[];
            page.on('pageerror',e=>errors.push(e.message));
            await page.route('**/*',async r=>{
                if (r.request().url()==='https://test.invalid/') return r.fulfill({contentType:'text/html',body:pageHtml+
                    '<script>window.pnpmCourier={url:"/ajax",nonce:"test",busy:"Loading"};'+script+'</script>'});
                if (r.request().url()!=='https://test.invalid/ajax') return r.abort();
                const data=new URLSearchParams(r.request().postData());
                const ok=body=>r.fulfill({json:{success:true,data:body}});
                const items=rows=>ok({items:rows});
                switch (data.get('command')) {
                    case 'account_customers': return items([{ref:'22',label:'Fixture client'}]);
                    case 'account_book': return items(book);
                    case 'account_save':
                        book=[{ref:'22-a',label:'Preferred',data:Object.fromEntries(data)}];
                        return items(book);
                    case 'account_cities': return items([{ref:'city1',label:'Town'}]);
                    case 'account_points': return items([{ref:'street1',label:'Street'}]);
                    case 'account_invoices': return ok({items:[{number:'101',amount:'10.20'},{number:'102',amount:'10.10'}],total:'20.30',declared:21});
                    case 'account_preview':
                        previews++;
                        assert.equal(data.get('boxes[0][weight]'),'11.6');
                        assert.equal(data.get('boxes[1][length]'),'40');
                        assert.equal(data.get('numbers'),'101,102');
                        assert.equal(data.get('point'),'street1');
                        assert.equal(data.get('flat'),'6');
                        return ok({numbers:['101','102'],declared:21,total:'20.30',enabled:true,token:'ok',payer:'Recipient',
                            recipient:{name:'Example'},boxes:[{},{}],weight:19.6});
                    case 'account_create':
                        creates++;
                        assert.equal(data.get('token'),'ok');
                        assert.equal(data.get('agreed'),'1');
                        return ok({id:9});
                    default: return r.abort();
                }
            });
            await page.goto('https://test.invalid/');
            const panel=page.locator('#pnpm-accounts');
            const click=key=>panel.locator('[data-account="'+key+'"]').click();
            const field=name=>panel.locator('[name="'+name+'"]');
            await panel.locator('summary').first().click();
            const origin=await field('origin').locator('option').nth(1).getAttribute('value');
            const draft={version:1,customer:'22',partner:'TEST',numbers:'101,102',origin,delivery:'address',handover:'doors',
                payer:'Recipient',city_query:'Town',city:'city1',point_query:'Street',house:'2',flat:'6',
                packages:'1) 11,6кг, 50*40*18\n2) 8 кг, 40×30×22'};
            await panel.locator('#pnpm-account-file').setInputFiles({name:'fixture.json',mimeType:'application/json',buffer:Buffer.from(JSON.stringify(draft))});
            await field('point').locator('option[value="street1"]').waitFor({state:'attached'});
            assert.equal(await field('point').inputValue(),'street1');
            assert.match(await panel.locator('#pnpm-account-count').textContent(),/19.6/);
            await click('invoices');
            await panel.locator('#pnpm-account-invoices').getByText(/20\.30/).waitFor();
            await click('save');
            await field('flat').fill('7');
            await click('use');
            await field('point').locator('option[value="street1"]').waitFor({state:'attached'});
            assert.equal(await field('flat').inputValue(),'6');
            await click('preview');
            const agree=panel.locator('#pnpm-account-agree');
            await agree.check();
            await field('house').fill('3');
            assert.ok(await agree.isHidden());
            assert.equal(creates,0);
            await field('packages').fill('invalid');
            await click('preview');
            assert.equal(previews,1);
            await field('packages').fill(draft.packages);
            await click('preview');
            await agree.check();
            await click('create');
            await page.waitForURL(/#pnpm-transfer-9/);
            assert.equal(creates,1);
            assert.deepEqual(errors,[]);
            await page.close();
        }
        console.log('Customer dispatch UI passed on desktop and mobile.');
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exit(1);});
