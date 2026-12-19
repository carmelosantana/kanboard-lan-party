import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const observer = new URL('../../tools/pilot/browser-observer.js', import.meta.url);
const endpoint = '/lanparty/pilot/action';

function browser(slug = 'direct-race', enabled = true) {
    class Peer extends EventTarget {
        createOffer() { return Promise.resolve('offer'); }
        createAnswer() { return Promise.resolve('answer'); }
        gather() {
            this.iceGatheringState = 'gathering';
            this.dispatchEvent(new Event('icegatheringstatechange'));
        }
    }
    let reply;
    const page = vm.createContext({
        document: {getElementById: () => ({dataset: {slug, endpoint}})},
        RTCPeerConnection: enabled ? Peer : undefined,
        URLSearchParams, URL, location: {href: 'https://pilot.example/lanparty/pilot/direct'},
        fetch: async () => ({ok: true, json: async () => reply}),
    });
    const install = () => vm.runInContext(readFileSync(observer, 'utf8'), page);
    install();
    async function post(command, data, path = endpoint) {
        reply = data;
        const body = new URLSearchParams({command, message: 'private signaling fixture'});
        const response = await page.fetch(path, {body, method: 'POST'});
        assert.equal(await response.json(), data);
    }
    return {page, install, post, read: () => page.lanPartyPilotCounts()};
}

test('separates early attempts from authorized traffic and counts actual gathering', async () => {
    const {page, post, read, install} = browser();
    const consent = {authorized: true, votes: 2, closed: null};
    await post('vote', {ok: true, consent: {...consent, votes: 1}});
    await post('status', {ok: true, consent}, '/other');
    const early = new page.RTCPeerConnection();
    assert.equal(await early.createOffer(), 'offer');
    early.gather();
    await post('send', {ok: false});
    const first = read();
    await post('status', {ok: true, consent});
    install();
    const active = new page.RTCPeerConnection();
    assert.equal(await active.createAnswer(), 'answer');
    assert.equal(read().candidateGatheringsAfter, 0);
    active.gather();
    await post('send', {ok: true});
    for (const key of ['peerConnections', 'candidateGatherings', 'negotiations', 'signalingSends']) {
        assert.equal(first[key], 1);
        assert.equal(first[key + 'After'], 0);
        assert.equal(read()[key], 1);
        assert.equal(read()[key + 'After'], 1);
    }
    await post('status', {ok: true, consent: null});
    new page.RTCPeerConnection();
    assert.equal(read().peerConnections, 2);
    assert.ok(Object.values(read()).every(Number.isSafeInteger));
    assert.doesNotMatch(JSON.stringify(read()), /private|message|consent|example/);
});

test('ignores failed and withdrawn votes and leaves a disabled WebRTC API disabled', async () => {
    const {page, post, read} = browser('turn-race', false);
    assert.equal(page.RTCPeerConnection, undefined);
    assert.equal(read().webRtcEnabled, 0);
    const consent = {authorized: true, votes: 2, closed: null};
    await post('vote', {ok: false, consent});
    await post('send', {});
    await post('vote', {ok: true, consent: {...consent, closed: 'withdraw'}});
    await post('send', {});
    assert.equal(read().signalingSends, 2);
    assert.equal(read().signalingSendsAfter, 0);
});

test('does not instrument other pages', () => {
    const {page} = browser('not-a-pilot');
    assert.equal(page.lanPartyPilotCounts, undefined);
});
