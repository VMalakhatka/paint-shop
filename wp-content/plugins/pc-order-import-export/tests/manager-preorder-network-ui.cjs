// Offline browser regression for the two panels on a manager's draft page.
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    try {
        const page = await browser.newPage();
        await page.route('**/*', route => route.abort());
        await page.setContent(`
            <main class="pcoe-manager">
                <div id="pcoe-manager-status"></div>
                <form data-pcoe-manager data-preview-form>
                    <input name="operation" value="preview"><input name="mode" value="non_accounting"><button>Preview</button>
                </form>
                <div data-preview-result hidden></div>
                <form data-pcoe-manager data-apply-form hidden>
                    <input name="operation" value="apply"><input name="token"><input name="mode">
                    <label data-confirmation-label></label><input type="checkbox" required name="confirmation"><button data-apply-button>Save</button>
                </form>
            </main>
            <section data-pc-folio-documents>
                <form data-pc-documents-form>
                    <input type="checkbox" checked name="types" value="ACCOUNT"><input type="checkbox" name="preorders_only">
                    <input name="date_from"><input name="date_to"><input name="limit" value="50"><button type="submit">Load</button>
                </form>
                <div data-pc-documents-status></div><div data-pc-documents-warning></div>
                <table data-pc-documents-table-wrap><tbody data-pc-documents-rows></tbody></table>
                <nav data-pc-documents-pagination><button data-pc-documents-prev></button><span data-pc-documents-page></span><button data-pc-documents-next></button></nav>
                <div data-pc-document-detail><span data-pc-document-detail-title></span><button data-pc-document-close></button><div data-pc-document-detail-content></div></div>
            </section>`);
        await page.evaluate(() => {
            window.pcoeManager = { url: '/manager', previewOffline: 'Repeat the preview', saveUnconfirmed: 'Check linked documents', error: 'Request failed' };
            window.pcFolioDocuments = { ajaxUrl: '/documents', managerCustomerId: 42,
                labels: { types: {ACCOUNT: 'Account'}, fields: {documentNumber: 'Number'}, offline: 'Load documents again', empty: 'No documents' } };
            window.mode = 'offline';
            window.writes = 0;
            window.fetch = async (url, options) => {
                const success = data => ({ok: true, json: async () => ({ success: true, data })});
                if (url === '/documents') {
                    if (new URLSearchParams(options.body).has('preorders_only')) {
                        if (window.mode === 'offline') throw new TypeError('Failed to fetch');
                        return success({result: {documents: []}});
                    }
                    return success({result: {documents: [{documentNumber: 'prior-account', documentType: 'ACCOUNT'}]}});
                }
                if (options.body.get('operation') === 'apply') {
                    window.writes++;
                    throw new TypeError('Failed to fetch');
                }
                if (window.mode === 'offline') throw new TypeError('Failed to fetch');
                if (window.mode === 'rejected') return {ok: false, json: async () => ({success: false, data: {message: 'Specific Folio reason'}})};
                return success({preview_html: 'Preview only', can_apply: true, mode: 'non_accounting',
                    token: 'test', confirmation_label: 'Confirm', apply_label: 'Save'});
            };
        });
        await page.addScriptTag({path: path.join(__dirname, '../assets/manager.js')});
        await page.addScriptTag({path: path.join(__dirname, '../../../mu-plugins/pc-folio-customer-balance/assets/customer-documents.js')});

        await page.getByText('prior-account').waitFor();
        await page.locator('[name=preorders_only]').check();
        await page.getByRole('button', {name: 'Load'}).click();
        await page.getByText('Load documents again').waitFor();
        assert(await page.locator('[data-pc-documents-table-wrap]').isHidden());
        assert.equal(await page.locator('[data-pc-documents-rows] tr').count(), 0);
        await page.getByRole('button', {name: 'Preview'}).click();
        await page.getByText('Repeat the preview').waitFor();
        assert(await page.locator('[data-apply-form]').isHidden());
        assert.equal(await page.evaluate(() => window.writes), 0);
        await page.evaluate(() => window.mode = 'rejected');
        await page.getByRole('button', {name: 'Preview'}).click();
        await page.getByText('Specific Folio reason').waitFor();
        await page.evaluate(() => window.mode = 'online');
        await page.getByRole('button', {name: 'Load'}).click();
        await page.getByText('No documents').waitFor();
        await page.getByRole('button', {name: 'Preview'}).click();
        await page.locator('[name=confirmation]').check();
        await page.getByRole('button', {name: 'Save'}).click();
        await page.getByText('Check linked documents').waitFor();
        assert(await page.locator('[data-apply-form]').isHidden());
        assert.equal(await page.locator('[name=token]').inputValue(), '');
        assert.equal(await page.evaluate(() => window.writes), 1);
        console.log('PASS: offline preview, server rejection, stale results, recovery and lost save response');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
