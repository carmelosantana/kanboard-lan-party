import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

function page() {
    let now = 0;
    const requests = [], timers = [], intervals = [];
    const join = {dataset:{lpTtl:'7'}, hidden:false};
    const game = {dataset:{lpSocial:'/update', slug:'arcade', csrf:'token'}};
    const doc = {
        playing:false, hidden:false,
        querySelector: selector => selector === '[data-lp-social]' ? game :
            selector === '.lp-overlay-frame' && doc.playing ? {} : null,
        querySelectorAll: selector => selector === '[data-lp-ttl]' ? [join] : [],
        addEventListener() {}
    };
    vm.runInNewContext(readFileSync(new URL('../../Assets/js/lanparty-social.js',import.meta.url),'utf8'),{
        document:doc, URLSearchParams, performance:{now:()=>now},
        fetch:async (url,options) => { requests.push([url,options]); return {ok:true}; },
        setInterval:(fn,ms)=>intervals.push({fn,ms}), setTimeout:(fn,ms)=>timers.push({fn,ms})
    });
    return {doc,requests,intervals,timers,join,advance:ms=>{now+=ms;}};
}

test('only an active visible game refreshes every 20 seconds by signed local POST',async () => {
    const {doc,requests,intervals} = page();
    const tick = intervals.find(t=>t.ms===20000).fn;
    await tick();
    assert.equal(requests.length,0);
    doc.playing=true;
    await tick();
    assert.equal(requests.length,1);
    const [url,options]=requests[0];
    assert.equal(url,'/update');
    assert.equal(options.method,'POST');
    assert.equal(options.credentials,'same-origin');
    assert.equal(options.body.get('csrf_token'),'token');
    assert.equal(options.body.get('slug'),'arcade');
    doc.hidden=true;
    await tick();
    assert.equal(requests.length,1);
});

test('Join disappears when the remaining lifetime ends, even without a reply',()=>{
    const {timers,join,advance}=page();
    assert.equal(join.hidden,false);
    advance(7000);
    timers.find(t=>t.ms===7000).fn();
    assert.equal(join.hidden,true);
});
