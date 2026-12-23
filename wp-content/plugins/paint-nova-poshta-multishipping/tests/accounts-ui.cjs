// Pass the isolated WP fixture from office-transfers-local.php. No carrier requests.
const {chromium}=require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
(async()=>{
    const pageHtml=fs.readFileSync(process.argv[2],'utf8');
    const script=fs.readFileSync(path.resolve(__dirname,'../assets/accounts.js'),'utf8');
    const dispatch=fs.readFileSync(path.resolve(__dirname,'../assets/dispatch-points.js'),'utf8');
    const config={url:'/ajax',nonce:'test',primary:'Default',updated:'Updated',locations:{}};
    const primary={ref:'main',label:'Branch 1',primary:true}, alternate={ref:'other',label:'Branch 2'};
    const browser=await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [1280,390]) {
            const page=await browser.newPage({viewport:{width,height:900}});
            page.setDefaultTimeout(4500);
            let direct=false, oldCatalogue, releaseOld, creates=0, previews=0, book=[], stored=null, version=0, fail=false;
            const css=fs.readFileSync(path.resolve(__dirname,'../assets/dispatch-points.css'),'utf8')+fs.readFileSync(path.resolve(__dirname,'../assets/transfers.css'),'utf8');
            const errors=[];
            page.on('pageerror',e=>errors.push(e.message));
            await page.route('**/*',async r=>{
                if (r.request().url()==='https://test.invalid/') {
                    let content=stored ? pageHtml.replace(/(<select id="pnpm-drafts">[\s\S]*?)(<\/select>)/,
                        '$1<option value="key" data-revision="'+version+'">Saved</option>$2') : pageHtml;
                    if (direct) content=content.replace('data-customer="0"','data-customer="22"')
                        .replace('name="partner" value=""','name="partner" value="TEST"');
                    return r.fulfill({contentType:'text/html',body:content+'<style>'+css+'</style>'+
                    '<script>window.pnpmDispatch='+JSON.stringify(config)+';'+
                    'document.querySelectorAll("#pnpm-accounts [name=origin] option").forEach(o=>{if(o.value)pnpmDispatch.locations[o.value]=['+
                    JSON.stringify(primary)+'];});'+dispatch+'</script>'+
                    '<script>window.pnpmCourier={url:"/ajax",nonce:"test",busy:"Loading"};'+script+'</script>'});
                }
                if (r.request().url()!=='https://test.invalid/ajax') return r.abort();
                const data=new URLSearchParams(r.request().postData());
                const ok=body=>r.fulfill({json:{success:true,data:body}});
                const items=rows=>ok({items:rows});
                switch (data.get('command')) {
                    case 'search':
                        assert.equal(data.get('query'),'2');
                        return items([alternate]);
                    case 'remember': return items([primary,alternate]);
                    case 'forget': return items([primary]);
                    case 'lookup': return ok(alternate);
                    case 'account_customers': return items([{ref:'22',label:'Fixture client'}]);
                    case 'account_book': return items(book);
                    case 'account_documents': {
                        assert.equal(data.get('customer'),'22');
                        assert.equal(data.get('partner'),'TEST');
                        const base={location:'Depot',date:'2026-01-02',warehouse:'1',amount:'10.20',origin};
                        const prefix=data.get('document_type')==='EXPENSE'?'E':'A';
                        if (oldCatalogue) {oldCatalogue=false;await new Promise(resolve=>{releaseOld=resolve;});}
                        return items([
                            {...base,id:'11',number:prefix+'101 Site',source_info:'<b>literal</b>'},
                            {...base,id:'12',number:prefix+'102',warehouse:'7',amount:'10.10'},
                            {...base,id:'13',number:prefix+'103',used:true},
                            {...base,id:'14',number:prefix+'104',origin:'other',location:'Other'},
                        ]);
                    }
                    case 'account_draft_save':
                        if (fail) return r.fulfill({status:409,json:{success:false,data:{message:'Conflict'}}});
                        assert.equal(data.get('draft'),stored?'key':'');
                        assert.equal(data.get('revision'),stored?String(version):'');
                        assert.equal(data.has('token') || data.has('agreed'),false);
                        stored=Object.fromEntries(data);
                        return ok({ref:'key',revision:++version,label:'Saved'});
                    case 'account_draft_open':
                        assert.equal(data.get('draft'),'key');
                        return ok({ref:'key',revision:version,label:'Saved',data:stored});
                    case 'account_draft_remove':
                        assert.equal(data.get('revision'),String(version));
                        stored=null;
                        return ok({removed:true});
                    case 'account_save':
                        book=[{ref:'22-a',label:'Preferred',data:Object.fromEntries(data)}];
                        return items(book);
                    case 'account_cities': return items([{ref:'city1',label:'Town'}]);
                    case 'account_points': return items([{ref:'street1',label:'Street'}]);
                    case 'account_invoices': return ok({collection_limit:data.get('cod_enabled')==='1'?'19.30':null,items:[{number:'101',amount:'10.20'},{number:'102',amount:'10.10'}],total:'20.30',declared:21});
                    case 'account_preview':
                        previews++;
                        assert.equal(data.get('draft'),'key');
                        assert.equal(data.get('revision'),String(version));
                        assert.equal(data.get('boxes[0][weight]'),'11.6');
                        assert.equal(data.get('boxes[1][length]'),'40');
                        assert.equal(data.get('numbers'),'101,102');
                        assert.equal(data.get('point'),'street1');
                        assert.equal(data.get('flat'),'6');
                        assert.equal(data.get('cod_enabled'),'1');
                        assert.equal(data.get('cod_amount'),'18,50');
                        assert.equal(data.get('cod_service'),'payment_control');
                        assert.equal(data.get('cod_fee_payer'),'');
                        return ok({cod_summary:['COD 18.50','NovaPay'],numbers:['101','102'],declared:21,total:'20.30',enabled:true,token:'ok',payer:'Recipient',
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
            // Normal workflow starts on the site with no preparation file.
            await field('partner').fill(draft.partner);
            await click('customers');
            await field('customer').locator('option[value="22"]').waitFor({state:'attached'});
            const docs=panel.locator('#pnpm-doc-table'), doc=id=>docs.locator('input[value="'+id+'"]');
            await docs.getByText('A101 Site').waitFor();
            assert.equal(await field('origin').inputValue(),'');
            assert.ok(await doc(13).isDisabled());
            assert.equal(await docs.locator('b').count(),0);
            await doc(11).check();
            assert.equal(await field('origin').inputValue(),origin);
            assert.ok(await doc(14).isDisabled());
            const cod=field('cod_enabled'), amount=field('cod_amount'), service=field('cod_service'), fee=field('cod_fee_payer');
            assert.ok(!await cod.isChecked() && await amount.isHidden());
            await cod.check();
            assert.equal(await amount.inputValue(),'10.20');
            assert.equal(await service.inputValue(),'');
            await doc(12).check();
            assert.equal(await amount.inputValue(),'20.30');
            assert.equal(await field('document_ids').inputValue(),'11,12');
            assert.equal(await field('numbers').inputValue(),'A101 Site, A102');
            assert.ok(await field('numbers').evaluate(el=>el.readOnly));
            assert.match(await panel.locator('#pnpm-doc-total').textContent(),/2 \/ 20.*20\.30.*21/);
            await field('document_type').selectOption('EXPENSE');
            await docs.getByText('E101 Site').waitFor();
            assert.equal(await amount.inputValue(),'');
            await service.selectOption('money_transfer');
            await fee.selectOption('Sender');
            assert.equal(await field('numbers').inputValue(),'');
            await doc(11).check();
            await doc(12).check();
            await click('draft-save');
            await panel.locator('#pnpm-drafts option[value="key"]').waitFor({state:'attached'});
            assert.equal(stored.document_ids,'11,12');
            assert.equal(stored.document_type,'EXPENSE');
            assert.equal(stored.cod_amount,'20.30');
            await click('draft-new');
            assert.ok(!await cod.isChecked() && await amount.isHidden());
            assert.ok(await field('numbers').isEditable());
            await panel.locator('#pnpm-drafts').selectOption('key');
            await click('draft-open');
            await docs.getByText('E101 Site').waitFor();
            assert.ok(await doc(11).isChecked() && await doc(12).isChecked());
            assert.ok(await cod.isChecked() && await fee.isVisible());
            assert.equal(await fee.inputValue(),'Sender');
            assert.equal(await amount.inputValue(),'20.30');
            await click('clear-documents');
            assert.ok(await field('numbers').isEditable());
            await doc(11).check();
            await field('date_from').fill('2010-01-01');
            await panel.locator('#pnpm-doc-status').getByText(/366/).waitFor();
            assert.equal(await field('document_ids').inputValue(),'');
            page.once('dialog',d=>d.accept());
            await click('draft-remove');
            await panel.locator('#pnpm-drafts option[value="key"]').waitFor({state:'detached'});
            assert.equal(stored,null);
            await field('partner').fill(draft.partner);
            await click('customers');
            await docs.getByText('A101 Site').waitFor();
            await field('origin').selectOption(origin);
            const pick=panel.locator('.pnpm-dispatch'), pack=key=>panel.locator('[data-pack="'+key+'"]').first().click();
            const packages=panel.locator('.pnpm-pack-row');
            const paste=async value=>{
                if (await field('packages').isHidden()) await pack('paste');
                await field('packages').fill(value);
            };
            assert.ok(await pick.isHidden());
            await field('handover').selectOption('branch');
            assert.equal(await field('dispatch_ref').inputValue(),'main');
            await pick.locator('summary').click();
            await pick.locator('input').fill('2');
            await pick.locator('[data-dispatch=search]').click();
            await pick.getByText('Branch 2',{exact:true}).click();
            assert.equal(await field('dispatch_ref').inputValue(),'other');
            await pick.locator('[data-dispatch=remember]').click();
            await pick.locator('[data-dispatch=forget]').click();
            await pick.locator('[data-dispatch=remember]').waitFor();
            assert.equal(await field('dispatch_ref').inputValue(),'other');
            await field('origin').selectOption({index:2});
            assert.equal(await field('dispatch_ref').inputValue(),'main');
            await field('origin').selectOption(origin);
            await field('handover').selectOption('doors');
            assert.ok(await pick.isHidden());
            assert.equal(await packages.count(),1);
            for (const [index,val] of ['1,5','20','15','10'].entries()) await packages.first().locator('input').nth(index).fill(val);
            await pack('copy');
            assert.equal(await packages.count(),2);
            assert.match(await panel.locator('#pnpm-account-count').textContent(),/2.*3/);
            await pack('add');
            await packages.last().locator('input').first().fill('0,5');
            await pack('paste');
            await pack('edit');
            assert.equal(await packages.last().locator('input').first().inputValue(),'0,5');
            await pack('remove');
            assert.equal(await packages.count(),2);
            assert.ok(await panel.locator('.pnpm-pack').evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            await field('numbers').fill(draft.numbers);
            await field('delivery').selectOption('address');
            await field('city_query').fill(draft.city_query);
            await click('cities');
            await field('point_query').fill(draft.point_query);
            await click('points');
            await field('house').fill(draft.house);
            await field('flat').fill(draft.flat);
            await paste(draft.packages);
            await field('point').locator('option[value="street1"]').waitFor({state:'attached'});
            assert.equal(await field('point').inputValue(),'street1');
            assert.match(await panel.locator('#pnpm-account-count').textContent(),/19.6/);
            const list=panel.locator('#pnpm-drafts');
            await click('draft-save');
            await list.locator('option[value="key"]').waitFor({state:'attached'});
            assert.equal(stored.packages,draft.packages);
            assert.equal(await list.inputValue(),'key');
            const firstVersion=version;
            await paste(draft.packages+'\n3) 2 кг, 10×10×10\n4) 1 кг, 5×5×5');
            await list.locator('option[data-revision="'+(firstVersion+1)+'"]').waitFor({state:'attached'});
            assert.equal(stored.packages.split('\n').length,4);
            await page.reload();
            await panel.locator('summary').first().click();
            assert.equal(await field('packages').inputValue(),'');
            await list.selectOption('key');
            await click('draft-open');
            await field('point').locator('option[value="street1"]').waitFor({state:'attached'});
            assert.equal(await packages.count(),4);
            assert.equal(await field('packages').inputValue(),stored.packages);
            assert.equal(await field('numbers').inputValue(),'101,102');
            assert.equal(await field('flat').inputValue(),'6');
            assert.equal(await field('payer').inputValue(),'Recipient');
            assert.equal(await field('handover').inputValue(),'doors');
            assert.equal(await field('customer').isDisabled(),true);
            assert.equal(await panel.locator('#pnpm-account-review').isVisible(),false);
            assert.equal(creates+previews,0);
            fail=true;
            await paste(draft.packages);
            await click('preview');
            await panel.locator('#pnpm-draft-status').getByText('Conflict').waitFor();
            assert.equal(await field('packages').inputValue(),draft.packages);
            assert.equal(creates+previews,0);
            fail=false;
            await click('draft-save');
            await list.locator('option[data-revision="'+(firstVersion+2)+'"]').waitFor({state:'attached'});
            await click('draft-new');
            assert.equal(await field('packages').inputValue(),'');
            assert.equal(await field('customer').isDisabled(),false);
            await list.selectOption('key');
            await click('draft-open');
            await field('point').locator('option[value="street1"]').waitFor({state:'attached'});
            page.once('dialog',d=>d.accept());
            await click('draft-remove');
            await list.locator('option[value="key"]').waitFor({state:'detached'});
            assert.equal(await field('packages').inputValue(),'');
            assert.equal(stored,null);
            await panel.locator('#pnpm-account-file').setInputFiles({name:'fixture.json',mimeType:'application/json',buffer:Buffer.from(JSON.stringify(draft))});
            await field('point').locator('option[value="street1"]').waitFor({state:'attached'});
            assert.ok(!await cod.isChecked(),'Legacy file defaults to no collection');
            await cod.check();
            await service.selectOption('money_transfer');
            await fee.selectOption('Recipient');
            await service.selectOption('payment_control');
            assert.ok(await fee.isHidden());
            assert.equal(await fee.inputValue(),'');
            await click('invoices');
            await panel.locator('#pnpm-account-invoices').getByText(/20\.30/).waitFor();
            assert.equal(await amount.inputValue(),'19.30');
            await amount.fill('18,50');
            await click('invoices');
            await panel.locator('#pnpm-account-invoices').getByText(/19\.30/).waitFor();
            assert.equal(await amount.inputValue(),'18,50');
            const codSection=panel.locator('#pnpm-folio-cod');
            assert.ok(await codSection.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            if (process.env.PNPM_COURIER_FIXTURE_DIR) await codSection.screenshot({path:path.join(process.env.PNPM_COURIER_FIXTURE_DIR,'cod-'+width+'.png')});
            await click('save');
            await field('flat').fill('7');
            await click('use');
            await field('point').locator('option[value="street1"]').waitFor({state:'attached'});
            assert.equal(await field('flat').inputValue(),'6');
            await click('preview');
            const agree=panel.locator('#pnpm-account-agree');
            await agree.check();
            await panel.locator('#pnpm-account-review').getByText('COD 18.50').waitFor();
            await amount.fill('18,51');
            assert.ok(await agree.isHidden());
            await amount.fill('18,50');
            await pack('copy');
            assert.ok(await agree.isHidden());
            await pack('remove');
            await field('house').fill('3');
            assert.ok(await agree.isHidden());
            assert.equal(creates,0);
            await paste('invalid');
            await click('preview');
            assert.equal(previews,1);
            await paste(draft.packages);
            await click('preview');
            await agree.check();
            // The navigation following a successful shipment opens another customer form.
            direct=true;
            oldCatalogue=true;
            await Promise.all([
                page.waitForRequest(req=>req.postData()?.includes('command=account_documents')),
                click('create'),
            ]);
            await page.waitForURL(/#pnpm-transfer-9/);
            assert.equal(creates,1);
            if (await field('customer').isHidden()) await panel.locator('summary').first().click();
            assert.ok(await field('customer').isDisabled());
            await field('document_type').selectOption('EXPENSE');
            await docs.getByText('E101 Site').waitFor();
            releaseOld();
            await doc(11).check();
            assert.equal(await field('numbers').inputValue(),'E101 Site');
            const picker=panel.locator('.pnpm-doc-picker');
            if (process.env.PNPM_COURIER_FIXTURE_DIR) await picker.screenshot({path:path.join(process.env.PNPM_COURIER_FIXTURE_DIR,'picker-'+width+'.png')});
            const size=await picker.evaluate(el=>[el.clientWidth,el.scrollWidth]);
            assert.ok(size[1]<=size[0]+1,'Document picker overflow at '+width+': '+size);
            assert.deepEqual(errors,[]);
            await page.close();
        }
        console.log('Customer dispatch UI passed on desktop and mobile.');
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exit(1);});
