(function () {
    'use strict';
    const form = document.getElementById('lps-investment-form');
    if (!form) return;
    const tree = form.querySelector('#lps-investment-tree');
    const field = form.elements.branches;
    const editor = window.LPS_CONDITIONS(form, 'lps-investment', {}, tree);
    if (tree.dataset.title) tree.querySelector('h2').textContent = tree.dataset.title;
    editor.refresh({features: {groupHierarchy: {supported: true, version: 1, paths: JSON.parse(tree.dataset.paths)}}});
    editor.apply({groupBranches: JSON.parse(field.value)}, {});
    function sync() {
        field.value = JSON.stringify(editor.read('product').groupBranches || []);
    }
    tree.addEventListener('change', sync);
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
