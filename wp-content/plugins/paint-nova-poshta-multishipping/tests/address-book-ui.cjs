/* Synthetic address book, intercepted directory, no live recipient or carrier writes. */
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const {join} = require('node:path');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const t = JSON.parse(execFileSync('php',[join(__dirname,'address-book.php'),'--ui',process.argv[2]||'']));
const assets = join(__dirname, '../assets');
const entry = {label:'Магазин 1',first:'Олена',last:'Приклад',phone:'380000000000',city_label:'м. Луцьк',
    city_ref:'city',delivery_type:'branch',point_ref:'branch',point_label:'Відділення №12',address:''};
const other = {...entry,first:'Ірина',label:'Магазин 2',phone:'380000000001',point_label:'',point_ref:'',
    address:'Тестова, 1',delivery_type:'address'};
const np = '<div id="pnpm-checkout-fields"><input id="pnpm_city_ref"><input id="pnpm_city_label">'+
    '<select id="pnpm_delivery_type"><option>branch</option><option>parcel_locker</option><option>address</option></select>'+
    '<input id="pnpm_point_ref"><input id="pnpm_point_label"><input id="pnpm_address"><div id="pnpm-point-card"></div></div>';
(async()=>{
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const mode of ['account','checkout','draft','quick','shipment','approval','folio']) {
            const page = await browser.newPage({viewport:{width:1050,height:840}});
            const errors=[], sent=[];
            const book={preferred:'one',revision:'v1',entries:{one:entry,two:other}};
            page.setDefaultTimeout(4500);
            page.on('pageerror',err=>errors.push(err.message));
            page.on('dialog',dialog=>dialog.accept());
            await page.route('**/*',async route=>{
                const req=route.request(), url=new URL(req.url());
                if (url.pathname==='/') return route.fulfill({contentType:'text/html',body:'<!doctype html><meta charset="utf-8"><style>body{margin:12px;font:16px/1.45 Arial}</style><main></main>'});
                if (req.method()==='GET') {
                    const op=url.searchParams.get('action');
                    if (op==='pnpm_recipient_point') return route.fulfill({json:{success:true,data:{item:{...entry,selectable:true}}}});
                    const city=op==='pnpm_search_recipient_cities';
                    return route.fulfill({json:{success:true,data:{items:[{ref:city?'city':'branch',label:city?'м. Луцьк':'Відділення №12',selectable:true}]}}});
                }
                const body=Object.fromEntries(new URLSearchParams(req.postData()));
                if (body.action==='pnpm_courier') {
                    const data=body.command==='account_customers' ? {items:[{ref:'8',label:'Example'}]} :
                        {items:[],shared:{owner:8,nonce:'fixture',book,manager:true,original:{},mode:'folio'}};
                    return route.fulfill({json:{success:true,data}});
                }
                sent.push(body);
                assert.equal(body.owner,'8');
                assert.equal(body.action,'pnpm_address_book');
                const id=body.id||'added';
                if (body.op==='prefer') book.preferred=id;
                if (body.op==='remove') delete book.entries[id];
                if (body.op==='save') book.entries[id]={...entry,label:body.label};
                book.revision+='a';
                return route.fulfill({json:{success:true,data:{book,id:body.op==='remove'?'':id}}});
            });
            await page.goto('https://example.invalid/');
            await page.addScriptTag({path:join(__dirname,'../../../../wp-includes/js/jquery/jquery.min.js')});
            const config={mode,owner:8,nonce:'fixture',book,manager:['draft','quick','shipment','folio'].includes(mode),original:{}};
            await page.evaluate(({t,config,np,mode})=>{
                window.pnpmBook=t;
                window.pnpmCheckout={point:{days:{}},approval:mode==='approval',manager:mode==='shipment',ajaxUrl:t.url};
                const main=document.querySelector('main');
                main.innerHTML=mode==='draft' ? '<div></div><form data-pcoe-manager><input name="operation" value="new"></form><form data-pcoe-manager><input name="operation" value="import"></form>' :
                    '<form class="pcoe-approval-form"><input name="phone" value="original"><input name="name"><input name="recipient">'+
                    '<input name="destination"><input name="consent" type="checkbox" checked><input name="agreed" type="checkbox" checked>'+
                    '<select name="delivery"><option value=""></option><option value="pnpm_nova_poshta:1"></option></select>'+
                    '<input type="hidden" name="shipping_method[0]" value="pnpm_nova_poshta:1">'+np+'</form>';
                if (mode==='checkout') main.insertAdjacentHTML('beforeend',
                    '<input id="ship-to-different-address-checkbox" type="checkbox" checked><input id="shipping_phone">');
                if (mode==='folio') {
                    window.pnpmCourier={url:t.url,nonce:'fixture',busy:'Wait',failed:'Error'};
                    window.pnpmTransfer={draftDirty:'Changed'};
                    main.innerHTML='<section id="pnpm-accounts" data-customer="8"><fieldset id="pnpm-account-fields">'+
                        '<div class="pnpm-dispatch"><input name="dispatch_ref"></div>'+
                        '<select name="document_type"><option>ACCOUNT</option></select><input name="document_ids">'+
                        '<input name="date_from" value="2026-10-01"><input name="date_to" value="2026-10-02">'+
                        '<div id="pnpm-doc-status"></div><div id="pnpm-doc-total"></div>'+
                        '<table id="pnpm-doc-table"><tbody></tbody></table><button data-account="clear-documents"></button>'+
                        ['partner','origin','payer','handover','numbers','LastName','FirstName','MiddleName','phone','city_query','point_query','house','flat','note','packages']
                            .map(key=>'<input name="'+key+'">').join('')+
                        '<div class="pnpm-pack"><template id="pnpm-pack-row"><div><strong></strong><input>'+
                        '<button data-pack="copy"></button><button data-pack="remove"></button></div></template>'+
                        '<div id="pnpm-pack-editor"><div id="pnpm-pack-rows"></div><button data-pack="add"></button></div>'+
                        '<div id="pnpm-pack-list"></div><div id="pnpm-account-count"></div></div>'+
                        ['city','point','customer','book'].map(key=>'<select name="'+key+'"></select>').join('')+
                        '<select name="delivery"><option>branch</option><option>address</option></select>'+
                        '<button data-account="customers"></button><button data-account="create"></button><select id="pnpm-drafts"></select>'+
                        '<input type="checkbox" id="pnpm-account-agree" checked><input id="pnpm-account-file">'+
                        ['draft-status','draft-notice','account-book','account-result','account-review','account-invoices','account-door','account-partners']
                            .map(key=>'<div id="pnpm-'+key+'"></div>').join('')+
                        '</fieldset></section>';
                    return;
                }
                const box=document.createElement('div');
                box.className='pnpm-book';
                box.dataset.pnpmBook=JSON.stringify(config);
                (mode==='checkout'?document.querySelector('#pnpm-checkout-fields'):main.firstElementChild).prepend(box);
                window.dirtyCount=0;
                jQuery(document.body).on('pnpm_destination_changed',()=>window.dirtyCount++);
            },{t,config,np,mode});
            await page.addStyleTag({path:join(assets,'address-book.css')});
            if (['approval','checkout','shipment'].includes(mode)) await page.addScriptTag({path:join(assets,'checkout.js')});
            await page.addScriptTag({path:join(assets,'address-book.js')});
            if (mode==='folio') await page.addScriptTag({path:join(assets,'accounts.js')});
            const root=page.locator('.pnpm-book');
            const picker=root.locator('select');
            await picker.waitFor();
            if (mode==='account') {
                for (const width of [1050,375]) {
                    await page.setViewportSize({width,height:830});
                    assert(await root.evaluate(e=>e.scrollWidth<=e.clientWidth+1));
                    if (process.argv[3]) await root.screenshot({path:join(process.argv[3],'book-'+width+'.png')});
                }
                await root.getByText(t.add,{exact:true}).click();
                const dialog=page.locator('dialog');
                for (const [key,value] of Object.entries({last:entry.last,first:entry.first,label:'Магазин 3',phone:entry.phone,city_label:'Луц'})) {
                    await dialog.locator('[name='+key+']').fill(value);
                }
                await dialog.locator('.pnpm-book-results button').first().click();
                await dialog.locator('.pnpm-book-results button').first().click();
                assert(await dialog.evaluate(e=>e.scrollWidth<=e.clientWidth+1));
                if (process.argv[3]) await dialog.screenshot({path:join(process.argv[3],'edit.png')});
                await dialog.locator('[type=submit]').click();
                await dialog.waitFor({state:'detached'});
                assert.equal(sent[0].point_ref,'branch');
                assert.equal(sent[0].city_ref,'city');
                assert.equal(await picker.inputValue(),'added');
                await root.getByText(t.prefer,{exact:true}).click();
                await root.getByText(t.clear,{exact:true}).waitFor();
                await root.getByText(t.remove,{exact:true}).click();
                await page.waitForFunction(()=>document.querySelector('.pnpm-book select').value==='');
            } else if (mode==='shipment') {
                assert.equal(await picker.inputValue(),'');
                assert.equal(await page.inputValue('[name=phone]'),'original');
                await picker.selectOption('one');
                assert.equal(await page.inputValue('[name=phone]'),entry.phone);
                assert.equal(await page.inputValue('#pnpm_point_ref'),entry.point_ref);
                assert(!(await page.isChecked('[name=agreed]')));
                assert(await page.evaluate(()=>window.dirtyCount>0));
            } else if (mode==='approval') {
                await page.selectOption('[name=delivery]','pnpm_nova_poshta:1');
                assert.equal(await page.inputValue('[name=recipient]'),entry.first+' '+entry.last);
                assert(!(await page.isChecked('[name=consent]')));
            } else if (mode==='folio') {
                const use=root.getByText(t.use,{exact:true});
                assert.equal(await page.inputValue('[name=phone]'),'');
                await use.click();
                assert.equal(await page.inputValue('[name=point]'),'branch');
                assert.equal(await page.inputValue('[name=FirstName]'),entry.first);
                assert.equal(await page.inputValue('[name=phone]'),entry.phone);
                assert(!(await page.isChecked('#pnpm-account-agree')));
                assert(await page.isDisabled('[data-account=create]'));
                await picker.selectOption('two');
                await use.click();
                assert.equal(await page.inputValue('[name=point]'),'');
                assert.equal(await page.inputValue('[name=point_query]'),other.address);
                assert.equal(await page.inputValue('[name=phone]'),other.phone);
                await page.locator('[name=partner]').dispatchEvent('input');
                assert.equal(await root.count(),0);
                assert.equal(await page.inputValue('[name=phone]'),'');
            } else {
                assert.equal(await picker.inputValue(),'one');
                if (mode==='checkout') assert.equal(await page.inputValue('#pnpm_point_ref'),'branch');
                await picker.selectOption('two');
                const values=await page.locator('[name=pnpm_book_id]').evaluateAll(inputs=>inputs.map(input=>input.value));
                assert.deepEqual(values,mode==='draft'?['two','two']:['two']);
                if (mode==='checkout') {
                    assert.equal(await page.inputValue('#pnpm_delivery_type'),'address');
                    assert.equal(await page.inputValue('#pnpm_point_ref'),'');
                    await page.fill('#shipping_phone','0000000000');
                    assert.equal(await picker.inputValue(),'');
                    assert.equal(await page.inputValue('#pnpm_city_ref'),'');
                }
            }
            assert.deepEqual(errors,[]);
            await page.close();
            console.log('PASS',mode);
        }
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
