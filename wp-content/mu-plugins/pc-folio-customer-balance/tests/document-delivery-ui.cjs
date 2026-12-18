// Offline UI regression. Synthetic document and intercepted requests only.
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {join} = require('node:path');
const path = join(__dirname, '../assets/customer-documents');
const views = JSON.parse(execFileSync('php', [join(__dirname, 'document-delivery-offline.php'), '--ui']));
(async()=>{
    const browser=await chromium.launch({channel:'chrome', headless:true});
    try {
        for(const id of [0,8]){
            const {html,labels,doc}=views[id];
            const page=await browser.newPage({viewport:{width:1080,height:800},deviceScaleFactor:1});
            page.setDefaultTimeout(4500);
            const messages=[];
            page.on('pageerror',err=>messages.push(err.message));
            page.on('dialog',dialog=>dialog.accept());
            let operations=[];
            await page.route('**/*',async r=>{
                 if(r.request().url()==='https://example.invalid/')return r.fulfill({contentType:'text/html',body:'<!doctype html><html lang="uk"><meta charset=utf-8><style>body{margin:20px;font:16px/1.5 Arial;color:#243533}.button{background:#713e30;color:white;padding:10px 20px;font:600 16px Arial; border:0;border-radius:6px}input[type=email]{font-size:16px;min-height:42px;padding:8px}</style>'+html+'</html>'});
                 const post=Object.fromEntries(new URLSearchParams(r.request().postData()));
                 const op=post.operation||post.action;
                 if(id && (post.action!=='pcoe_manager'||!post.manager_nonce||post.customer_id!='8'))messages.push('manager request failed');
                 if(!id && post.customer_id)messages.push('wrong customer');
                 let result;
                 if(op==='pc_folio_customer_documents')result={documents:[doc,{...doc,documentType:'ACCOUNT',documentId:8},{...doc,documentType:'PAYMENT',documentId:9},{...doc,documentId:10,returnDocument:true}]};
                 else if(op==='pc_folio_customer_document_detail')result={document:{...doc,documentType:post.document_type,documentId:+post.document_id,returnDocument:post.document_id==='10',warehouseLabel:'Одеса'},export:{token:'fixture',paymentToken:'payment',payee:'Test wholesale',ibanEnd:'0000',bank:'Fixture',history:[]}};
                 else if(op==='pc_folio_customer_invoice'){
                      operations.push(post);
                      if(post.mode==='download')return r.fulfill({contentType:post.format==='expense_pdf'?'application/pdf':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',body:'example'});
                      result={accepted:true,history:[{format:post.format,status:'accepted',date:'14.12.2026 10:00',manager:!!id,recipient:'c***@e***'}]};
                     }else{messages.push('Unexpected request: '+op);return r.abort();}
                     return r.fulfill({json:{success:true,data:{result}}});
                });
                await page.goto('https://example.invalid/');
                await page.evaluate(l=>window.pcFolioDocuments=l,labels);
                await page.addStyleTag({path:path+'.css'});
                await page.addScriptTag({path:path+'.js'});
                const buttons=page.locator('[data-document-view]');
                const block=page.locator('.pc-folio-documents__invoice');
                await buttons.first().click();
                await block.waitFor();
                assert.equal(await block.locator('input[type=radio]').count(),3);
                assert.equal(await block.locator('[type=email]').isEditable(),!id);
                assert.equal(await block.locator('input:checked').inputValue(), 'expense_pdf');
                for(const width of [1080,375]){
                     await page.setViewportSize({width,height:800});
                     assert(await block.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'width');
                }
                for (const fmt of ['expense_pdf','expense_xlsx','invoice_xlsx']){
                     await block.locator('[value='+fmt+']').check();
                     const dl=page.waitForEvent('download');
                     await block.locator('button[type=button]').click();
                     assert((await dl).suggestedFilename().endsWith(fmt==='expense_pdf'?'.pdf':'.xlsx'));
                     assert.equal(operations.at(-1).format,fmt);
                     assert.equal(operations.at(-1).preview,fmt==='invoice_xlsx'?'payment':'fixture');
                     if(fmt==='invoice_xlsx')assert((await block.textContent()).includes('Test wholesale'));
                }
                await block.locator('[value=expense_pdf]').check();
                await block.locator('button[type=submit]').click();
                await block.locator('li').waitFor();
                assert.equal(operations.length,4);assert.equal(operations.at(-1).preview,'fixture');
                assert(await block.locator('button[type=submit]').isDisabled());
                await buttons.nth(1).click();await block.waitFor();
                assert.equal(await block.locator('input[type=radio]').count(),1);
                for(const idx of [2,3]){
                     await buttons.nth(idx).click();
                     await page.locator('[data-pc-document-detail]').waitFor();
                     assert.equal(await block.count(),0);
                }
                assert.deepEqual(messages,[]);
                console.log('PASS',id?'manager':'customer','desktop, mobile, downloads, email, history, exclusions');
                await page.close();
            }
        }finally{await browser.close();}
    })().catch(err=>{console.error(err.message);process.exitCode=1;});
