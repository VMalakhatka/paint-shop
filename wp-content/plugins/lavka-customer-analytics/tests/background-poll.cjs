/** Offline jQuery and timer fixtures. No network or database. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
function fixture() {
    const handlers = {}, timers = new Map(), requests = [], fields = {};
    let id = 0;
    function on(e, cb) { handlers[e] = cb; }
    function run(name, ...args) { handlers[name](...args); }
    const panel = {
        dataset:{}, querySelectorAll:()=>[],
        querySelector:s=>fields[s] ??= {}
    };
    const jQuery = () => ({on});
    jQuery.ajax = options => {
        const callbacks = {};
        requests.push({options, complete(status) {
            if (status===200) callbacks.done({success:true,data:{job:{}}});
            else callbacks.fail({status});
            callbacks.always();
        }});
        return Object.assign(callbacks, {
            done(cb) { callbacks.done=cb; return callbacks; },
            fail(cb) { callbacks.fail=cb; return callbacks; },
            always(cb) { callbacks.always=cb; return callbacks; }
        });
    };
    const context = vm.createContext({
        document:{getElementById:()=>panel, addEventListener:on, hidden:false},
        window:{addEventListener:on, ajaxurl:'/wp-admin/admin-ajax.php'},
        setTimeout(cb, delay) { timers.set(++id,{cb,delay}); return id; },
        clearTimeout(n) { timers.delete(n); }, jQuery,
        LTS_ADMIN:{ajaxUrl:'test',nonce:'test'}, LTS_FULL_JOB:{unavailable:'offline'}
    });
    function tick() {
        const [n,t] = timers.entries().next().value;
        timers.delete(n);
        t.cb();
        return t.delay;
    }
    function load(file) { vm.runInContext(fs.readFileSync(path.resolve(__dirname,file),'utf8'),context); }
    return {context, run, tick, load, requests, timers};
}
{
    const {context,run,tick,load,timers} = fixture();
    vm.runInContext('let mcloudHeartbeatTimeout; function mcloudHeartbeat(){mcloudHeartbeatTimeout=setTimeout(mcloudHeartbeat,15000);} mcloudHeartbeat();',context);
    load('../assets/media-heartbeat.js');
    const req = {type:'POST',url:context.window.ajaxurl,data:'action=mcloud_task_heartbeat'};
    const reject = {status:400,responseText:'0'};
    run('ajaxError.lcaMedia',null,reject,{...req,data:'action=pc_cart_adjust'});
    run('ajaxError.lcaMedia',null,{...reject,status:500},req);
    run('ajaxError.lcaMedia',null,{...reject,responseText:'unrelated'},req);
    assert.equal(timers.size,1);
    run('ajaxError.lcaMedia',null,reject,req);
    assert.equal(timers.size,0);
    run('storage',{key:'mcloudpulseTime'});
    vm.runInContext('mcloudHeartbeat()',context);
    assert.equal(tick(),0);
    assert.equal(timers.size,0);
    for (const active of [false,true,true]) run('heartbeat-tick.lcaMedia',null,{'wp-auth-check':active});
    assert.equal(timers.size,1);
    run('heartbeat-tick.lcaMedia',null,{'wp-auth-check':false});
    assert.equal(timers.size,0);
}
for (const status of [400,401,403]) {
    const {context,run,tick,load,requests,timers} = fixture();
    load('../../lavka-total-sync/assets/full-sync-jobs.js');
    assert.equal(requests.length,1);
    requests[0].complete(503);
    assert.equal(tick(),10000);
    requests[1].complete(status);
    run('visibilitychange');
    assert.equal(timers.size,0);
    assert.equal(requests.length,2);
    run('lts:job',null,{jobId:'synthetic'});
    assert.equal(requests.length,3);
    context.document.hidden=true;
    requests[2].complete(200);
    assert.equal(timers.size,0);
    context.document.hidden=false;
    run('visibilitychange');
    assert.equal(requests.length,4);
    assert.ok(requests.every(x=>x.options.data.action==='lts_full_job_status'));
}
console.log('PASS: admin heartbeat, storage events, re-login, bounded polling and visibility');
