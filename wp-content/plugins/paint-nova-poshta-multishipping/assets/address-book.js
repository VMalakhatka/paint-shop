(function ($, t) {
    'use strict';
    function el(tag, text, cls) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (cls) node.className = cls;
        return node;
    }
    function button(label, fn) {
        const node = el('button', label, 'button');
        node.type = 'button';
        node.addEventListener('click', fn);
        return node;
    }
    const option = (value, label) => new Option(label, value);
    const fullName = row => [row.first, row.last].filter(Boolean).join(' ');
    const destination = row => [row.city_label, row.point_label || row.address].filter(Boolean).join(', ');
    const val = selector => document.querySelector(selector)?.value || '';

    // The editor is outside checkout / manager forms. Saving an address never submits an order.
    function edit(entry, preferred, commit) {
        const dialog = el('dialog', '', 'pnpm-book-editor');
        const form = el('form');
        dialog.append(form);
        document.body.append(dialog);
        form.append(el('h3', entry.id ? t.edit : t.add));
        const grid = el('div', '', 'pnpm-book-grid');
        form.append(grid);
        function field(key, label, max, type = 'text') {
            const wrap = el('label', label);
            const input = el(type === 'select' ? 'select' : 'input');
            input.name = key;
            if (type !== 'select') {
                input.type = type;
                input.autocomplete = 'off';
                input.maxLength = max;
                input.value = entry[key] || '';
            }
            input.required = key !== 'label';
            wrap.append(input);
            grid.append(wrap);
            return input;
        }
        field('label', t.label, 80);
        field('phone', t.phone, 40, 'tel');
        field('last', t.last, 36);
        field('first', t.first, 36);
        const city = field('city_label', t.city, 300);
        const kind = field('delivery_type', t.kind, 20, 'select');
        ['branch', 'parcel_locker', 'address'].forEach(key => kind.add(option(key, t[key])));
        kind.value = entry.delivery_type || 'branch';
        const point = field('point_label', t.point, 250);
        const street = field('address', t.street, 300);
        const check = el('input');
        check.type = 'checkbox';
        check.checked = preferred;
        const useDefault = el('label', '', 'pnpm-book-check');
        useDefault.append(check, document.createTextNode(t.defaultCheck));
        const feedback = el('p', '', 'pnpm-book-status');
        feedback.setAttribute('role', 'status');
        const actions = el('div', '', 'pnpm-book-actions');
        const save = el('button', t.save, 'button button-primary');
        save.type = 'submit';
        actions.append(save, button(t.cancel, () => dialog.close()));
        form.append(useDefault, feedback, actions);

        let cityRef = entry.city_ref || '', pointRef = entry.point_ref || '', busy = false;
        let timer, request, sequence = 0;
        const results = el('div', '', 'pnpm-book-results');
        results.setAttribute('aria-live', 'polite');
        function cancel() {
            sequence++;
            clearTimeout(timer);
            if (request) request.abort();
            results.remove();
            results.replaceChildren();
        }
        function visibility() {
            const courier = kind.value === 'address';
            point.parentElement.hidden = courier;
            street.parentElement.hidden = !courier;
            point.disabled = courier || !cityRef;
            street.disabled = !courier;
        }
        function search(input, page = 1) {
            cancel();
            const cities = input === city;
            const query = input.value.trim();
            if (cities ? query.length < 2 : !cityRef || kind.value === 'address') return;
            const seq = sequence;
            input.parentElement.after(results);
            results.textContent = t.loading;
            timer = setTimeout(() => {
                const args = {action: cities ? 'pnpm_search_recipient_cities' : 'pnpm_search_recipient_points',
                    nonce:t.directory, query, cityRef, kind:kind.value, page};
                request = $.get(t.url, args).done(response => {
                    if (sequence !== seq) return;
                    results.replaceChildren();
                    const data = response?.data;
                    if (!response?.success || !Array.isArray(data?.items)) {
                        results.textContent = t.unavailable;
                        return;
                    }
                    data.items.forEach(row => {
                        const item = button(row.label, () => {
                            cancel();
                            input.value = row.label;
                            if (cities) {
                                cityRef = row.ref;
                                pointRef = point.value = '';
                                visibility();
                                if (kind.value !== 'address') point.focus();
                            } else pointRef = row.ref;
                        });
                        item.disabled = !cities && !row.selectable;
                        results.append(item);
                    });
                    if (!data.items.length) results.textContent = t.noResults;
                    if (!cities && data.nextPage) results.append(button(t.more, () => search(input, data.nextPage)));
                }).fail(() => { if (sequence === seq) results.textContent = t.unavailable; });
            }, 280);
        }
        city.placeholder = point.placeholder = t.search;
        city.addEventListener('input', () => {
            cityRef = pointRef = point.value = '';
            visibility();
            search(city);
        });
        point.addEventListener('input', () => { pointRef = ''; search(point); });
        point.addEventListener('focus', () => { if (!pointRef) search(point); });
        kind.addEventListener('change', () => {
            cancel();
            pointRef = point.value = '';
            visibility();
        });
        visibility();
        dialog.addEventListener('close', () => { cancel(); dialog.remove(); });
        dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (busy) return;
            if (!cityRef || (kind.value !== 'address' && !pointRef)) {
                feedback.textContent = t.choose;
                return;
            }
            const values = Object.fromEntries(new FormData(form));
            delete values.city_label;
            delete values.point_label;
            cancel();
            busy = true;
            const active = [...form.elements].filter(input => !input.disabled);
            active.forEach(input => input.disabled = true);
            feedback.textContent = t.busy;
            try {
                await commit({...values, id:entry.id || '', op:'save', preferred:check.checked ? '1' : '0',
                    city_ref:cityRef, point_ref:pointRef});
                dialog.close();
            } catch (error) {
                feedback.textContent = error.message;
            } finally {
                active.forEach(input => input.disabled = false);
                busy = false;
            }
        });
        dialog.showModal();
    }

    function mount(root) {
        if (root.dataset.mounted) return;
        const config = JSON.parse(root.dataset.pnpmBook);
        root.dataset.mounted = '1';
        const {owner, manager, mode, original} = config;
        let book = config.book, busy = false;
        const checkout = mode === 'checkout', approval = mode === 'approval', shipment = mode === 'shipment';
        const hasDestination = !!original.city_ref;
        const form = root.closest('form');
        const title = el('label', t.title, 'pnpm-book-title');
        if (manager && mode !== 'folio') title.dataset.pcoeHelp = 'np-preparation';
        const picker = el('select');
        title.append(picker);
        const summary = el('div', '', 'pnpm-book-summary');
        const actions = el('div', '', 'pnpm-book-actions');
        const status = el('div', '', 'pnpm-book-status');
        status.setAttribute('role','status');
        root.append(title, summary, actions, status);
        if (manager) root.append(el('small', t.managerNote));
        const fields = [];
        if (mode === 'draft') {
            document.querySelectorAll('form[data-pcoe-manager]').forEach(f => {
                if (['new','import'].includes(f.elements.operation?.value)) fields.push(f);
            });
        } else if (mode === 'quick' || checkout) fields.push(root);
        function publish(id) {
            fields.forEach(node => {
                for (const [name,value] of Object.entries({pnpm_book_id:id, pnpm_book_revision:book.revision})) {
                    let input = node.querySelector('input[name="'+name+'"]');
                    if (!input) {
                        input = el('input');
                        input.type = 'hidden';
                        input.name = name;
                        node.append(input);
                    }
                    input.value = value;
                }
            });
        }
        function current() {
            if (mode === 'folio') {
                const field = name => val('#pnpm-account-fields [name="'+name+'"]');
                const label = name => document.querySelector('#pnpm-account-fields [name="'+name+'"]')?.selectedOptions?.[0]?.text || '';
                const branch = field('delivery') === 'branch';
                return {first:field('FirstName'), last:field('LastName'), phone:field('phone'),
                    city_ref:field('city'), city_label:field('city') ? label('city') : '', delivery_type:field('delivery'),
                    point_ref:branch ? field('point') : '', point_label:branch && field('point') ? label('point') : '',
                    address:branch ? '' : [field('point') ? label('point') : field('point_query'),field('house'),field('flat')].filter(Boolean).join(', ')};
            }
            const prefix = $('#ship-to-different-address-checkbox').is(':checked') ? '#shipping_' : '#billing_';
            const row = {phone:checkout ? val(prefix+'phone') : (form?.elements.phone?.value || ''),
                address:checkout ? val(prefix+'address_1') : val('#pnpm_address')};
            if (checkout) {
                row.first = val(prefix+'first_name');
                row.last = val(prefix+'last_name');
            }
            if (checkout || approval || shipment) {
                ['city_label','city_ref','delivery_type','point_label','point_ref'].forEach(key => row[key] = val('#pnpm_'+key));
                if (row.delivery_type !== 'address') row.address = '';
            }
            return row;
        }
        function show(id, apply = false) {
            const row = book.entries[id];
            publish(row ? id : '');
            picker.value = row ? id : '';
            summary.replaceChildren();
            actions.replaceChildren();
            if (row) {
                summary.append(el('strong', fullName(row)+' · +'+row.phone), el('div', destination(row)));
                if (checkout) summary.append(el('small', t.review));
                if (shipment && row.delivery_type === 'address') summary.append(el('strong', t.doorHint));
                if (mode === 'folio') {
                    if (row.delivery_type === 'parcel_locker') summary.append(el('strong', t.lockerHint));
                    else actions.append(button(t.use, () => {
                        root.dispatchEvent(new CustomEvent('pnpm_book_use', {bubbles:true, detail:{owner,row,hint:t.streetHint}}));
                    }));
                }
            } else if (mode === 'quick' && hasDestination) {
                summary.append(el('strong', [original.name,original.phone].filter(Boolean).join(' · ')), el('div', destination(original)));
            }
            if (checkout) root.closest('#pnpm-checkout-fields').classList.toggle('pnpm-book-picked', !!row);
            const add = button(t.add, () => edit(current(), !Object.keys(book.entries).length, commit));
            actions.append(add);
            if (row) {
                actions.append(button(t.edit, () => edit({...row, id}, book.preferred === id, commit)));
                actions.append(button(book.preferred === id ? t.clear : t.prefer, () => change('prefer', id)));
                actions.append(button(t.remove, () => { if (window.confirm(t.warning)) change('remove', id); }));
            }
            if (!apply) return;
            status.textContent = '';
            if (mode === 'quick') root.dispatchEvent(new Event('input',{bubbles:true}));
            if (shipment || approval) {
                const source = row || (shipment ? original : {});
                form.elements[shipment ? 'name' : 'recipient'].value = row ? fullName(row) : source.name || '';
                form.elements.phone.value = source.phone || '';
                if (approval) {
                    const previous = form.querySelector('[data-saved-contact]');
                    if (previous) previous.value = '';
                    form.elements.destination.value = destination(source);
                    form.elements.consent.checked = false;
                } else form.elements.agreed.checked = false;
            }
            if (checkout || approval || shipment) {
                $(document.body).trigger('pnpm_apply_address', [row || (shipment ? original : {})]);
            }
        }
        function draw(id, apply) {
            picker.replaceChildren();
            const ids = Object.keys(book.entries);
            const placeholder = !ids.length ? t.empty : (shipment || mode === 'quick') ? t.keep :
                (checkout || approval) ? t.manual : t.none;
            picker.add(option('', placeholder));
            for (const key of ids) {
                const row = book.entries[key];
                picker.add(option(key, [book.preferred === key ? '★ '+t.main : '', row.label, destination(row),
                    fullName(row)].filter(Boolean).join(' · ')));
            }
            picker.disabled = !ids.length;
            show(id, apply);
        }
        async function commit(input) {
            if (busy) return;
            busy = true;
            root.setAttribute('aria-busy','true');
            status.textContent = t.busy;
            const enabled = Array.from(root.querySelectorAll('select:enabled,button:enabled'));
            enabled.forEach(control => control.disabled = true);
            try {
                const response = await $.ajax({url:t.url, type:'POST', dataType:'json', timeout:45000,
                    data:{...input, action:'pnpm_address_book', owner, manager:manager ? '1':'0',
                        nonce:config.nonce, revision:book.revision}});
                if (!response?.success || !response.data?.book) throw new Error(t.failed);
                book = response.data.book;
                draw(response.data.id, input.op !== 'prefer');
                status.textContent = t.changed;
            } catch (error) {
                status.textContent = error.responseJSON?.data?.message || t.failed;
                throw new Error(status.textContent);
            } finally {
                enabled.forEach(control => { if (control.isConnected) control.disabled = false; });
                picker.disabled = !Object.keys(book.entries).length;
                root.removeAttribute('aria-busy');
                busy = false;
            }
        }
        function change(op,id) { commit({op,id}).catch(() => {}); }
        picker.addEventListener('change', () => show(picker.value,true));
        let id = book.preferred;
        if (mode === 'quick' && hasDestination) id = '';
        if (shipment || approval) id = '';
        if (checkout) {
            const resume = config.resume;
            if (resume?.owner === owner && resume.revision === book.revision) id = resume.id;
            else if (hasDestination) id = '';
        }
        draw(id, !!id);
        if (checkout && config.resume?.owner === owner && config.resume.id && config.resume.revision !== book.revision) {
            show('', true);
            status.textContent = t.stale;
        }
        if (shipment || approval) {
            if (shipment) {
                $(document.body).on('pnpm_preparation_saved', () => {
                    Object.assign(original, current(), {name:form.elements.name.value});
                });
            }
            const recipient = shipment ? 'name' : 'recipient';
            $(form).on('input change', '[name='+recipient+'],[name=phone],[name^=pnpm_]', () => show(''));
            $(form).on('pcoe_contact_changed', () => show(''));
            if (approval && hasDestination && !form.elements.delivery.value) {
                const methods = Array.from(form.elements.delivery.options).filter(item => item.value.startsWith('pnpm_nova_poshta:'));
                if (methods.length === 1) $(form.elements.delivery).val(methods[0].value).trigger('change');
            }
            if (approval && !hasDestination && book.preferred) {
                const delivery = form.elements.delivery;
                const choose = () => {
                    if (delivery.value.startsWith('pnpm_nova_poshta:') && !val('#pnpm_city_ref')) {
                        show(book.preferred, true);
                        delivery.removeEventListener('change', choose);
                    }
                };
                delivery.addEventListener('change', choose);
                choose();
            }
        }
        if (checkout) {
            $('#ship-to-different-address-checkbox').on('change', () => {
                if (picker.value) show('',true);
            });
            $('#shipping_first_name,#shipping_last_name,#shipping_phone,#shipping_address_1,#shipping_address_2').on('input', () => {
                if (picker.value && $('#ship-to-different-address-checkbox').is(':checked')) show('',true);
            });
        }
    }
    document.addEventListener('pnpm_book_mount', event => mount(event.target));
    $(function () { document.querySelectorAll('[data-pnpm-book]').forEach(mount); });
})(jQuery, pnpmBook);
