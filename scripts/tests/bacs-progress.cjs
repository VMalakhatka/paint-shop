/** Offline PHP templates with the built MO files. Set WP_ROOT, NODE_PATH and optionally CHROME_BIN. */
const assert = require('node:assert/strict');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '../..');
const output = process.env.BACS_PREVIEW_DIR;
(async () => {
    const browser = await chromium.launch({ headless:true, executablePath:process.env.CHROME_BIN || undefined });
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', err => errors.push(err.message));
        await page.route(/^https?:/, route => { errors.push('Unexpected request'); return route.abort(); });
        for (const locale of ['uk','ru_RU']) {
            const map = execFileSync('python3',['-c',[
                'import gettext,json,sys,pathlib',
                'mapping={}',
                'for name in ["pc-folio-order-link", "pc-folio-customer-balance"]:',
                '    with open(pathlib.Path("wp-content/mu-plugins/languages")/(name+"-"+sys.argv[1]+".mo"),"rb") as f:',
                '        mapping.update({k:v for k,v in gettext.GNUTranslations(f)._catalog.items() if isinstance(k,str)})',
                'print(json.dumps(mapping))'
            ].join('\n'),locale],{cwd:root});
            for (const mode of ['orders','pay','part','approval','legacy','refund','processing']) {
                const html = execFileSync('php',[path.join(__dirname,'bacs-progress.php'),'--render',mode],{input:map,cwd:root});
                await page.setContent(html.toString());
                const step = page.locator('.pc-bank-step');
                assert.equal(await step.count(),1,mode);
                assert.equal(await step.locator('[aria-current=step]').count(),mode==='part'?0:1,mode);
                assert.equal(await page.locator('[data-payment-qr] svg').count(),mode==='pay'?1:0,mode);
                assert.equal(await step.locator('a').count(),['approval','orders','part'].includes(mode)?1:0,mode);
                if (mode==='orders') {
                    assert.equal(await step.locator('a').textContent(),locale==='uk'?'Продовжити оплату':'Продолжить оплату');
                    assert.match(await step.locator('a').getAttribute('href'),/view-order\/2#pc-bank-transfer$/);
                }
                if (mode==='approval') assert.equal(await step.locator('a').getAttribute('href'),'/confirm/');
                if (mode==='part') assert.match(await step.locator('a').getAttribute('href'),/view-order\/2$/);
                assert.doesNotMatch(await step.innerText(),/Bank transfer|Fulfilment|Order received|Payment needs checking/);
                for (const width of [320,390,1366]) {
                    await page.setViewportSize({width,height:900});
                    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false,locale+' '+mode+' '+width);
                    if (await step.locator('a').count()) assert.ok((await step.locator('a').boundingBox()).height>=44);
                    if (output && locale==='uk' && width===390) await step.screenshot({path:path.join(output,mode+'.png')});
                }
            }
        }
        assert.deepEqual(errors,[]);
        console.log('PASS 42 offline views across 2 languages, 7 scenarios and 3 viewport widths');
    } finally { await browser.close(); }
})().catch(err=>{console.error(err); process.exitCode=1;});
