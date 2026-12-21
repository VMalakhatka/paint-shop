/* Offline guest header. Keep the previous inline SVG geometry at both breakpoints. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');
const asset = file => fs.readFileSync(path.join(root, 'assets', file), 'utf8');
const logo = asset('site-logo.svg');
const header = execFileSync('php', [path.join(__dirname, 'home-assets.php'), '--fixture'], {encoding:'utf8'});
const style = asset('site-header.css');
const oldHeader = header.replace(/<img [^>]+>/, () => logo);
const oldStyle = style.replace('.psu-site-header__logo img', '.psu-site-header__logo svg');
const content = (css, html) => '<!doctype html><style>' + css + '</style><body class="psu-header-page">' + html;

(async () => {
    const browser = await chromium.launch({channel:'chrome', headless:true});
    try {
        const page = await browser.newPage();
        let requests = 0;
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== 'https://store.invalid' || url.pathname !== '/wp-content/plugins/paint-shop-ux/assets/site-logo.svg') {
                return route.abort();
            }
            requests++;
            return route.fulfill({contentType:'image/svg+xml', body:logo});
        });
        const measure = () => page.evaluate(() => ['.psu-site-header__logo', '.psu-site-header__contacts',
            '.psu-site-header__toolbar'].map(selector => {
            const el = document.querySelector(selector);
            const {x,y,width,height} = el.getBoundingClientRect();
            return [x,y,width,height].map(Math.round);
        }));
        for (const width of [320,390,768,1024,1440]) {
            await page.setViewportSize({width,height:900});
            await page.setContent(content(oldStyle, oldHeader));
            const baseline = await measure();
            await page.setContent(content(style, header));
            const img = page.locator('.psu-site-header__logo img');
            await img.evaluate(node => node.decode());
            assert.deepEqual(await measure(), baseline, 'Header geometry at ' + width);
            assert.equal(await page.getByRole('link',{name:'Test & Shop'}).count(), 1);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
        }
        assert.ok(requests > 0);
        console.log('Header and logo passed at 320, 390, 768, 1024 and 1440px');
    } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
