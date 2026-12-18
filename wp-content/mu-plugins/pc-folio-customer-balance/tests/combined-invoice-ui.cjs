// Playwright with the actual PHP markup. All requests, including mail, are fulfilled locally.
const assert = require('node:assert/strict');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const {execFileSync} = require('node:child_process');
const {join} = require('node:path');
const views = JSON.parse(execFileSync('php', [join(__dirname, 'document-delivery-offline.php'), '--ui', ...process.argv.slice(2, 3)]));
const assets = join(__dirname, '../assets/customer-documents');
const confirmUrl = 'https://example.invalid/confirm';
(async () => {
    const browser = await chromium.launch({channel:'chrome', headless:true});
    try {
        for (const id of [0, 8]) {
            const {html, labels, doc} = views[id];
            if (id) labels.approvalUrl = confirmUrl;
            const page = await browser.newPage({viewport:{width:1290, height:920}});
            page.setDefaultTimeout(5000);
            const errors = [], operations = [], dialogs = [];
            page.on('pageerror', err => errors.push(err.message));
            page.on('dialog', async d => { dialogs.push(d.message()); await d.accept(); });
            let reject = false;
            const e = {...doc, accounted:true, returnDocument:false, warehouseLabel:'Одеса'};
            const other = {...e, documentId:8, documentNumber:'00043', totalAmount:93.75, warehouseLabel:'Київ'};
            const first = [e, {...e, documentType:'ACCOUNT'}, {...e,documentId:9,returnDocument:true},
                {...e,documentId:10,accounted:false}, {...e,documentId:11,totalAmount:0}, {...e,documentType:'PAYMENT'}];
            await page.route('**/*', async route => {
                const req = route.request();
                if (req.url() === confirmUrl+'?document_ids=7') return route.fulfill({body:'ok'});
                if (req.url() === 'https://example.invalid/') {
                    return route.fulfill({contentType:'text/html', body:'<!doctype html><meta charset="utf-8"><style>body{margin:16px;font:14px/1.5 Arial;color:#243533}.button{padding:8px 12px;border:1px solid #264bff;background:white;color:#264bff;border-radius:3px;cursor:pointer}.button-primary{background:#264bff;color:white}.button:disabled{background:#eee;color:#555;border-color:#aaa}input,select{box-sizing:border-box}</style>'+html});
                }
                const p = Object.fromEntries(new URLSearchParams(req.postData()));
                const op = p.operation || p.action;
                const answer = result => route.fulfill({json:{success:true,data:{result}}});
                if (id && (p.action !== 'pcoe_manager' || !p.manager_nonce || !p._ajax_nonce || p.customer_id !== '8')) errors.push('manager route');
                if (op === 'pc_folio_customer_documents') return answer(p.cursor ? {documents:[other]} : {documents:first, hasMore:true, nextCursor:'next'});
                if (!id || op !== 'pc_folio_customer_invoice' || p.format !== 'combined_xlsx' || p.document_ids !== '7,8' || p.document_type !== 'EXPENSE') {
                    errors.push('unexpected operation');
                    return route.abort();
                }
                operations.push(p.mode);
                if (p.mode === 'preview') {
                    if (reject) return route.fulfill({status:409,json:{success:false,data:{message:'Error in source document'}}});
                    return answer({items:[{sku:'XX-001',name:'Фарба',quantity:3,price:62.50,amount:187.50},
                        {sku:'XX-002',name:'Пензлі',quantity:12,price:60,amount:720}],sources:[e,other].map(d=>({id:d.documentId,number:d.documentNumber,date:d.documentDate,
                        warehouse:d.warehouseLabel,amount:d.totalAmount})),totalAmount:907.5,payee:'ТОВ «Тест»',
                        ibanEnd:'0000',bank:'Тестовий банк',customer:'ТОВ «Приклад»',token:'verified',history:[]});
                }
                if (p.preview !== 'verified') errors.push('missing preview');
                if (p.mode === 'download') return route.fulfill({body:'fixture',contentType:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'});
                if (p.mode !== 'email' || !p.request_key || p.email !== 'client@example.invalid') errors.push('invalid mail');
                return answer({accepted:true, history:[{format:p.format,status:'accepted',date:'01.02.2026',manager:true,recipient:'c***@e***'}]});
            });
            await page.goto('https://example.invalid/');
            await page.evaluate(data => {window.pcFolioDocuments=data;},labels);
            await page.addStyleTag({path:assets+'.css'});
            await page.addScriptTag({path:assets+'.js'});
            await page.locator('[data-document-view]').first().waitFor();
            const payment = page.locator('[data-payment-preview]');
            const choice = page.locator('[data-payment-select]');
            const box = page.locator('.pc-folio-documents__combined');
            if (!id) {
                assert.equal(await payment.count(),0);
                assert.equal(await choice.count(),0);
                assert.deepEqual(errors,[]);
                await page.close();
                continue;
            }
            const confirm = page.locator('.pc-folio-documents__bundles button').nth(1);
            assert.equal(await choice.count(),1);
            assert(await confirm.isDisabled());
            await choice.check();
            assert(await payment.isDisabled());
            assert(await confirm.isDisabled());
            await page.locator('[data-bundle-select]').check();
            assert(await confirm.isEnabled());
            await page.locator('[data-pc-documents-next]').click();
            await page.locator('[data-payment-select="8"]').check();
            assert(await payment.isEnabled());
            reject=true;
            await payment.click();
            await page.getByText('Error in source document').waitFor();
            assert.equal(await box.locator('form').count(),0);
            reject=false;
            await payment.click();
            const download = box.locator('[type=button]');
            const send = box.locator('[type=submit]');
            await send.waitFor();
            assert.match(await box.innerText(),/907,50/);
            const items = box.locator('tbody tr');
            assert.equal(await items.count(), 2);
            assert.match(await items.first().innerText(),/XX-001.*Фарба.*3.*62,50.*187,50/);
            assert.equal(await box.locator('details li').first().isVisible(), false);
            await box.locator('summary').click();
            assert.match(await box.locator('details li').first().innerText(), /00042/);
            await box.locator('summary').click();
            assert.equal(await box.locator('[type=email]').isEditable(), false);
            assert.equal(await box.locator('h3').textContent(), labels.labels.formats.combined_xlsx);
            for (const width of [1290,375]) {
                await page.setViewportSize({width,height:900});
                for (const part of [box,page.locator('.pc-folio-documents__bundles')]) {
                    assert(await part.evaluate(el=>el.scrollWidth<=el.clientWidth+1), 'Overflow at '+width);
                }
                if (process.argv[3]) await page.screenshot({path:join(process.argv[3],'preview-'+width+'.png'),fullPage:true});
            }
            const file = page.waitForEvent('download');
            await download.click();
            assert.equal((await file).suggestedFilename(),'combined-invoice.xlsx');
            await send.click();
            await box.locator('.pc-folio-documents__mail-history li').waitFor();
            assert(await send.isDisabled());
            assert.equal(dialogs.length,1);
            assert.match(dialogs[0], /00042, 00043/);
            assert.match(dialogs[0], /907,50/);
            assert.match(dialogs[0], /IBAN …0000/);
            assert.deepEqual(operations,['preview','preview','download','email']);
            await page.locator('[data-pc-documents-prev]').click();
            await page.locator('[data-payment-select="7"]').waitFor();
            assert(await choice.isChecked());
            await choice.uncheck();
            assert.equal(await box.locator('form').count(),0);
            assert(await payment.isDisabled());
            assert(await confirm.isEnabled());
            await page.locator('[data-pc-documents-form] [type=submit]').click();
            await choice.waitFor();
            assert(await confirm.isDisabled());
            await choice.check();
            assert(await payment.isDisabled());
            await page.locator('[data-bundle-select]').check();
            await confirm.click();
            await page.waitForURL(confirmUrl+'?document_ids=7');
            assert.deepEqual(errors,[]);
            await page.close();
        }
        console.log('PASS manager-only expense selection, paging, reset, confirmation isolation, rejection, preview, mobile, download, email');
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
