(function () {
    'use strict';
    const form = document.getElementById('lps-investment-form');
    if (!form) return;
    const tree = form.querySelector('#lps-investment-tree');
    const field = form.elements.branches;
    const scope = form.elements.catalogueScope;
    const editor = window.LPS_CONDITIONS(form, 'lps-investment', {}, tree, restore => {
        if (!scope) return;
        scope.value = restore ? 'scenario' : 'custom';
        form.querySelector('#lps-investment-saved-groups').hidden = !restore;
        form.querySelector('#lps-investment-custom-groups').hidden = restore;
    });
    form.querySelector('#lps-investment-restore')?.addEventListener('click', () => editor.restoreGroups());
    editor.refresh({features: {groupHierarchy: {supported: true, version: 1, paths: JSON.parse(tree.dataset.paths)}}});
    editor.apply({groupBranches: JSON.parse(field.value)}, {});
    function sync() {
        field.value = JSON.stringify(editor.read('product').groupBranches || []);
    }
    // A search in the tree does not change the report until a branch is chosen.
    form.addEventListener('change', event => {
        if (event.target.matches('.lps-tree-search')) return;
        sync();
        const result = document.getElementById('lps-investment-result');
        if (result) result.hidden = true;
        form.querySelector('#lps-investment-changed').hidden = false;
    });
    (form.elements.supplierChoice || form.elements.supplier).addEventListener('change', () => form.requestSubmit());
    form.addEventListener('submit', () => {
        sync();
        // Long Unicode branch selections can exceed the server's request-line limit.
        if (new URLSearchParams(new FormData(form)).toString().length > 6500) {
            form.method = 'post';
            const url = new URL(form.action);
            url.searchParams.set('page', form.elements.page.value);
            url.searchParams.set('view', form.elements.view.value);
            form.action = url.href;
        }
    });
}());
