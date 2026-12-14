(() => {
    'use strict';
    const panel = document.querySelector('#pnpm-accounts');
    if (!panel) return;
    const c = window.pnpmCourier, t = window.pnpmTransfer;
    const find = selector => panel.querySelector(selector);
    const field = name => find('[name="' + name + '"]');
    const fields = find('#pnpm-account-fields'), status = find('#pnpm-account-result');
    const review = find('#pnpm-account-review'), agree = find('#pnpm-account-agree');
    const create = find('[data-account="create"]'), invoices = find('#pnpm-account-invoices');
    const destination = ['LastName','FirstName','MiddleName','phone','delivery','city_query','point_query','house','flat','note'];
    const settings = ['partner','origin','handover','payer','numbers','date_from','date_to'];
    const keys = [...settings,'customer',...destination,'city','point'];
    const values = names => Object.fromEntries(names.map(k => [k,field(k).value.trim()]));
    let book = [], token = '', expiry, debounce, busy = false;

    async function request(command,data = {}) {
        const body = new URLSearchParams({action:'pnpm_courier',nonce:c.nonce,command});
        for (const [k,v] of Object.entries(data)) {
            if (k === 'boxes') v.forEach((box,i) => {
                for (const [key,value] of Object.entries(box)) body.append('boxes['+i+']['+key+']',value);
            });
            else body.set(k,v);
        }
        const res = await fetch(c.url,{method:'POST',body,credentials:'same-origin'});
        const response = await res.json();
        if (!res.ok || !response.success) throw new Error(response?.data?.message || c.failed);
        return response.data;
    }

    function invalidate() {
        clearTimeout(expiry);
        token = '';
        review.hidden = true;
        agree.checked = false;
        create.disabled = true;
        status.textContent = '';
    }
    function boxes() {
        const lines = field('packages').value.trim().split(/\r?\n/).filter(s=>s.trim());
        if (!lines.length || lines.length > 20) throw new Error(t.boxError);
        return lines.map((line,i) => {
            const m = line.trim().match(/^(?:(\d+)\)\s*)?(\d+(?:[.,]\d{1,3})?)\s*(?:кг|kg)?[,\s;]+(\d+(?:[.,]\d{1,3})?)\s*[*xх×]\s*(\d+(?:[.,]\d{1,3})?)\s*[*xх×]\s*(\d+(?:[.,]\d{1,3})?)\s*(?:см|cm)?$/iu);
            if (!m || (m[1] && +m[1] !== i+1)) throw new Error(t.boxError+' #'+(i+1));
            const vals = m.slice(2).map(s=>s.replace(',','.'));
            if (vals.some(x=>Number(x)<0.1 || Number(x)>10000)) throw new Error(t.boxError+' #'+(i+1));
            const [weight,length,width,height] = vals;
            return {weight,length,width,height};
        });
    }
    function count() {
        const area = find('#pnpm-account-count');
        try {
            const rows = boxes();
            area.textContent = [t.places,rows.length,t.weight,Number(rows.reduce((n,x)=>n+Number(x.weight),0).toFixed(3))].join(' · ');
        } catch (e) { area.textContent = field('packages').value.trim() ? e.message : ''; }
    }
    function select(name,items,preferred = '') {
        const el = field(name);
        el.replaceChildren(new Option('—',''),...items.map(r=>new Option(r.label,r.ref)));
        if (preferred) el.value = preferred;
        else if (items.length===1) el.selectedIndex=1;
    }
    function showBook(items) {
        book = items;
        select('book',book);
    }
    function clearRecipient() {
        for (const name of destination) field(name).value = name==='delivery'?'branch':'';
        select('city',[]); select('point',[]);
        find('#pnpm-account-door').hidden = true;
    }
    function lines(area,rows) {
        area.replaceChildren();
        for (const row of rows) {
            const el = document.createElement('p');
            el.textContent = row.join(' · ');
            area.append(el);
        }
    }
    async function loadBook() {
        showBook([]);
        if (field('customer').value) showBook((await request('account_book',values(['partner','customer']))).items);
    }
    async function customers(id = '') {
        clearRecipient();
        showBook([]);
        select('customer',[]);
        const data = await request('account_customers',{...values(['partner']),customer:id});
        select('customer',data.items,id);
        if (!field('customer').value) throw new Error(t.choose);
        await loadBook();
    }
    async function directory(name,preferred = '') {
        const data = await request(name==='city'?'account_cities':'account_points',
            values(['customer','partner','city_query','city','delivery','point_query']));
        select(name,data.items,preferred);
        if (!field(name).value) throw new Error(t.choose);
    }
    async function restore(data) {
        clearRecipient();
        for (const key of destination) if (typeof data[key]==='string') field(key).value = data[key];
        find('#pnpm-account-door').hidden = field('delivery').value!=='address';
        await directory('city',data.city);
        await directory('point',data.point);
    }
    function preview(p) {
        const to = p.recipient;
        lines(review.querySelector('div'),[
            [field('customer').selectedOptions[0].text,field('partner').value,p.numbers.join(', ')],
            ...(p.invoices||[]).map(r=>[r.number,r.date,t.warehouse,r.warehouse,r.amount+' UAH']),
            [p.from,p.sender,p.phone,p.pickup,p.service],
            [to.name,to.phone,to.city_label,to.address],
            [t.amount,p.total,t.declared,p.declared,t.noCod],
            [t.estimate,p.estimate,p.payer==='Sender'?t.sender:t.recipient],
            [t.places,p.boxes.length,t.weight,p.weight],
            ...p.boxes.map((b,i)=>['#'+(i+1),t.weight,b.weight,[b.length,b.width,b.height].join(' × ')+' cm'])
        ]);
        review.hidden=false;
        agree.disabled=!p.enabled;
        if (!p.enabled) { status.textContent=c.disabled; return; }
        token=p.token;
        expiry=setTimeout(()=>{invalidate();status.textContent=c.expired;},300000);
    }
    async function run(work) {
        if (busy) return;
        busy=fields.disabled=true;
        status.textContent=c.busy;
        try {
            await work();
            if (status.textContent===c.busy) status.textContent='';
        } catch (err) {
            status.textContent=err.message || c.failed;
        } finally { busy=fields.disabled=false; }
    }

    function edited(e) {
        invalidate();
        const key=e.target.name;
        if (['origin','partner','customer','numbers','date_from','date_to'].includes(key)) invoices.replaceChildren();
        if (key==='partner') {select('customer',[]);showBook([]);clearRecipient();}
        if (key==='city_query') select('city',[]);
        if (['city_query','city','point_query','delivery'].includes(key)) select('point',[]);
        find('#pnpm-account-door').hidden=field('delivery').value!=='address';
        if (key==='packages') count();
    }
    fields.addEventListener('input',edited);
    fields.addEventListener('change',edited);
    field('customer').addEventListener('change',()=>{clearRecipient();run(loadBook);});
    field('partner').addEventListener('input',()=>{
        clearTimeout(debounce);
        const partner=field('partner').value.trim(), options=find('#pnpm-account-partners');
        options.replaceChildren();
        if (partner.length<2) return;
        debounce=setTimeout(async()=>{
            try {
                const data=await request('transfer_partners',{partner});
                if (field('partner').value.trim()===partner)
                    for (const row of data.items) options.append(new Option(row.name,row.code));
            } catch { /* Exact code still works. */ }
        },350);
    });
    agree.addEventListener('change',()=>{create.disabled=!agree.checked || !token;});
    panel.addEventListener('click',e=>{
        const cmd=e.target.closest('[data-account]')?.dataset.account;
        if (!cmd || busy) return;
        const submitted=token, confirmed=agree.checked;
        invalidate();
        run(async()=>{
            if (cmd==='customers') return customers();
            if (cmd==='cities') {select('point',[]);return directory('city');}
            if (cmd==='points') return directory('point');
            if (cmd==='invoices') {
                const p=await request('account_invoices',values([...settings,'customer']));
                lines(invoices,[...p.items.map(r=>[r.number,r.date,t.warehouse,r.warehouse,r.amount+' UAH']),[t.amount,p.total,t.declared,p.declared]]);
            }
            if (cmd==='use' || cmd==='remove') {
                const item=book.find(x=>x.ref===field('book').value);
                if (!item) throw new Error(t.choose);
                if (cmd==='use') return restore(item.data);
                if (!window.confirm(t.confirmRemove)) return;
                showBook((await request('account_remove',{...values(['customer','partner']),key:item.ref})).items);
                clearRecipient();
                status.textContent=t.saved;
            }
            if (cmd==='save') {
                showBook((await request('account_save',values([...destination,'city','point','customer','partner']))).items);
                status.textContent=t.saved;
            }
            if (cmd==='export') {
                const data={version:1,...values([...keys,'packages'])};
                const a=document.createElement('a');
                a.href=URL.createObjectURL(new Blob([JSON.stringify(data,null,2)],{type:'application/json'}));
                a.download='np-'+data.numbers.replace(/\D+/g,'-')+'.json';
                a.click();
                setTimeout(()=>URL.revokeObjectURL(a.href),1000);
            }
            if (cmd==='preview') preview(await request('account_preview',{...values(keys),boxes:boxes()}));
            if (cmd==='create' && submitted && confirmed) {
                const done=await request('account_create',{token:submitted,agreed:'1'});
                const url=new URL(location.href);
                url.hash='pnpm-transfer-'+done.id;
                if (url.searchParams.has('ready_page')) {
                    url.searchParams.delete('ready_page');
                    location.replace(url.href);
                } else {
                    location.replace(url.href);
                    location.reload();
                }
            }
        });
    });
    find('#pnpm-account-file').addEventListener('change',e=>{
        const file=e.target.files[0];
        if (!file) return;
        e.target.value='';
        invalidate();
        run(async()=>{
            if (file.size>24000) throw new Error(t.invalid);
            const data=JSON.parse(await file.text());
            if (data.version!==1 || !data.customer || !data.partner || [...keys,'packages'].some(k=>k in data && typeof data[k]!=='string')) throw new Error(t.invalid);
            invoices.replaceChildren();
            if (panel.dataset.customer && panel.dataset.customer!=='0' && panel.dataset.customer!==data.customer) throw new Error(t.invalid);
            for (const k of [...settings,'packages']) field(k).value=data[k] || '';
            if (!data.origin && data.origin_name) {
                const match=[...field('origin').options].filter(o=>o.text===data.origin_name);
                if (match.length===1) field('origin').value=match[0].value;
            }
            count();
            await customers(data.customer);
            await restore(data);
        });
    });
    if (panel.dataset.customer && panel.dataset.customer!=='0') run(()=>customers(panel.dataset.customer));
})();
