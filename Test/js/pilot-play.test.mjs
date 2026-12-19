import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const pilot = new URL('../../tools/pilot/LanPartyPilot/', import.meta.url);
function render(slug, seat = 0, policy = 'direct', stun = '') {
    assert.ok(existsSync(new URL('Template/play.php', pilot)), 'missing standalone pilot template');
    return execFileSync('php', ['-r', `
        function t($label) { return $label; }
        (new class {
            public function js($path) { return '<script defer src="'.$path.'"></script>'; }
            public function css($path) { return '<link rel="stylesheet" href="'.$path.'">'; }
            public function e($text) { return htmlspecialchars($text, ENT_QUOTES); }
            public function __get($name) { return $this; }
            public function show($slug, $seat, $policy, $stun) {
                $copy = require '../../../Locale/en_US/federation.php';
                $room = 'a&b"c';
                $csrf = 'test+csrf';
                $endpoint = 'https://host.test/match?a=one&b=two';
                $roomUrl = $seat ? '' : '/rooms?id=1&back=1';
                require 'Template/play.php';
            }
        })->show($argv[1], (int) $argv[2], $argv[3], $argv[4]);
    `, slug, seat, policy, stun], { cwd: pilot, encoding: 'utf8' });
}

test('standalone pilot escapes settings, isolates direct assets and discloses IP exposure before consent', () => {
    const server = render('turn-race');
    const direct = render('direct-race', 1);
    for (const html of [server, direct]) {
        assert.match(html, /Pilot test fixture only/);
        assert.match(html, /Two-host interoperability pilot/);
        assert.match(html, /a&amp;b&quot;c/);
        assert.match(html, /plugins\/LanPartyPilot\/Assets\/css\/play.css/);
        assert.match(html, /turn-race\.js[\s\S]*play\.js/);
        assert.doesNotMatch(html, /<script(?![^>]* src=)| on\w+=|(?:href|src)="https?:/);
    }
    assert.ok(existsSync(new URL('Assets/css/play.css', pilot)));
    assert.match(server, /href="\/rooms\?id=1&amp;back=1"/);
    assert.doesNotMatch(server, /direct-race\.js|I understand and consent/);
    assert.doesNotMatch(direct, /<a /);
    assert.match(direct, /may learn your IP address[\s\S]*I understand and consent[\s\S]*direct-race\.js/);
});

const settle = () => new Promise(resolve => setImmediate(resolve));
const start = {turn: 0, positions: [0, 0], target: 10, winner: null};

async function play({slug = 'turn-race', seat = 0, policy, stun, respond, Peer, observe = false}) {
    const html = render(slug, seat, policy, stun);
    const elements = {};
    for (const [tag, id] of html.matchAll(/<[^>]* id="([^"]+)"[^>]*>/g)) {
        elements[id] = {
            disabled: tag.includes(' disabled'), hidden: tag.includes(' hidden'),
            addEventListener(event, fn) { this[event] = fn; },
        };
    }
    elements.race.dataset = Object.fromEntries([...html.matchAll(/data-(\w+)="([^"]+)"/g)]
        .map(([, key, value]) => [key, value.replaceAll('&quot;', '"').replaceAll('&#039;', "'").replaceAll('&amp;', '&')]));
    const requests = [];
    const timers = new Map();
    const window = {addEventListener(event, fn) { this[event] = fn; }};
    const sandbox = {
        window,
        document: {getElementById: id => elements[id]},
        URLSearchParams, AbortSignal, RTCPeerConnection: Peer,
        setTimeout(fn, ms) { timers.set(fn, ms); return fn; },
        clearTimeout(fn) { timers.delete(fn); },
        async fetch(url, options) {
            const fields = Object.fromEntries(options.body);
            requests.push({url, options, fields});
            return {ok: true, json: async () => ({ok: true, state: null, consent: null, ...await respond(fields)})};
        },
    };
    if (observe) {
        const observer = new URL('../browser-observer.js', pilot);
        sandbox.URL = URL;
        sandbox.location = {href: 'https://host.test/lanparty/pilot/direct'};
        vm.runInNewContext(readFileSync(observer, 'utf8'), sandbox);
    }
    for (const [, path] of html.matchAll(/src="plugins\/LanPartyPilot\/([^"]+)"/g)) {
        const file = new URL(path, pilot);
        assert.ok(existsSync(file), 'missing asset ' + path);
        vm.runInNewContext(readFileSync(file, 'utf8'), sandbox);
    }
    await settle();
    return {
        elements, requests, timers, window, counts: sandbox.lanPartyPilotCounts,
        async tick() {
            const [fn] = [...timers].sort((a,b) => a[1] - b[1])[0];
            timers.delete(fn);
            fn();
            await settle();
        },
        async click(id) {
            const button = elements[id];
            assert.ok(!button.disabled && !button.hidden, id + ' unavailable');
            button.click();
            await settle();
        },
    };
}

test('server race waits for both seats, posts only the current move and stops polling on a result', async () => {
    let state = null;
    const {elements, requests, tick, click, timers} = await play({respond: () => ({state})});
    assert.equal(elements['step-1'].disabled, true);
    assert.equal(elements.track.hidden, true);
    const {url, options, fields} = requests[0];
    assert.equal(url, 'https://host.test/match?a=one&b=two');
    assert.equal(options.method, 'POST');
    assert.equal(options.mode, 'same-origin');
    assert.equal(options.redirect, 'error');
    assert.ok(options.body instanceof URLSearchParams);
    assert.deepEqual(fields, {command: 'status', room: 'a&b"c', csrf_token: 'test+csrf'});
    state = start;
    await tick();
    assert.equal(elements.track.hidden, false);
    assert.equal(elements.target.textContent, 'Target: 10 spaces');
    assert.match(elements.status.textContent, /Your turn/);
    state = {...start, turn: 1, positions: [2,0]};
    await click('step-2');
    assert.deepEqual(requests.at(-1).fields, {...fields, command: 'move', turn: '0', step: '2'});
    assert.equal(elements['lane-0'].value, 2);
    assert.equal(elements['step-1'].disabled, true);
    assert.match(elements.status.textContent, /other player/);
    state = {...start, turn: 8, positions: [9,10], winner: 1};
    await tick();
    assert.match(elements.status.textContent, /reached the target first/);
    assert.equal(timers.size, 0);
    assert.equal(elements['step-2'].disabled, true);
});

test('leave stops play immediately and sends only the room command, even on an endpoint error', async () => {
    const {click, timers, requests, elements} = await play({
        respond: ({command}) => command === 'leave' ? {error: 'private detail'} : {state: start},
    });
    await click('leave');
    assert.deepEqual(requests.at(-1).fields, {...requests[0].fields, command: 'leave'});
    assert.equal(timers.size, 0);
    assert.equal(elements['step-2'].disabled, true);
    assert.match(elements.status.textContent, /room is currently unavailable/);
});

const consent = {attempt: 'one', revision: 8, seat: 0, votes: 2, authorized: true, closed: null};
const offer = {type: 'offer', sdp: 'offer fixture'};
const answer = {type: 'answer', sdp: 'answer fixture'};
async function direct(respond, options = {}) {
    const peers = [];
    const sent = [];
    const channel = {
        readyState: 'connecting',
        send: value => sent.push(JSON.parse(value)),
        close() { this.readyState = 'closed'; },
    };
    class Peer extends EventTarget {
        constructor(config) { super(); this.config = config; this.iceGatheringState = 'complete'; peers.push(this); }
        createDataChannel() { return channel; }
        async createOffer() { return offer; }
        async createAnswer() { return answer; }
        async setLocalDescription(value) {
            this.localDescription = value;
            this.iceGatheringState = 'gathering';
            this.dispatchEvent(new Event('icegatheringstatechange'));
            this.iceGatheringState = 'complete';
        }
        async setRemoteDescription(value) { this.remoteDescription = value; }
        close() { this.closed = true; }
    }
    const page = await play({slug: 'direct-race', Peer, respond, ...options});
    return {...page, peers, channel, sent, commands: () => page.requests.map(r => r.fields.command)};
}

test('direct play discloses operator STUN before consent and uses it only after both approve', async () => {
    const stun = 'stun:stun.example.org:3478';
    assert.match(render('direct-race', 1, 'direct', stun), /<p>[^<]*stun:stun.example.org:3478[^<]*<\/p>[\s\S]*id="accept"/);
    assert.doesNotMatch(render('turn-race', 0, 'direct', stun), /stun.example.org/);
    let status = {...consent, votes: 1, authorized: false};
    const {click, tick, peers} = await direct(() => ({state: start, consent: status}), {stun});
    await click('accept');
    assert.equal(peers.length, 0);
    status = consent;
    await tick();
    assert.equal(peers[0].config.iceServers[0].urls, stun);
});

test('direct offer waits for local vote plus both approvals, then sends one turn to channel and host', async () => {
    let state = start;
    let status = consent;
    const {click, tick, peers, requests, elements, commands, channel, sent} = await direct(({command}) =>
        ({state, consent: status, message: command === 'receive' ? answer : null}));
    await tick();
    assert.equal(peers.length, 0);
    assert.equal(elements['step-1'].disabled, true);
    status = {...consent, votes: 1, authorized: false};
    await click('accept');
    await tick();
    assert.equal(peers.length, 0);
    assert.ok(commands().every(c => ['vote', 'status'].includes(c)));
    const base = requests[0].fields;
    assert.deepEqual(requests.find(r => r.fields.command === 'vote').fields,
        {...base, command: 'vote', answer: 'accept', attempt: 'one'});
    assert.match(elements.connection.textContent, /1 of 2/);
    status = consent;
    await tick();
    assert.equal(peers.length, 1);
    assert.deepEqual(requests.find(r => r.fields.command === 'send').fields,
        {...base, command: 'send', attempt: 'one', message: JSON.stringify(offer)});
    assert.deepEqual(peers[0].remoteDescription, answer);
    assert.equal(elements['step-1'].disabled, true);
    channel.readyState = 'open';
    channel.onopen();
    await click('step-3');
    assert.deepEqual(sent, [{turn: 0, step: 3}]);
    assert.deepEqual(requests.at(-1).fields, {...base, command: 'move', attempt: 'one', turn: '0', step: '3'});
    await tick();
    assert.equal(elements['step-2'].disabled, true, 'cannot resubmit while awaiting peer report');
    state = {...start, turn: 2, positions: [3,2]};
    await tick();
    assert.equal(elements['step-1'].disabled, false);
});

test('guest answers the offer and validates a peer turn once without rebroadcast, then closes on a win', async () => {
    const guest = {...consent, seat: 1};
    let state = {...start, turn: 6, positions: [8,9]};
    const {click, peers, channel, sent, requests, elements, timers} = await direct(({command}) =>
        ({state, consent: guest, message: command === 'receive' ? offer : null}), {seat: 1});
    await click('accept');
    assert.equal(requests.find(r => r.fields.command === 'send').fields.message, JSON.stringify(answer));
    peers[0].ondatachannel({channel});
    channel.readyState = 'open';
    channel.onopen();
    state = {...start, turn: 7, positions: [9,9]};
    for (let i = 0; i < 2; i++) channel.onmessage({data: '{"turn":6,"step":1}'});
    await settle();
    assert.deepEqual(requests.filter(r => r.fields.command === 'move').map(r => r.fields),
        [{...requests[0].fields, command: 'move', attempt: 'one', turn: '6', step: '1'}]);
    assert.deepEqual(sent, []);
    state = {...start, turn: 8, positions: [9,10], winner: 1};
    await click('step-1');
    assert.match(elements.status.textContent, /won the match/);
    assert.equal(timers.size, 0);
    assert.equal(peers[0].closed, true);
    assert.equal(requests.at(-1).fields.command, 'move');
});

const waiting = {...consent, votes: 1, authorized: false};
for (const answer of ['decline', 'withdraw']) {
    test(answer + ' closes the current attempt with no WebRTC or signaling', async () => {
        const {click, peers, requests, timers, commands, elements} = await direct(() => ({state: start, consent: waiting}));
        if (answer === 'withdraw') await click('accept');
        await click(answer);
        assert.deepEqual(requests.at(-1).fields, {...requests[0].fields, command: 'vote', attempt: 'one', answer});
        assert.equal(peers.length, 0);
        assert.ok(commands().every(c => ['vote', 'status'].includes(c)));
        assert.equal(timers.size, 0);
        assert.equal(elements.consent.hidden, true);
        assert.match(elements.status.textContent, answer === 'withdraw' ? /withdrew/ : /declined/);
    });
}

test('server consent timeout stops polling without signaling or leaking endpoint details', async () => {
    let status = waiting;
    const {click, tick, peers, timers, elements, commands} = await direct(() => ({state: start, consent: status}));
    await click('accept');
    status = {...waiting, closed: 'timeout'};
    await tick();
    assert.equal(timers.size, 0);
    assert.equal(peers.length, 0);
    assert.ok(commands().every(c => ['vote', 'status'].includes(c)));
    assert.match(elements.status.textContent, /did not answer/);
});

test('relay-only releases the seat without showing an actionable prompt or falling back', async () => {
    const {peers, commands, timers, elements} = await direct(() => ({state: start, consent}), {policy: 'relay-only'});
    assert.deepEqual(commands(), ['leave']);
    assert.equal(peers.length, 0);
    assert.equal(timers.size, 0);
    assert.equal(elements.consent.hidden, true);
    assert.match(elements.status.textContent, /Relay-only/);
});

for (const finished of [true, false]) {
    test('channel close checks the authoritative result before ' + (finished ? 'showing the finish' : 'releasing the seat'), async () => {
        let state = start;
        const {click, channel, elements, timers, commands} = await direct(() => ({state, consent}));
        await click('accept');
        channel.readyState = 'open';
        channel.onopen();
        if (finished) state = {...start, turn: 7, positions: [10, 8], winner: 0};
        channel.onclose();
        assert.equal(elements['step-1'].disabled, true);
        await settle();
        assert.match(elements.status.textContent, finished ? /won the match/ : /Connection lost/);
        assert.equal(commands().at(-1), finished ? 'status' : 'leave');
        assert.equal(timers.size, 0);
    });
}

test('approved negotiation that never opens is bounded and leaves once', async () => {
    const {click, timers, commands, peers, elements} = await direct(() => ({state: start, consent}));
    await click('accept');
    const deadline = [...timers].find(([, ms]) => ms >= 10000 && ms <= 60000);
    assert.ok(deadline, 'missing connection timeout');
    deadline[0]();
    await settle();
    assert.equal(peers[0].closed, true);
    assert.equal(timers.size, 0);
    assert.deepEqual(commands().filter(c => c === 'leave'), ['leave']);
    assert.match(elements.status.textContent, /Connection lost/);
});

test('a changed roster in the vote response invalidates the click without leaving the new room', async () => {
    const {click, timers, peers, commands, elements} = await direct(({command}) => ({
        state: start,
        consent: command === 'vote' ? {...consent, revision: 9, attempt: 'two'} : waiting,
    }));
    await click('accept');
    assert.deepEqual(commands(), ['status', 'vote']);
    assert.equal(peers.length, 0);
    assert.equal(timers.size, 0);
    assert.match(elements.status.textContent, /players in this room changed/);
});

test('loss of unanimity disables an open channel even before its close event', async () => {
    let status = consent;
    const {click, tick, timers, elements, peers, channel} = await direct(() => ({state: start, consent: status}));
    await click('accept');
    channel.readyState = 'open';
    channel.onopen();
    status = waiting;
    await tick();
    assert.equal(peers[0].closed, true);
    assert.equal(elements['step-1'].disabled, true);
    assert.equal(timers.size, 0);
});

test('a failed direct channel send never posts a solo move and releases once', async () => {
    const {click, channel, commands, timers, elements} = await direct(() => ({state: start, consent}));
    await click('accept');
    channel.readyState = 'open';
    channel.onopen();
    channel.send = () => { throw new Error('channel failed'); };
    await click('step-1');
    assert.deepEqual(commands().filter(c => ['move', 'leave'].includes(c)), ['leave']);
    assert.equal(timers.size, 0);
    assert.match(elements.status.textContent, /Connection lost/);
});

test('losing a joined roster cannot reuse previous consent or close a waiting owner room', async () => {
    let result = {state: start, consent: waiting};
    const {click, tick, peers, commands, timers, elements} = await direct(() => result);
    await click('accept');
    result = {state: null, consent: null};
    await tick();
    assert.equal(peers.length, 0);
    assert.equal(commands().at(-1), 'status');
    assert.equal(timers.size, 0);
    assert.match(elements.status.textContent, /players in this room changed/);
});

test('navigating away while waiting withdraws the local vote and ignores late approval', async () => {
    let approve;
    const {requests, window, timers, peers, click} = await direct(({answer}) =>
        answer === 'accept' ? new Promise(resolve => approve = resolve) : {state: start, consent: waiting});
    await click('accept');
    window.pagehide();
    approve({state: start, consent});
    await settle();
    assert.equal(requests.at(-1).options.keepalive, true);
    assert.deepEqual(requests.at(-1).fields, {...requests[0].fields, command: 'vote', attempt: 'one', answer: 'withdraw'});
    assert.equal(peers.length, 0);
    assert.equal(timers.size, 0);
});

test('a departed guest cannot leave the previous server turn playable for the owner', async () => {
    let state = start;
    const {tick, elements, timers} = await play({respond: () => ({state})});
    state = null;
    await tick();
    assert.equal(elements['step-1'].disabled, true);
    assert.equal(timers.size, 0);
    assert.match(elements.status.textContent, /room is currently unavailable/);
});

test('pilot observer separates one vote from the game’s authorized offer', async () => {
    let status = {...consent, votes: 1, authorized: false};
    const {click, tick, counts} = await direct(() => ({state: start, consent: status}), {observe: true});
    await click('accept');
    const events = ['peerConnections', 'candidateGatherings', 'negotiations', 'signalingSends'];
    for (const key of events) {
        assert.equal(counts()[key], 0);
        assert.equal(counts()[key + 'After'], 0);
    }
    status = consent;
    await tick();
    for (const key of events) {
        assert.equal(counts()[key], 0);
        assert.equal(counts()[key + 'After'], 1);
    }
});
