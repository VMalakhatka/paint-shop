(() => {
    'use strict';
    const panel = document.querySelector('#pnpm-office');
    if (!panel) return;
    const c = window.pnpmCourier, t = window.pnpmTransfer;
    const find = selector => panel.querySelector(selector);
    const fields = find('#pnpm-transfer-fields'), review = find('#pnpm-transfer-review');
    const boxes = find('#pnpm-transfer-boxes'), rows = find('#pnpm-transfer-items');
    const agreed = find('#pnpm-transfer-agree'), create = find('[data-office="transfer_create"]');
    const field = name => fields.querySelector('[name="' + name + '"]');
    const result = find('#pnpm-transfer-result');
    const history = find('#pnpm-transfer-history');
    if (history && /^#pnpm-transfer-\d+$/.test(location.hash)) {
        history.open = true;
        document.getElementById(location.hash.slice(1))?.scrollIntoView();
    }
    let token = '', expiry, search, busy = false;

    async function request(command, data) {
        const body = new URLSearchParams({action:'pnpm_courier', nonce:c.nonce, command});
        for (const [k,v] of Object.entries(data)) {
            if (k === 'boxes') v.forEach((box,i) => {
                for (const [key,value] of Object.entries(box)) body.append('boxes['+i+']['+key+']',value);
            });
            else if (k === 'documents') v.forEach(id => body.append('documents[]',id));
            else body.set(k,v);
        }
        const response = await fetch(c.url,{method:'POST',body,credentials:'same-origin'});
        const json = await response.json();
        if (!response.ok || !json.success) {
            const message = json?.data?.message || (command === 'transfer_route' ? t.routeError : c.failed);
            throw new Error(message);
        }
        return json.data;
    }

    function invalidate() {
        clearTimeout(expiry);
        token = '';
        review.hidden = true;
        agreed.checked = false;
        create.disabled = true;
        result.textContent = '';
    }
    function selected() {
        return [...rows.querySelectorAll('input:checked')];
    }
    function totals() {
        const checked = selected();
        const cents = checked.reduce((sum,node) => sum + Math.round(100 * Number(node.dataset.amount)),0);
        find('#pnpm-transfer-total').textContent = checked.length
            ? t.selected + ' ' + checked.length + ' · ' + t.amount + ' ' + (cents/100).toFixed(2) : '';
    }
    function addBox() {
        boxes.append(find('#pnpm-box-template').content.cloneNode(true));
    }
    function boxButtons() {
        boxes.querySelectorAll('button').forEach(button => button.disabled = boxes.children.length <= 1);
        find('[data-box="add"]').disabled = boxes.children.length >= 20;
    }
    let routeKey = '', routeVersion = 0;
    async function loadRoute(refresh = false) {
        const origin = field('origin').value, destination = field('destination').value;
        const key = origin + ':' + destination;
        if (!refresh && key === routeKey) return; // input and change fire for the same choice.
        const version = ++routeVersion;
        const button = find('[data-office="transfer_route"]'), status = find('#pnpm-company');
        const warning = find('#pnpm-route-warning');
        const previous = key === routeKey ? {address:field('address').value, contact:field('contact').value} : {};
        routeKey = key;
        invalidate();
        status.classList.remove('pnpm-error');
        status.textContent = '';
        warning.hidden = true;
        button.disabled = false;
        for (const name of ['address','contact']) field(name).replaceChildren(new Option('—',''));
        if (!origin || !destination) {
            if (refresh) (origin ? field('destination') : field('origin')).reportValidity();
            return;
        }
        if (origin === destination) {
            status.classList.add('pnpm-error');
            status.textContent = t.differentStores;
            return;
        }
        button.disabled = true;
        status.textContent = t.loadingRoute;
        try {
            const out = await request('transfer_route',{origin,destination});
            if (version !== routeVersion) return;
            if (!out?.company || !Object.keys(out.addresses || {}).length || !Object.keys(out.contacts || {}).length) {
                throw new Error(t.routeError);
            }
            for (const [name,items] of [['address',out.addresses],['contact',out.contacts]]) {
                for (const [id,label] of Object.entries(items)) field(name).append(new Option(label,id,false,id === previous[name]));
            }
            status.textContent = out.company;
            warning.querySelector('span').textContent = out.warning || '';
            warning.hidden = !out.warning;
        } catch (error) {
            if (version !== routeVersion) return;
            status.classList.add('pnpm-error');
            status.textContent = error instanceof TypeError || error instanceof SyntaxError ? t.routeError : error.message || t.routeError;
        } finally {
            if (version === routeVersion) button.disabled = false;
        }
    }

    if (fields) {
        addBox();
        boxButtons();
        agreed.addEventListener('change',() => { create.disabled = !agreed.checked || !token; });
        fields.addEventListener('click',e => {
            if (!e.target.dataset.box || busy) return;
            invalidate();
            if (e.target.dataset.box === 'add' && boxes.children.length < 20) addBox();
            if (e.target.dataset.box === 'remove' && boxes.children.length > 1) e.target.parentNode.remove();
            boxButtons();
        });
        function edited(e) {
            invalidate();
            const key = e.target.name;
            if (key === 'origin' || key === 'destination') loadRoute();
            if (['origin','partner','document_type','date_from','date_to'].includes(key)) {
                rows.replaceChildren();
                rows.closest('table').hidden = true;
            }
            totals();
        }
        fields.addEventListener('input',edited);
        fields.addEventListener('change',edited);
        if (field('origin').value && field('destination').value) loadRoute();
        field('partner').addEventListener('input',() => {
            const partner = field('partner').value.trim(), options = find('#pnpm-transfer-partners');
            clearTimeout(search);
            options.replaceChildren();
            if (partner.length < 2) return;
            search = setTimeout(async () => {
                try {
                    const data = await request('transfer_partners',{partner});
                    if (field('partner').value.trim() === partner) {
                        data.items.forEach(item => options.append(new Option(item.name,item.code)));
                    }
                } catch { /* The manager can still type the exact partner code. */ }
            },350);
        });
    }

    function invoices(items) {
        rows.replaceChildren();
        rows.closest('table').hidden = !items.length;
        items.forEach(item => {
            const row = rows.insertRow();
            const label = document.createElement('label'), box = document.createElement('input');
            box.type = 'checkbox';
            box.value = item.id;
            box.dataset.amount = item.amount;
            label.append(box,' '+item.number);
            row.insertCell().append(label);
            for (const value of [item.date,item.warehouse,item.amount,item.operation,item.source_info,item.additional_info]) {
                row.insertCell().textContent = value || '—';
            }
        });
        totals();
    }

    function preview(plan) {
        const lines = [
            plan.from + ' → ' + plan.to + ' · ' + plan.recipient.company,
            [plan.service === 'DoorsDoors' ? t.doors : t.branch,plan.pickup,plan.sender,plan.phone],
            [t.recipient,plan.recipient.city_label,plan.recipient.address,plan.recipient.name,plan.recipient.phone],
            [plan.document_type === 'ACCOUNT' ? t.account : t.expense,plan.numbers.join(', ')],
            [t.amount,plan.total,t.declared,plan.declared],
            [t.places,plan.boxes.length,t.weight,plan.weight],
            ...plan.boxes.map((box,i) => ['#'+(i+1),t.weight,box.weight,[box.length,box.width,box.height].join(' × ')+' cm']),
            [t.estimate,plan.estimate,t.sender,plan.payment === 'Cash' ? t.cash : t.noncash]
        ];
        const area = review.querySelector('div');
        area.replaceChildren();
        for (const line of lines) {
            const p = document.createElement('p');
            p.textContent = Array.isArray(line) ? line.join(' · ') : line;
            area.append(p);
        }
        review.hidden = false;
        agreed.disabled = !plan.enabled;
        if (!plan.enabled) { result.textContent = c.disabled; return; }
        token = plan.token;
        expiry = setTimeout(() => { invalidate(); result.textContent = c.expired; },300000);
    }

    panel.addEventListener('click',async e => {
        const button = e.target.closest('[data-office]');
        if (!button || busy) return;
        const command = button.dataset.office;
        if (command === 'transfer_route') return loadRoute(true);
        const status = command === 'import_drafts' ? find('#pnpm-import-result')
            : command === 'transfer_register' ? button.nextElementSibling : result;
        const data = {};
        if (command === 'transfer_create') {
            if (!agreed.checked || !token) return;
            data.agreed = '1';
            data.token = token;
            invalidate();
        } else if (command === 'transfer_register') {
            data.id = button.dataset.id;
        } else if (command !== 'import_drafts') {
            invalidate();
            const keys = command === 'transfer_invoices' ? ['origin','partner','document_type','date_from','date_to']
                : ['origin','destination','handover','payment','contact','address','partner','document_type','date_from','date_to'];
            for (const key of keys) {
                if (!field(key).reportValidity()) return;
                data[key] = field(key).value;
            }
            if (command === 'transfer_invoices') invoices([]);
            if (command === 'transfer_preview') {
                if (data.handover === 'branch') data.dispatch_ref = field('dispatch_ref').value;
                data.documents = selected().map(node => node.value);
                if (!data.documents.length) { result.textContent = t.empty; return; }
                for (const input of boxes.querySelectorAll('input')) if (!input.reportValidity()) return;
                data.boxes = [...boxes.children].map(box => Object.fromEntries([...box.querySelectorAll('input')].map(node => [node.name,node.value])));
            }
        }
        busy = true;
        button.disabled = true;
        if (fields) fields.disabled = true;
        status.textContent = c.busy;
        let reload = false;
        try {
            const out = await request(command,data);
            status.textContent = '';
            if (command === 'transfer_invoices') {
                invoices(out.items);
                if (!out.items.length) status.textContent = t.none;
            } else if (command === 'transfer_preview') {
                preview(out);
            } else {
                const url = new URL(location.href);
                url.searchParams.delete('ready_page');
                if (command === 'import_drafts') {
                    const message = [t.imported,t.added+' '+out.added,t.updated+' '+out.updated,t.skipped+' '+out.skipped].join(' · ');
                    url.hash = 'pnpm-office';
                    try { sessionStorage.setItem('pnpm-refresh',message); } catch { /* Still refresh the queue. */ }
                    status.textContent = message;
                } else {
                    url.hash = 'pnpm-transfer-' + (out.id || data.id);
                }
                reload = true;
                if (location.search === url.search) { window.history.replaceState(null,'',url); location.reload(); }
                else location.assign(url);
            }
        } catch (error) {
            status.textContent = (command === 'transfer_create' ? t.pending+' ' : '') + (error.message || c.failed);
        } finally {
            busy = false;
            if (!reload) {
                if (button !== create) button.disabled = false;
                if (fields) fields.disabled = false;
            }
        }
    });
    try {
        const message = sessionStorage.getItem('pnpm-refresh');
        if (message) find('#pnpm-import-result').textContent = message;
        sessionStorage.removeItem('pnpm-refresh');
    } catch { /* Session storage is optional. */ }
})();
