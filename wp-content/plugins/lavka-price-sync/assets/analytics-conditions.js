(function () {
    'use strict';
    const text = window.LPS_CONDITIONS_I18N || {};
    const t = key => text[key] || key;
    const copy = value => JSON.parse(JSON.stringify(value));
    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
    // The v4 screens expose a subset of the fields accepted by the backend.
    const productFields = [
        'groups', 'groupLevel1', 'groupLevel2', 'groupLevel3', 'groupLevel4',
        'groupLevel5', 'groupLevel6', 'departments', 'productTypes', 'units',
        'currentSuppliers', 'supplierStates'
    ];
    const movementFields = [
        'operationKinds', 'movementClasses', 'demandModes', 'documentTypes',
        'stockDirections', 'paymentTerms', 'customerSegments', 'counterparties', 'organizationTypes'
    ];
    function createEditor(root, prefix, labels, {treeMount, onReplaceGroups, fields}) {
        const as = prefix === 'lps-as', selectionAttr = as ? 'data-lps-as-selection' : 'data-lps-selection';
        const sectionAttr = as ? 'data-lps-as-section' : 'data-lps-section';
        const grid = root.querySelector('#' + prefix + '-product-filter-grid');
        const box = document.createElement('section'); box.className = 'lps-conditions'; box.id = prefix + '-selected-conditions';
        box.innerHTML = '<div class="lps-condition-tools"><h2>' + esc(t('title')) + '</h2>' +
            '<button type="button" class="button" data-clear-groups>' + esc(t('resetGroups')) + '</button></div><p>' + esc(t('rule')) + '</p>' +
            '<div class="lps-value-warning" role="alert"></div><div class="lps-condition-set" aria-live="polite"></div>' +
            '<h3>' + esc(t('tree')) + '</h3><p>' + esc(t('groupHelp')) + '</p><p class="lps-tree-warning" role="alert"></p><label>' + esc(t('search')) +
            '<input type="search" class="lps-tree-search"></label><div class="lps-group-tree"></div>';
        if (treeMount) treeMount.append(box);
        else grid.closest('details').before(box);
        const warning = box.querySelector('.lps-tree-warning');
        const valueWarning = box.querySelector('.lps-value-warning');
        const maxValues = Number(text.maxValues) || 500;
        const distinct = values => [...new Set(values.map(value => String(value).trim()).filter(Boolean))];
        const limitMessage = (key, count) => (labels[key] || key) + ' (' + count + ') · ' + t('valueLimit');
        let filters = {product:{}, movement:{}}, paths = [], supported = false;
        const editing = new Set();
        const cards = () => [...root.querySelectorAll('[' + selectionAttr + ']')];
        const nameOf = card => card.getAttribute(selectionAttr);
        const sectionOf = card => card.getAttribute(sectionAttr);
        const control = (card, name) => card.querySelector('.' + prefix + '-' + name);
        const changed = () => box.dispatchEvent(new Event('change', {bubbles:true}));

        function dictionaryCard(name, section, capabilities) {
            const capability = capabilities?.filters?.[name];
            if (!capability?.supported) return '';
            const key = name === 'groups' ? 'productGroups' : name;
            const items = capabilities.dictionaries?.[key] || [];
            const options = items.map(item => {
                const value = item.code ?? item.value ?? item.id;
                if (value == null) return '';
                const count = item.count == null ? '' : ' (' + fields.formatCount(item.count) + ')';
                return '<option value="' + esc(value) + '">' + esc((item.name || item.label || value) + count) + '</option>';
            }).join('');
            const modes = Array.isArray(capability.modes) && capability.modes.length
                ? capability.modes : ['ANY', 'INCLUDE', 'EXCLUDE'];
            const choices = modes.map(mode => '<option value="' + esc(mode) + '">' +
                esc(fields.modes[mode] || mode) + '</option>').join('');
            return '<div class="' + prefix + '-selection" ' + selectionAttr + '="' + name + '" ' + sectionAttr + '="' + section + '">' +
                '<label><span>' + esc(labels[name] || name) + '</span><select class="' + prefix + '-values" multiple size="6">' +
                options + '</select></label><select class="' + prefix + '-mode">' + choices + '</select></div>';
        }

        function renderFields(capabilities) {
            // SKU and GTIN are persistent PHP controls. Rebuild only the dictionaries.
            grid.querySelectorAll('.' + prefix + '-selection:not(.' + prefix + '-text-selection)').forEach(card => card.remove());
            grid.querySelectorAll('.' + prefix + '-text-selection').forEach(card => {
                card.hidden = !capabilities?.filters?.[nameOf(card)]?.supported;
            });
            const products = fields.supplierFirst
                ? ['currentSuppliers', ...productFields.filter(key => key !== 'currentSuppliers')]
                : productFields;
            grid.insertAdjacentHTML('beforeend', products.map(key => dictionaryCard(key, 'product', capabilities)).join(''));
            const movements = root.querySelector('#' + prefix + '-movement-filter-grid');
            movements.innerHTML = movementFields.map(key => dictionaryCard(key, 'movement', capabilities)).join('');
        }

        function syncMode(card) {
            const mode = control(card, 'mode');
            const input = control(card, 'values') || card.querySelector('textarea');
            if (input) input.disabled = !mode || mode.value === 'ANY';
        }

        function writeCard(card, selection) {
            const mode = control(card, 'mode');
            if (mode) mode.value = ['INCLUDE', 'EXCLUDE'].includes(selection?.mode) ? selection.mode : 'ANY';
            const values = new Set(Array.isArray(selection?.values) ? selection.values.map(String) : []);
            const select = control(card, 'values');
            const area = card.querySelector('textarea');
            if (select && !values.size) {
                select.selectedIndex = -1;
            } else if (select) {
                const missing = new Set(values);
                for (const option of select.options) {
                    const selected = values.has(option.value);
                    if (option.selected !== selected) option.selected = selected;
                    missing.delete(option.value);
                }
                for (const value of missing) {
                    const caption = fields ? value + ' · ' + fields.unavailable : value;
                    const option = new Option(caption, value, false, true);
                    option.dataset.unavailable = 'true';
                    select.add(option);
                }
            }
            if (area) area.value = [...values].join('\n');
            syncMode(card);
        }
        function selectionError() {
            for (const section of Object.values(filters)) {
                for (const [key, selection] of Object.entries(section)) {
                    if (Array.isArray(selection?.values) && selection.values.length > maxValues) {
                        return limitMessage(key, selection.values.length);
                    }
                }
            }
            return '';
        }
        function readCard(card) {
            const node = control(card, 'values'), area = card.querySelector('textarea');
            const values = node ? [...node.selectedOptions].map(o => o.value) : (area?.value || '').split(/[\r\n;,|]+/);
            return {mode:control(card,'mode')?.value || 'ANY', values:distinct(values)};
        }
        function editCard(section, key) {
            const card = cards().find(c=>sectionOf(c)===section && nameOf(c)===key);
            if (!card) return;
            editing.add(section + ':' + key);
            card.hidden = false;
            card.closest('details').open = true;
            writeCard(card, filters[section][key]);
            card.scrollIntoView({block:'center'});
            (control(card, 'values') || card.querySelector('textarea') || control(card, 'mode'))?.focus();
        }
        function summary() {
            if (supported) warning.textContent = '';
            valueWarning.textContent = selectionError();
            const set = box.querySelector('.lps-condition-set'); set.replaceChildren();
            function row(caption, mode, remove, edit, toggle) {
                const node = document.createElement('div'); node.className='lps-condition ' + mode.toLowerCase();
                node.innerHTML='<span><strong>' + esc(t(mode==='EXCLUDE'?'excluded':'included')) + '</strong> ' + esc(caption) + '</span>';
                const addButton=(label, fn)=>{const b=document.createElement('button');b.type='button';b.className='button';b.textContent=label;b.addEventListener('click',fn);node.append(b);};
                if (edit) addButton(t('edit'),edit);
                if (toggle) addButton(t('toggle'),toggle);
                addButton(t('remove'),remove);set.append(node);
            }
            for (const section of ['product','movement']) Object.entries(filters[section]).forEach(([key, selection])=>{
                if (key==='search' || key==='groupBranches') return;
                (selection.values || []).forEach(value=>row((labels[key] || key)+': '+value,selection.mode,()=>{
                    selection.values=selection.values.filter(v=>v!==value);
                    if (!selection.values.length) delete filters[section][key];summary();changed();
                },()=>editCard(section,key)));
            });
            (filters.product.groupBranches || []).forEach((branch,index)=>row(branch.path.map(x=>x || t('blank')).join(' → '),branch.mode,
                ()=>{filters.product.groupBranches.splice(index,1);summary();changed();},null,
                ()=>{branch.mode=branch.mode==='INCLUDE'?'EXCLUDE':'INCLUDE';summary();changed();}));
            if (!set.children.length) set.textContent=t(treeMount ? 'noExtraBranches' : 'empty');
        }
        const isGroup = key => /^(groups|groupLevel[1-6]|groupBranches)$/.test(key);
        function replaceGroups(path, restoreScenario = false) {
            // Legacy group codes and the newer path rules both restrict the result.
            Object.keys(filters.product).filter(isGroup).forEach(key => {
                delete filters.product[key];
                editing.delete('product:' + key);
            });
            cards().filter(card => sectionOf(card) === 'product' && isGroup(nameOf(card))).forEach(card => {
                card.hidden = true;
                card.querySelector('.lps-value-warning')?.replaceChildren();
                writeCard(card, null);
            });
            if (path) filters.product.groupBranches = [{mode:'INCLUDE', path:[...path]}];
            if (!path) {
                box.querySelector('.lps-tree-search').value = '';
                tree();
            }
            if (onReplaceGroups) onReplaceGroups(restoreScenario);
            summary();
            changed();
        }
        box.querySelector('[data-clear-groups]').addEventListener('click', () => replaceGroups(null));
        function addBranch(path, mode) {
            if (!supported || !path.at(-1)) return;
            if (mode === 'ONLY') return replaceGroups(path);
            const branches = filters.product.groupBranches || (filters.product.groupBranches = []);
            const existing = branches.find(b => JSON.stringify(b.path) === JSON.stringify(path));
            if (existing) {
                existing.mode = mode;
            } else if (branches.length >= 100) {
                warning.textContent = t('branchLimit');
                warning.scrollIntoView({block:'nearest'});
                return;
            } else {
                branches.push({mode, path:[...path]});
            }
            summary();
            changed();
        }
        function tree() {
            const target=box.querySelector('.lps-group-tree'); target.replaceChildren();
            if (!supported) return;
            const search=box.querySelector('.lps-tree-search').value.trim().toLocaleLowerCase();
            const roots=new Map();
            paths.filter(path=>!search || path.join(' / ').toLocaleLowerCase().includes(search)).forEach(path=>{
                let nodes=roots;path.forEach((name,level)=>{if(!nodes.has(name))nodes.set(name,{path:path.slice(0,level+1),children:new Map()});nodes=nodes.get(name).children;});
            });
            function render(nodes,parent) {
                [...nodes.entries()].sort(([a],[b])=>a.localeCompare(b)).forEach(([name,item])=>{
                    const details=document.createElement('details'), head=document.createElement('summary');
                    const title=document.createElement('span');title.textContent=name || t('blank');head.append(title);
                    for(const mode of ['ONLY','INCLUDE','EXCLUDE']) {
                        const b=document.createElement('button');b.type='button';b.className='button';b.disabled=!name;
                        b.textContent=t(mode.toLowerCase());b.dataset.branchAction=mode;b.addEventListener('click',e=>{e.preventDefault();addBranch(item.path,mode);});head.append(b);
                    }
                    details.append(head);parent.append(details);
                    let loaded=false;
                    const children=()=>{if(loaded)return;loaded=true;const nested=document.createElement('div');nested.className='lps-tree-children';details.append(nested);render(item.children,nested);};
                    details.addEventListener('toggle',()=>{if(details.open)children();});
                    if(search){children();details.open=true;}
                });
            }
            render(roots,target);
        }
        function refresh(capabilities) {
            if (fields) renderFields(capabilities);
            const feature=capabilities?.features?.groupHierarchy;
            supported=feature?.supported===true && feature.version===1;
            paths=supported && Array.isArray(feature.paths)?feature.paths:[];
            if (!supported) warning.textContent = t('unavailable');
            box.querySelector('.lps-tree-search').disabled=!supported;
            cards().forEach(card=>{
                if (isGroup(nameOf(card))) card.hidden=true;
                if (card.hidden) card.querySelector('.lps-value-warning')?.replaceChildren();
                syncMode(card);
                if (card.querySelector('[data-add-condition]')) return;
                // A card holds a draft until Add confirms a different selection.
                card.addEventListener('input', event => event.stopPropagation());
                card.addEventListener('change', event => event.stopPropagation());
                const button=document.createElement('button');button.type='button';button.className='button';button.dataset.addCondition='true';button.textContent=t('add');
                const pending=document.createElement('small');pending.textContent=t('pending');
                const rejected = document.createElement('div');
                rejected.className = 'lps-value-warning';
                rejected.setAttribute('role', 'alert');
                control(card, 'mode')?.addEventListener('change', event => {
                    syncMode(card);
                    if (event.target.value === 'ANY') rejected.textContent = '';
                });
                button.addEventListener('click',()=>{
                    rejected.textContent = '';
                    const selection=readCard(card);if(selection.mode==='ANY' || !selection.values.length)return;
                    const section=sectionOf(card), key=nameOf(card), id=section+':'+key, previous=filters[section][key];
                    if (!editing.has(id) && previous?.mode === selection.mode) selection.values = distinct([...previous.values, ...selection.values]);
                    if (selection.values.length > maxValues) {
                        rejected.textContent = limitMessage(key, selection.values.length) + ' ' + t('valueRejected');
                        rejected.scrollIntoView({block:'nearest'});
                        return;
                    }
                    editing.delete(id);
                    if (previous?.mode === selection.mode && previous.values.length === selection.values.length) {
                        const values = new Set(previous.values);
                        if (selection.values.every(value => values.has(value))) return;
                    }
                    filters[section][key] = selection;
                    summary();
                    changed();
                });card.append(button,pending,rejected);
            });summary();tree();
        }
        function resetDrafts() {
            editing.clear();
            root.querySelectorAll('.lps-value-warning').forEach(node => { node.textContent = ''; });
        }
        function apply(product, movement) {
            resetDrafts();
            // PHP encodes empty maps as []. Named filters on arrays would disappear in JSON.
            filters = copy({product: {...product}, movement: {...movement}});
            // Both forms read product search from their own field, including an explicit clear.
            delete filters.product.search;
            for (const section of Object.values(filters)) {
                for (const selection of Object.values(section)) {
                    if (Array.isArray(selection?.values)) selection.values = distinct(selection.values);
                }
            }
            if (fields) cards().forEach(card => writeCard(card, filters[sectionOf(card)][nameOf(card)]));
            // Safely migrate a contiguous, single-value INCLUDE path; keep every other legacy condition intact.
            const keys=Object.keys(filters.product).filter(k=>/^groupLevel[1-6]$/.test(k)).sort();
            if(supported && !filters.product.groupBranches?.length && keys.length && keys.every((k,i)=>k==='groupLevel'+(i+1) && filters.product[k].mode==='INCLUDE' && filters.product[k].values.length===1)) {
                const path=keys.map(k=>filters.product[k].values[0]);
                if(paths.some(p=>path.every((v,i)=>p[i]===v))) {
                    keys.forEach(k=>delete filters.product[k]);filters.product.groupBranches=[{mode:'INCLUDE',path}];
                }
            }
            summary();
        }
        const searchField = box.querySelector('.lps-tree-search');
        // Searching only changes the visible nodes. The form receives changed() on selection.
        searchField.addEventListener('input', event => {
            event.stopPropagation();
            tree();
        });
        searchField.addEventListener('change', event => event.stopPropagation());
        searchField.addEventListener('keydown', event => {
            if (event.key === 'Enter') event.preventDefault();
        });
        return {refresh,apply,restoreGroups:()=>replaceGroups(null, true),read:section=>{
            // Validate both sections, including the report's unchanged-scenario path.
            const error = selectionError();
            if (error) {
                valueWarning.scrollIntoView({block:'nearest'});
                throw new Error(error);
            }
            const rejected = root.querySelector('[' + selectionAttr + '] .lps-value-warning:not(:empty)');
            if (rejected) {
                rejected.closest('details')?.setAttribute('open', '');
                rejected.scrollIntoView({block:'nearest'});
                throw new Error(rejected.textContent);
            }
            if(filters.product.groupBranches?.length && !supported) throw new Error(t('unavailable'));
            const result=copy(filters[section]); if(result.groupBranches && !result.groupBranches.length) delete result.groupBranches;return result;
        },clear:()=>apply({},{}),set:(section,key,value)=>{filters[section][key]=copy(value);summary();changed();}};
    }

    // Tree-only views and existing markup keep the original entry point.
    window.LPS_CONDITIONS = (root, prefix, labels, treeMount, onReplaceGroups) =>
        createEditor(root, prefix, labels, {treeMount, onReplaceGroups});
    window.LPS_CONDITIONS.withFields = (root, prefix, fields) =>
        createEditor(root, prefix, fields.labels || {}, {fields});
}());
