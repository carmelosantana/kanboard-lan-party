import {test} from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import {readFileSync} from 'node:fs';

test('a room handoff can be posted once and never after expiry', () => {
    for (const [age, allowed] of [[29, true], [30, false]]) {
        let submit;
        const button = {};
        const form = {dataset:{seconds:'30',held:'%d',expired:'Expired'}, querySelector:()=>button,
            addEventListener:(name,callback)=>{ if (name==='submit') submit = callback; }};
        let now = 0;
        vm.runInNewContext(readFileSync(new URL('../../Assets/js/lanparty-room.js',import.meta.url),'utf8'),{
            document:{querySelectorAll:()=>[form]}, performance:{now:()=>now}, setTimeout:()=>{},
        });
        now = age*1000;
        let sent = 0;
        for (let i=0;i<2;++i) {
            let prevented = false;
            submit({preventDefault(){prevented=true;}});
            if (!prevented) ++sent;
        }
        assert.equal(sent,allowed ? 1 : 0);
        assert.equal(button.disabled,true);
    }
});

test('the hold countdown is bounded and includes time spent loading the page', () => {
    for (const [seconds, remaining] of [['35',28], ['5',3], ['1',0], ['invalid',0]]) {
        let now = 3500;
        let tick;
        const button = {};
        const notice = {};
        const form = {
            dataset:{seconds,held:'Held for %d seconds',expired:'Expired'},
            querySelector: selector => selector === 'button' ? button : notice,
            addEventListener() {},
        };
        vm.runInNewContext(readFileSync(new URL('../../Assets/js/lanparty-room.js',import.meta.url),'utf8'),{
            document:{querySelectorAll:()=>[form]},
            performance:{now:()=>now, getEntriesByType:()=>[{responseStart:1500}]},
            setTimeout:callback=>{ tick = callback; },
        });
        assert.equal(notice.textContent,remaining ? 'Held for '+remaining+' seconds' : 'Expired');
        if (remaining) {
            now += remaining*1000;
            tick();
        }
        assert.equal(notice.textContent,'Expired');
        assert.equal(button.disabled,true);
    }
});
