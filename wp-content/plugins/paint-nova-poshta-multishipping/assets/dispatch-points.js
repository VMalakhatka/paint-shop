(() => {
    'use strict';
    const config = window.pnpmDispatch;
    function mount(panel) {
        const group = panel.closest('fieldset');
        const origin = group.querySelector('[name=origin]');
        const handover = group.querySelector('[name=handover],.pnpm-handover');
        const location = () => origin ? origin.value : group.dataset.location;
        const find = selector => panel.querySelector(selector);
        const select = find('select'), input = find('input'), details = find('details');
        const status = find('[role=status]'), results = find('.pnpm-dispatch-results');
        const more = find('[data-dispatch=more]');
        let generation = 0, page = null;
        const choices = () => config.locations[location()] || [];
        function actions() {
            const item = choices().find(item => item.ref === select.value);
            const chosen = select.selectedOptions[0];
            find('.pnpm-dispatch-address').textContent = select.value ? chosen.text : '';
            find('[data-dispatch=remember]').hidden = !select.value || !!item;
            find('[data-dispatch=forget]').hidden = !item || item.primary;
        }
        function show() {
            panel.hidden = !location() || handover.value === 'doors';
            if (panel.hidden) details.open = false;
        }
        function populate(ref, label) {
            select.replaceChildren();
            const items = choices();
            if (!items.some(item=>item.primary)) select.add(new Option('—', ''));
            items.forEach(item=>select.add(new Option(item.label+(item.primary ? ' · '+config.primary : ''), item.ref)));
            if (ref) {
                if (!items.some(item=>item.ref===ref)) select.add(new Option(label || config.loading, ref));
                select.value = ref;
            }
            actions();
        }
        function resetSearch() {
            generation++;
            results.replaceChildren();
            more.hidden = true;
            status.textContent = '';
        }
        async function request(command, query, number = 1) {
            const id = location(), version = ++generation;
            status.textContent = config.loading;
            try {
                const body = new URLSearchParams({action:'pnpm_dispatch_points',nonce:config.nonce,
                    command,query,location:id,page:number});
                const response = await fetch(config.url, {method:'POST',body,credentials:'same-origin'});
                const json = await response.json();
                if (version !== generation || location() !== id) return;
                if (!response.ok || !json.success) throw new Error();
                status.textContent = '';
                const data = json.data;
                if (command === 'lookup') {
                    populate(data.ref, data.label);
                } else if (command === 'search') {
                    for (const item of data.items) {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'button-link';
                        button.textContent = item.label;
                        button.onclick = () => {
                            populate(item.ref, item.label);
                            select.dispatchEvent(new Event('change', {bubbles:true}));
                            select.focus();
                        };
                        results.append(button);
                    }
                    page = data.nextPage;
                    more.hidden = !page;
                    if (!results.childElementCount) status.textContent = config.none;
                } else {
                    config.locations[id] = data.items;
                    document.querySelectorAll('.pnpm-dispatch').forEach(node => node.refreshChoices?.(id));
                    status.textContent = config.updated;
                }
            } catch {
                if (version !== generation) return;
                if (command === 'lookup') populate(query, config.failed);
                status.textContent = config.failed;
            }
        }
        panel.refreshChoices = id => {
            if (id === location()) populate(select.value, select.selectedOptions[0]?.text);
        };
        panel.restore = (ref = '', label = '') => {
            resetSearch();
            details.open = false;
            input.value = '';
            populate(ref, label);
            show();
            if (ref && !label && location() && !choices().some(item=>item.ref === ref)) request('lookup',ref);
        };
        select.addEventListener('change', () => {
            resetSearch();
            details.open = false;
            actions();
        });
        origin?.addEventListener('change', () => panel.restore());
        handover.addEventListener('change', show);
        input.addEventListener('input', resetSearch);
        input.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                find('[data-dispatch=search]').click();
            }
        });
        panel.addEventListener('click', event => {
            const command = event.target.dataset.dispatch;
            if (!command) return;
            if (command === 'search' || command === 'more') {
                const query = input.value.trim().replace(/^№\s*/, '');
                if (command === 'search') resetSearch();
                if (!query) { input.focus(); return; }
                request('search', query, command === 'more' ? page : 1);
            } else request(command, select.value);
        });
        panel.restore(panel.dataset.ref, panel.dataset.label);
    }
    document.querySelectorAll('.pnpm-dispatch').forEach(mount);
})();
