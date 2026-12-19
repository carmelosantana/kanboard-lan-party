import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
const script = new URL('../../tools/pilot/LanPartyPilot/Assets/js/turn-race.js', import.meta.url);
test('server play submits one turn and never constructs WebRTC', async () => {
    const sandbox = { get RTCPeerConnection() { throw new Error('unexpected WebRTC'); } };
    vm.runInNewContext(readFileSync(script, 'utf8'), sandbox);
    const moves = [];
    const turn = sandbox.LanPartyRace.client(0, async (number, step) => {
        moves.push([number,step]);
        return { turn: 1, positions: [2,0], winner: null, target: 12 };
    });
    assert.equal(turn.accept({turn: 0, positions: [0,0], winner: null, target: 12}),true);
    await Promise.all([turn.move(2),turn.move(2)]);
    assert.equal(turn.accept({turn: 0, positions: [0,0], winner: null, target: 12}),false);
    await turn.move(3);
    assert.deepEqual(moves,[[0,2]]);
    assert.equal(turn.current().turn,1);
});
