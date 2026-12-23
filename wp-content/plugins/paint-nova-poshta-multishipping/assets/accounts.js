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
    const filters = ['partner','customer','origin','document_type','date_from','date_to'];
    const settings = ['partner','origin','handover','payer','numbers','document_type','document_ids','date_from','date_to','cod_amount','cod_service','cod_fee_payer'];
    const dispatch = find('.pnpm-dispatch');
    const collect = field('cod_enabled'), amount = field('cod_amount');
    let documentTotal = '';
    function collectionFields() {
        find('#pnpm-folio-collection').hidden = !collect.checked;
        const transfer = field('cod_service').value === 'money_transfer';
        field('cod_fee_payer').closest('label').hidden = !transfer;
        if (!transfer) field('cod_fee_payer').value = '';
    }
    function resetAmount(total = '') {
        documentTotal = total;
        amount.value = collect.checked ? total : '';
    }
    const documentFields = [...settings,'cod_enabled','customer'];
    const keys = [...documentFields,'dispatch_ref',...destination,'city','point'];
    const values = names => Object.fromEntries(names.map(k => [k,k==='cod_enabled' ? (collect.checked?'1':'0') : field(k).value.trim()]));
    let book = [], token = '', expiry, debounce, busy = false;

    const drafts = find('#pnpm-drafts'), draftStatus = find('#pnpm-draft-status');
    const scope = panel.dataset.customer || '0';
    const customerLink = scope !== '0';
    const initialPartner = field('partner').value;
    let active = '', revision = '', dirty = false, autoTimer, saving, editVersion = 0;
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

    function draftMessage(message, error = false) {
        for (const el of [draftStatus,find('#pnpm-draft-notice')]) {
            el.textContent = message;
            el.classList.toggle('pnpm-error',error);
            el.classList.toggle('pnpm-saved',!error && (message===t.draftSaved || message===t.draftOpened));
        }
    }
    function bindDraft(ref = '', version = '') {
        active = ref;
        revision = version;
        drafts.value = active;
        field('partner').readOnly = !!active || customerLink;
        field('customer').disabled = !!active || customerLink;
        find('[data-account="customers"]').disabled = !!active || customerLink;
    }
    function updateList(item) {
        const option = new Option(item.label,item.ref);
        option.dataset.revision = item.revision;
        [...drafts.options].find(o=>o.value===item.ref)?.remove();
        drafts.add(option,1);
    }
    function scheduleSave() {
        clearTimeout(autoTimer);
        if (!dirty || !field('customer').value || !(active || field('numbers').value.trim() || field('packages').value.trim())) return;
        autoTimer=setTimeout(()=>{
            if (!busy && !saving && dirty) saveDraft().catch(()=>{});
        },1100);
    }
    function changed() {
        editVersion++;
        dirty=true;
        draftMessage(t.draftDirty);
        scheduleSave();
    }
    function draftData() {
        return {...values(keys),packages:field('packages').value.trim(),scope,draft:active,revision};
    }
    async function saveDraft() {
        if (!field('customer').value) throw new Error(t.draftSelectCustomer);
        if (saving) await saving;
        if (active && !dirty) return;
        clearTimeout(autoTimer);
        const snapshot=draftData(), at=editVersion;
        draftMessage(t.draftSaving);
        saving=(async()=>{
            try {
                const item=await request('account_draft_save',snapshot);
                // Keep the manager's selection if they chose another draft during autosave.
                const selected=drafts.value;
                updateList(item);
                if (field('customer').value!==snapshot.customer || field('partner').value.trim()!==snapshot.partner) return;
                bindDraft(item.ref,item.revision);
                if (selected && selected!==snapshot.draft) drafts.value=selected;
                dirty=editVersion!==at;
                draftMessage(dirty?t.draftDirty:t.draftSaved);
            } catch (e) {
                dirty=true;
                const message=e.message && e.message!==c.failed && !(e instanceof TypeError || e instanceof SyntaxError) ? e.message : t.draftError;
                draftMessage(message,true);
                throw new Error(message);
            } finally {
                saving=null;
                if (editVersion!==at) scheduleSave();
            }
        })();
        await saving;
    }
    window.addEventListener('beforeunload',event=>{
        if (!dirty && !saving) return;
        event.preventDefault();
        event.returnValue='';
    });
    function clearDraft() {
        clearTimeout(autoTimer);
        clearTimeout(debounce);
        bindDraft();
        if (shared) shared.replaceChildren();
        dirty=false;
        draftMessage('');
        resetCatalogue();
        clearRecipient();
        select('customer',[]);
        showBook([]);
        for (const name of settings) {
            const el=field(name);
            if (el.tagName==='SELECT') el.selectedIndex=0;
            else el.value=el.defaultValue;
        }
        collect.checked=false;
        collectionFields();
        field('partner').value=initialPartner;
        setSelection();
        dispatch.restore?.();
        field('packages').value='';
        restoreBoxes();
    }
    async function openDraft(key) {
        if (!key) throw new Error(t.draftChoose);
        if (dirty && !window.confirm(t.draftDiscard)) return;
        const item=await request('account_draft_open',{draft:key,scope});
        const data=item.data;
        clearDraft();
        updateList(item);
        bindDraft(key,item.revision);
        restoreSettings(data);
        dispatch.restore?.(data.dispatch_ref);
        restoreBoxes();
        await customers(data.customer);
        // Keep partial drafts intact, even if the carrier directory is unavailable.
        for (const k of destination) field(k).value=data[k] || '';
        find('#pnpm-account-door').hidden=field('delivery').value!=='address';
        try {
            if (data.city) await directory('city',data.city);
            if (data.city && data.point) await directory('point',data.point);
        } catch {
            draftMessage(t.draftRestore,true);
            return;
        }
        draftMessage(t.draftOpened);
    }
    async function draftCommand(cmd,key) {
        if (cmd==='draft-save') return saveDraft();
        if (cmd==='draft-open') return openDraft(key);
        if (cmd==='draft-remove') {
            if (!key) throw new Error(t.draftChoose);
            const option=[...drafts.options].find(o=>o.value===key);
            if (!option || !window.confirm(t.draftDelete+'\n'+option.text)) return;
            await request('account_draft_remove',{draft:key,scope,revision:option.dataset.revision});
            option.remove();
            if (key!==active) {drafts.value=active;status.textContent=t.draftRemoved;return;}
        } else if (dirty && !window.confirm(t.draftDiscard)) return;
        clearDraft();
        if (customerLink) await customers(scope);
        if (cmd==='draft-remove') draftMessage(t.draftRemoved);
    }
    function invalidate() {
        clearTimeout(expiry);
        token = '';
        review.hidden = true;
        agree.checked = false;
        create.disabled = true;
        status.textContent = '';
    }
    const invalidMeasure = x => !/^\d{1,5}(?:\.\d{1,3})?$/.test(x) || Number(x)<0.1 || Number(x)>10000;
    function parseBox(line,i) {
        const m = line.trim().match(/^(?:(\d+)\)\s*)?(\d+(?:[.,]\d{1,3})?)\s*(?:кг|kg)?[,\s;]+(\d+(?:[.,]\d{1,3})?)\s*[*xх×]\s*(\d+(?:[.,]\d{1,3})?)\s*[*xх×]\s*(\d+(?:[.,]\d{1,3})?)\s*(?:см|cm)?$/iu);
        if (!m || (m[1] && +m[1] !== i+1)) throw new Error(t.boxError+' #'+(i+1));
        const vals = m.slice(2).map(s=>s.replace(',','.'));
        if (vals.some(invalidMeasure)) throw new Error(t.boxError+' #'+(i+1));
        return vals;
    }
    function boxes() {
        if (!editor.hidden) {
            return [...rows.children].map((row,i)=>{
                const vals = readRow(row).map(x=>x.replace(',','.'));
                if (vals.some(invalidMeasure)) throw new Error(t.boxFields+' #'+(i+1));
                const [weight,length,width,height] = vals;
                return {weight,length,width,height};
            });
        }
        const lines = packages.value.trim().split(/\r?\n/).filter(s=>s.trim());
        if (!lines.length || lines.length > 20) throw new Error(t.boxError);
        return lines.map((line,i)=>{
            const [weight,length,width,height] = parseBox(line,i);
            return {weight,length,width,height};
        });
    }
    function count() {
        const area = find('#pnpm-account-count');
        area.classList.remove('pnpm-error');
        try {
            const packed = boxes();
            const weight = Number(packed.reduce((total,row)=>total+Number(row.weight),0).toFixed(3));
            area.textContent = t.places+' '+packed.length+'  ·  '+weight+' '+t.kg;
        } catch (e) {
            area.textContent = packages.value.trim() ? e.message : '';
            area.classList.toggle('pnpm-error', editor.hidden);
        }
    }
    // Keep the existing packages string for autosave, old drafts, pasted lists and file interchange.
    const packages = field('packages'), editor = find('#pnpm-pack-editor'), list = find('#pnpm-pack-list');
    const rows = find('#pnpm-pack-rows');
    const measures = row => [...row.querySelectorAll('input')];
    const readRow = row => measures(row).map(input=>input.value.trim());
    function insertBox(values = [], after = null) {
        const row = find('#pnpm-pack-row').content.firstElementChild.cloneNode(true);
        measures(row).forEach((input,i)=>{input.value=values[i] || '';});
        if (after) after.after(row);
        else rows.append(row);
        return row;
    }
    function numberBoxes() {
        const size = rows.childElementCount;
        find('[data-pack=add]').disabled = size >= 20;
        [...rows.children].forEach((row,i)=>{
            row.querySelector('strong').textContent = '#'+(i+1);
            row.querySelector('[data-pack=copy]').disabled = size >= 20;
            row.querySelector('[data-pack=remove]').hidden = size === 1;
        });
    }
    function showEditor(enabled) {
        editor.hidden = !enabled;
        list.hidden = enabled;
    }
    function restoreBoxes() {
        rows.replaceChildren();
        const lines = packages.value.trim().split(/\r?\n/).filter(s=>s.trim());
        try {
            if (lines.length > 20) throw new Error(t.boxError);
            if (!lines.length) insertBox();
            lines.forEach((line,i)=>{
                // The editor can autosave a partially filled row. Never discard an empty dimension.
                const partial = line.trim().match(/^([\d.,]*)\s*кг,\s*([\d.,]*)\s*×\s*([\d.,]*)\s*×\s*([\d.,]*)\s*см$/u);
                insertBox(partial ? partial.slice(1) : parseBox(line,i));
            });
            numberBoxes();
            showEditor(true);
        } catch { showEditor(false); }
        count();
    }
    function syncBoxes() {
        const values = [...rows.children].map(readRow);
        packages.value = values.length===1 && values[0].every(v=>!v) ? '' :
            values.map(([w,l,b,h])=>w+' кг, '+l+' × '+b+' × '+h+' см').join('\n');
        invalidate();
        changed();
        count();
    }
    rows.addEventListener('input',syncBoxes);
    find('.pnpm-pack').addEventListener('click',event=>{
        const command = event.target.dataset.pack;
        if (!command || busy) return;
        if (command==='paste') {
            showEditor(false);
            packages.focus();
            packages.select();
            return;
        }
        if (command==='edit') {
            restoreBoxes();
            if (editor.hidden) packages.focus();
            else rows.querySelector('input').focus();
            return;
        }
        const row = event.target.closest('.pnpm-pack-row');
        if (command==='remove' && rows.childElementCount>1) row.remove();
        if (['add','copy'].includes(command) && rows.childElementCount<20) {
            const added = command==='copy' ? insertBox(readRow(row),row) : insertBox();
            added.querySelector('input').focus();
        }
        numberBoxes();
        syncBoxes();
    });
    restoreBoxes();
    function select(name,items,preferred = '') {
        const el = field(name);
        el.replaceChildren(new Option('—',''),...items.map(r=>new Option(r.label,r.ref)));
        if (preferred) el.value = preferred;
        else if (items.length===1) el.selectedIndex=1;
    }
    function showBook(items) {
        book = items;
        select('book',book);
        if (!items.length && shared && !field('customer').value) shared.replaceChildren();
    }
    const shared = find('#pnpm-account-book');
    function clearRecipient() {
        for (const name of destination) field(name).value = name==='delivery'?'branch':'';
        select('city',[]); select('point',[]);
        find('#pnpm-account-door').hidden = true;
    }
    function lines(area,rows,highlight) {
        area.replaceChildren();
        for (const row of rows) {
            const el = document.createElement('p');
            el.textContent = row.join(' · ');
            if (highlight && row[0]===highlight) el.className='pnpm-collection';
            area.append(el);
        }
    }
    async function loadBook() {
        showBook([]);
        if (shared) shared.replaceChildren();
        const customer = field('customer').value;
        if (!customer) return;
        const data = await request('account_book',values(['partner','customer']));
        if (field('customer').value !== customer) return;
        showBook(data.items);
        if (shared && data.shared?.owner === Number(customer)) {
            const node = document.createElement('div');
            node.className = 'pnpm-book';
            node.dataset.pnpmBook = JSON.stringify(data.shared);
            shared.append(node);
            node.dispatchEvent(new CustomEvent('pnpm_book_mount', {bubbles:true}));
        }
    }
    async function customers(id = '') {
        clearRecipient();
        select('customer',[]);
        showBook([]);
        resetCatalogue();
        const data = await request('account_customers',{...values(['partner']),customer:id});
        select('customer',data.items,id);
        if (!field('customer').value || (id && field('customer').value!==id)) {
            docMessage(t.docCustomer,true);
            throw new Error(t.choose);
        }
        queueCatalogue();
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
    shared?.addEventListener('pnpm_book_use', event => {
        const {owner,row} = event.detail;
        if (busy || String(owner) !== field('customer').value) return;
        invalidate();
        clearRecipient();
        field('FirstName').value = row.first;
        field('LastName').value = row.last;
        field('phone').value = row.phone;
        field('delivery').value = row.delivery_type;
        field('city_query').value = row.city_label.split(',')[0].replace(/^\S+\. /,'');
        select('city',[{ref:row.city_ref,label:row.city_label}],row.city_ref);
        if (row.delivery_type === 'branch') {
            field('point_query').value = row.point_label.match(/№\s*(\d+)/)?.[1] || row.point_label;
            select('point',[{ref:row.point_ref,label:row.point_label}],row.point_ref);
            status.textContent = '';
        } else {
            find('#pnpm-account-door').hidden = false;
            field('point_query').value = row.address;
            status.textContent = event.detail.hint;
        }
        changed();
    });
    // The list is a convenience only. The server verifies IDs, prices and reservations again.
    const docTable=find('#pnpm-doc-table'), docBody=docTable.querySelector('tbody');
    const docStatus=find('#pnpm-doc-status'), docTotal=find('#pnpm-doc-total');
    const docIds=field('document_ids'), numbers=field('numbers'), clearDocs=find('[data-account="clear-documents"]');
    const selectedIds=()=>docIds.value ? docIds.value.split(',') : [];
    let catalogueTimer, generation=0, choices=[];
    function docMessage(message='', error=false) {
        docStatus.textContent=message;
        docStatus.classList.toggle('pnpm-error',error);
    }
    function resetCatalogue() {
        clearTimeout(catalogueTimer);
        generation++;
        docBody.replaceChildren();
        choices=[];
        docTable.hidden=true;
        docTotal.textContent='';
        docMessage();
        invoices.replaceChildren();
    }
    function setSelection(ids='',text='') {
        resetAmount();
        docIds.value=ids;
        numbers.value=text;
        numbers.readOnly=!!ids;
        clearDocs.hidden=!ids;
        invoices.replaceChildren();
    }
    function restoreSettings(data) {
        for (const k of [...settings,'packages']) field(k).value=data[k] || '';
        field('document_type').value=data.document_type || 'ACCOUNT';
        setSelection(data.document_ids,data.numbers);
        collect.checked=data.cod_enabled==='1';
        amount.value=data.cod_amount || '';
        collectionFields();
    }
    function drawSelection() {
        const ids=selectedIds(), origin=field('origin').value;
        const picked=ids.map(id=>choices.find(row=>row.id===id));
        const stale=picked.some(row=>!row || row.blocked || row.origin!==origin) ||
            (ids.length>0 && picked.map(row=>row.number).join(', ')!==numbers.value);
        let cents=0;
        for (const row of choices) {
            const checked=ids.includes(row.id);
            const reason=row.blocked || (origin && row.origin!==origin ? t.docOther :
                (!checked && ids.length>=20 ? t.docLimit : ''));
            row.box.checked=checked;
            row.box.disabled=!!reason || stale;
            row.note.textContent=reason;
            row.box.closest('tr').classList.toggle('pnpm-picked',checked);
            if (checked && !stale) cents+=Math.round(Number(row.amount)*100);
        }
        documentTotal=ids.length && !stale ? (cents/100).toFixed(2) : '';
        docTotal.textContent=!ids.length || stale ? '' :
            [t.selected+' '+ids.length+' / 20', t.amount+' '+(cents/100).toFixed(2), t.declared+' '+Math.ceil(cents/100)].join(' · ');
        docMessage(stale?t.docReload:choices.length?'':t.docNone,stale);
    }
    function renderCatalogue(items) {
        const fragment=document.createDocumentFragment();
        const headers=[...docTable.querySelectorAll('th')].map(th=>th.textContent);
        choices=items.map(item=>{
            const tr=document.createElement('tr');
            const label=document.createElement('label'), box=document.createElement('input'), note=document.createElement('small');
            box.type='checkbox';
            box.value=item.id;
            label.append(box,document.createTextNode(item.number));
            tr.insertCell().append(label,note);
            for (const value of [item.date,item.location+' · '+item.warehouse,item.amount,item.operation,item.source_info,item.additional_info,item.id]) {
                const cell=tr.insertCell();
                cell.dataset.label=headers[cell.cellIndex];
                cell.textContent=value || '—';
                if (!value) cell.classList.add('pnpm-doc-empty');
            }
            fragment.append(tr);
            const blocked=item.used?t.docUsed:!(Number(item.amount)>0)?t.docBlocked:'';
            return {...item,box,note,blocked};
        });
        docBody.replaceChildren(fragment);
        docTable.hidden=!items.length;
        drawSelection();
    }
    docBody.addEventListener('change',event=>{
        if (!event.target.matches('input[type=checkbox]') || busy) return;
        const picked=choices.filter(row=>row.box.checked);
        if (!field('origin').value && picked.length) {
            field('origin').value=picked[0].origin;
            dispatch.restore?.();
        }
        invalidate();
        setSelection(picked.map(row=>row.id).join(','),picked.map(row=>row.number).join(', '));
        drawSelection();
        resetAmount(documentTotal);
        changed();
    });
    function queueCatalogue(delay=0) {
        resetCatalogue();
        if (!field('customer').value) {docMessage(t.docCustomer);return;}
        const params=values(filters), version=generation;
        const span=(Date.parse(params.date_to)-Date.parse(params.date_from))/86400000;
        if (!Number.isFinite(span) || span<0 || span>365) {docMessage(t.docPeriod,true);return;}
        docMessage(t.docLoading);
        catalogueTimer=setTimeout(async()=>{
            try {
                const data=await request('account_documents',params);
                if (version===generation) renderCatalogue(data.items);
            } catch (e) {
                if (version===generation) docMessage(e.message || c.failed,true);
            }
        },delay);
    }

    function preview(p) {
        const to = p.recipient;
        lines(review.querySelector('div'),[
            [field('customer').selectedOptions[0].text,field('partner').value,p.document_type==='EXPENSE'?t.expense:t.account,p.numbers.join(', ')],
            ...(p.invoices||[]).map(r=>[r.number,r.date,t.warehouse,r.warehouse,r.amount+' UAH']),
            [p.from,p.sender,p.phone,p.pickup,p.service],
            [to.name,to.phone,to.city_label,to.address],
            [t.amount,p.total,t.declared,p.declared],
            ...p.cod_summary.map(line=>[line]),
            [t.estimate,p.estimate,p.payer==='Sender'?t.sender:t.recipient],
            [t.places,p.boxes.length,t.weight,p.weight],
            ...p.boxes.map((b,i)=>['#'+(i+1),t.weight,b.weight,[b.length,b.width,b.height].join(' × ')+' cm'])
        ],p.cod_summary[0]);
        review.hidden=false;
        agree.disabled=!p.enabled;
        if (!p.enabled) { status.textContent=c.disabled; return; }
        token=p.token;
        expiry=setTimeout(()=>{invalidate();status.textContent=c.expired;},300000);
    }
    async function run(work) {
        if (busy) return;
        busy=fields.disabled=true;
        clearTimeout(autoTimer);
        status.textContent=c.busy;
        try {
            if (saving) await saving;
            await work();
            if (status.textContent===c.busy) status.textContent='';
        } catch (err) {
            status.textContent=err.message || c.failed;
        } finally {
            busy=fields.disabled=false;
            if (dirty && !draftStatus.classList.contains('pnpm-error')) scheduleSave();
        }
    }

    function edited(e) {
        const key=e.target.name;
        if (!key) {
            if (e.target===drafts) invalidate();
            return;
        }
        if (key==='book') return;
        invalidate();
        if (key==='cod_enabled') {
            invoices.replaceChildren();
            if (collect.checked && !amount.value) amount.value=documentTotal;
            collectionFields();
        }
        if (key==='cod_service') collectionFields();
        if (key==='numbers') {
            resetAmount();
            invoices.replaceChildren();
            if (choices.length) drawSelection();
        }
        if (key==='partner') {select('customer',[]);showBook([]);clearRecipient();}
        if (filters.includes(key)) {
            resetAmount();
            if (docIds.value || ['partner','customer','document_type'].includes(key)) setSelection();
            queueCatalogue(key.startsWith('date_') ? 500 : 150);
        }
        if (key==='city_query') select('city',[]);
        if (['city_query','city','point_query','delivery'].includes(key)) select('point',[]);
        find('#pnpm-account-door').hidden=field('delivery').value!=='address';
        if (key==='packages') count();
        if (key!=='partner' && key!=='customer') changed();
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
        const submitted=token, confirmed=agree.checked, selectedDraft=drafts.value;
        invalidate();
        if (cmd==='documents') return queueCatalogue();
        if (cmd==='clear-documents') {
            setSelection();
            if (choices.length) drawSelection();
            else queueCatalogue();
            changed();
            return;
        }
        run(async()=>{
            if (cmd.startsWith('draft-')) return draftCommand(cmd,selectedDraft);
            if (cmd==='customers') {
                if (docIds.value) setSelection();
                return customers();
            }
            if (cmd==='cities') {select('point',[]);await directory('city');changed();return;}
            if (cmd==='points') {await directory('point');changed();return;}
            if (cmd==='invoices') {
                try {
                    const p=await request('account_invoices',values(documentFields));
                    const suggested=amount.value===documentTotal;
                    documentTotal=p.collection_limit ?? p.total;
                    if (collect.checked && (!amount.value || suggested) && documentTotal!==amount.value) {
                        amount.value=documentTotal;
                        changed();
                    }
                    lines(invoices,[...p.items.map(r=>[r.number,r.date,t.warehouse,r.warehouse,r.amount+' UAH']),[t.amount,p.total,t.declared,p.declared],
                        ...(p.collection_limit!=null?[[t.codLimit,p.collection_limit]]:[])]);
                } catch (err) {
                    invoices.replaceChildren();
                    docMessage(err.message || c.failed,true);
                }
            }
            if (cmd==='use' || cmd==='remove') {
                const item=book.find(x=>x.ref===field('book').value);
                if (!item) throw new Error(t.choose);
                if (cmd==='use') {await restore(item.data);changed();return;}
                if (!window.confirm(t.confirmRemove)) return;
                showBook((await request('account_remove',{...values(['customer','partner']),key:item.ref})).items);
                clearRecipient();
                changed();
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
            if (cmd==='preview') {
                const packed=boxes();
                if (collect.checked && !amount.value.trim()) throw new Error(t.codMissing);
                await saveDraft();
                preview(await request('account_preview',{...draftData(),boxes:packed}));
            }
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
            if ((dirty || active) && !window.confirm(t.draftDiscard)) return;
            clearDraft();
            restoreSettings(data);
            if (!data.origin && data.origin_name) {
                const match=[...field('origin').options].filter(o=>o.text===data.origin_name);
                if (match.length===1) field('origin').value=match[0].value;
            }
            dispatch.restore?.(data.dispatch_ref);
            restoreBoxes();
            await customers(data.customer);
            await restore(data);
            changed();
        });
    });
    bindDraft();
    if (customerLink) run(()=>customers(scope));
})();
