import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
const script = new URL('../../tools/pilot/LanPartyPilot/Assets/js/direct-race.js', import.meta.url);
function fixture(policy = 'direct') {
    const events = [];
    const sandbox = { RTCPeerConnection: class {
        constructor() { events.push('connection'); this.iceGatheringState = 'complete'; }
        createDataChannel() { return {}; }
        async createOffer() { events.push('offer'); return {type:'offer',sdp:'test'}; }
        async setLocalDescription(data) { events.push('gather'); this.localDescription = data; }
        close() { events.push('close'); }
    } };
    vm.runInNewContext(readFileSync(script,'utf8'),sandbox);
    const status = {attempt:'one', revision:1, seat:0, votes:2, authorized:true, closed:null};
    const game = sandbox.LanPartyDirect.create({ policy, status:async () => status,
        send:async () => events.push('send'), receive:async () => null, leave:() => events.push('leave') });
    return { events, game, status };
}
test('no direct calls before local consent and unanimous current authorization', async () => {
    const { events, game, status } = fixture();
    await game.refresh();
    assert.deepEqual(events,[]);
    status.authorized = false; status.votes = 1;
    game.accept(status);
    await game.refresh();
    assert.deepEqual(events,[]);
    status.authorized = true; status.votes = 2;
    await game.refresh();
    await game.refresh();
    assert.deepEqual(events,['connection','offer','gather','send']);
    status.revision++;
    await game.refresh();
    assert.equal(events.at(-1),'close');
    assert.equal(events.filter(x=>x==='connection').length,1);
});
for (const reason of ['decline','withdraw','timeout','relay-only']) {
    test(reason + ' never initiates a direct connection', async () => {
        const { events, game, status } = fixture(reason === 'relay-only' ? reason : 'direct');
        if (reason !== 'decline') game.accept(status);
        if (reason === 'timeout') status.closed = 'timeout';
        if (reason === 'decline' || reason === 'withdraw') game.stop(reason);
        await game.refresh();
        assert.deepEqual(events,['leave']);
    });
}
