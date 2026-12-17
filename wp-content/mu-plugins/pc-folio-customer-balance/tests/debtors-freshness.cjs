// Real PHP pages and scripts. All requests stay inside this synthetic browser fixture.
const assert = require('node:assert/strict');
const {join} = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const {config, list, detail} = JSON.parse(execFileSync('php', [join(__dirname, 'debtors-fixture.php'), process.argv[2] || '']));
const assets = join(__dirname, '../assets');
const today = '2026-12-17', yesterday = '2026-12-16';
const customer = (id, amount, day) => ({partner: {shortName:id, name:'Test '+id, type:'П'},
    commonDebt:amount, payableNow:amount, calculatedAt:day+'T10:06:07', balanceAsOfDate:day});
(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        const ctx = await browser.newContext({timezoneId:'America/New_York',viewport:{width:1700,height:920}});
        ctx.setDefaultTimeout(4500);
        const errors=[], queries=[];
        let warnings=[], updated=false, day=yesterday, status='FAILED', missing=false, unpaid=true;
        const open = async (path, body, script) => {
            const page = await ctx.newPage();
            page.on('pageerror', e => errors.push(e.message));
            await page.route('**/*', async route => {
                const request=route.request();
                if (request.method()==='GET') return route.fulfill({contentType:'text/html',
                    body:'<!doctype html><meta charset="utf-8"><style>body{margin:12px;background:#f0f0f1;font:14px/1.45 Arial;color:#1d2327}button,select,input{font:inherit}</style>'+body});
                const args=new URLSearchParams(request.postData());
                const action=args.get('action');
                const respond=data=>route.fulfill({json:{success:true,data}});
                if (action==='pc_folio_customer_debtors_snapshot_status') return respond({snapshot:{
                    businessDate:today,status,running:status==='BUILDING',asOfDate:today,
                    activeSnapshot:{generationId:day===today?2:1,asOfDate:day,completedAt:day+'T01:20:30',totalClients:2}}});
                if (action==='pc_folio_customer_balance') {
                    updated=warnings.length===0;
                    return respond({report:{summary:{payableNow:250},filters:{asOfDate:today},rows:[],warnings}});
                }
                if (action!=='pc_folio_customer_debtors') {errors.push(action);return route.abort();}
                queries.push(args.get('q'));
                const rows=[customer('B',200,day)];
                // The job finished after midnight but still belongs to the previous business day.
                if (day===yesterday) rows[0].calculatedAt=today+'T00:01:00';
                if (unpaid) rows.unshift(customer('A',updated?250:300,updated?today:day));
                if (missing) delete rows[0].calculatedAt;
                return respond({report:{businessDate:today,asOfDate:day,filters:{minPayable:100,limit:50},
                    summary:{matchedClients:rows.length,payableNowTotal:rows.reduce((sum,r)=>sum+r.payableNow,0)},debtors:rows}});
            });
            await page.goto('https://example.invalid/'+path);
            await page.evaluate(c=>Object.assign(window,c),config);
            await page.addStyleTag({path:join(assets,script+'.css')});
            await page.addScriptTag({path:join(assets,script+'.js')});
            return page;
        };
        const page=await open('list',list,'customer-debtors');
        const warn=page.locator('[data-pc-debtors-stale]');
        const submit=page.locator('[data-pc-debtors-form] [type=submit]');
        await warn.waitFor();
        assert.equal(await warn.evaluate(n=>getComputedStyle(n).color),'rgb(138, 23, 27)');
        await page.fill('[name=q]','Test');
        await submit.click();
        await page.waitForFunction(()=>document.querySelectorAll('td.is-stale').length===2);
        await page.fill('[name=q]','Unsubmitted');
        assert.match(await page.locator('td.is-stale small').textContent(),/16\.12\.2026/);
        const other=await open('individual',detail,'customer-balance');
        warnings=[{code:'BALANCE_SNAPSHOT_CLIENT_REFRESH_FAILED'}];
        await other.click('[data-pc-folio-all]');
        await other.locator('[data-pc-folio-status].is-error').waitFor();
        assert.equal(await other.locator('[data-pc-folio-status]').textContent(),config.pcFolioBalance.debtorsWarning);
        assert.equal(await other.evaluate(()=>localStorage.getItem('pc-folio-debtors-changed')),null);
        warnings=[];
        await other.click('[data-pc-folio-all]');
        await page.waitForFunction(()=>document.querySelectorAll('td.is-stale').length===1);
        assert.equal(await page.locator('td time').first().textContent(),'17.12.2026 10:06:07');
        assert.match(await page.locator('.is-payable').first().textContent(),/250/);
        assert.match(await page.locator('.pc-folio-debtors__metric--payableNowTotal').textContent(),/450/);
        assert.deepEqual(queries,['Test','Test']);
        assert.equal(await page.inputValue('[name=q]'),'Unsubmitted');
        assert(await warn.isVisible());
        for(const width of [1700,375]){
            await page.setViewportSize({width,height:900});
            assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Document overflow at '+width);
            if(process.argv[3]) await page.screenshot({path:join(process.argv[3],'report-'+width+'.png'),fullPage:true});
        }
        status='BUILDING';
        await submit.click();
        await page.locator('[data-status="building"]').waitFor();
        assert(await warn.isVisible());
        unpaid=false;
        await other.click('[data-pc-folio-all]');
        await page.waitForFunction(()=>document.querySelectorAll('td time').length===1);
        day=today;status='ACTIVE';
        await submit.click();
        await warn.waitFor({state:'hidden'});
        await page.waitForFunction(()=>document.querySelectorAll('td.is-stale').length===0);
        missing=true;
        await submit.click();
        await page.locator('[data-pc-debtors-status].is-error').waitFor();
        assert.equal(await page.locator('.is-calculated').textContent(),'—');
        assert.deepEqual(errors,[]);
        console.log('PASS failed / building / current / older API, two-tab refresh, removed customer, filters, Kyiv time, mobile and desktop');
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
