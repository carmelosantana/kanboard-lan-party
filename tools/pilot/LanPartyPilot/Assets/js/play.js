(function () {
    'use strict';
    const byId = id => document.getElementById(id);
    const config = byId('race').dataset;
    const copy = JSON.parse(config.copy);
    const seat = Number(config.seat);
    const direct = config.slug === 'direct-race';
    const steps = [1, 2, 3];
    let consent = null;
    let peer = null;
    let connected = false;
    let voting = false;
    let timer;
    let connectionTimer;
    let stopped = false;
    let submitted = null;

    async function post(command, fields = {}) {
        const response = await fetch(config.endpoint, {
            method: 'POST', mode: 'same-origin', redirect: 'error',
            keepalive: command === 'leave' || fields.answer === 'withdraw' || fields.answer === 'decline',
            body: new URLSearchParams({csrf_token: config.csrf, room: config.room, command, ...fields}),
            signal: AbortSignal.timeout(10000),
        });
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (data.ok !== true || data.error) throw new Error();
        return data;
    }

    function enableMoves(enabled) {
        steps.forEach(step => byId('step-' + step).disabled = !enabled);
    }

    function stop(reason) {
        if (stopped) return;
        stopped = true;
        clearTimeout(timer);
        clearTimeout(connectionTimer);
        if (direct) {
            byId('consent').hidden = true;
            peer?.stop(reason);
        }
        enableMoves(false);
        byId('leave').hidden = true;
        byId('status').textContent = copy[reason];
    }

    function leave(reason = 'rooms.status.closed', answer = null) {
        if (stopped) return;
        stop(reason);
        const release = answer ? post('vote', {attempt: consent.attempt, answer}) : post('leave');
        release.catch(() => byId('status').textContent = copy['rooms.state.unavailable']);
    }

    function render(state) {
        if (stopped) return;
        byId('track').hidden = false;
        byId('target').textContent = copy['pilot.target'].replace('%d', state.target);
        state.positions.forEach((position, index) => {
            byId('lane-' + index).max = state.target;
            byId('lane-' + index).value = position;
            byId('position-' + index).textContent = position;
        });
        if (state.winner !== null) return stop(state.winner === seat ? 'pilot.won' : 'pilot.lost');
        if (direct && !connected) {
            byId('status').textContent = '';
            return;
        }
        const own = state.turn % 2 === seat && state.turn !== submitted;
        enableMoves(own);
        byId('status').textContent = copy[own ? 'pilot.own_turn' : 'pilot.their_turn'];
    }

    async function report(turn, step) {
        const fields = direct ? {turn, step, attempt: consent.attempt} : {turn, step};
        return (await post('move', fields)).state;
    }

    const race = LanPartyRace.client(seat, (turn, step) => {
        // Direct play may return the same turn until both members have reported it.
        submitted = turn;
        render(race.current());
        if (direct && !peer.send(turn, step)) throw new Error();
        return report(turn, step);
    }, render);

    function update(result) {
        if (stopped) return;
        race.accept(result.state);
        if (stopped || !race.current()) return;
        if (!direct) {
            if (!result.state) stop('rooms.state.unavailable');
            return;
        }
        const next = result.consent;
        if (next?.closed === 'timeout') return stop('webrtc.consent.timeout');
        if (next?.closed === 'decline') return stop('webrtc.consent.declined');
        if (next?.closed === 'withdraw') return stop(connected ? 'pilot.disconnected' : 'webrtc.consent.withdrawn');
        if (consent && (!result.state || consent.attempt !== next?.attempt || consent.revision !== next?.revision)) {
            return stop('webrtc.consent.roster_changed');
        }
        if (!next || next.closed || next.seat !== seat || !next.attempt || !Number.isInteger(next.revision)) {
            return stop('rooms.state.unavailable');
        }
        consent = next;
        const authorized = next.authorized === true && next.votes === 2;
        if ((connected || connectionTimer) && !authorized) return leave('pilot.disconnected');
        if (peer && authorized && !connected && !connectionTimer) {
            connectionTimer = setTimeout(() => leave('pilot.disconnected'), 30000);
        }
        byId('leave').hidden = true;
        byId('accept').disabled = byId('decline').disabled = voting || !!peer;
        if (!connected) {
            byId('connection').textContent = peer && authorized ? copy['rooms.status.playing'] :
                copy['webrtc.consent.waiting'].replace('%d', next.votes).replace('%d', 2);
        }
        return next;
    }

    async function disconnected(reason) {
        if (stopped) return;
        if (reason === 'disconnect' && connected) {
            // The other client closes its channel as soon as it sees a winning turn.
            connected = false;
            enableMoves(false);
            byId('connection').textContent = '';
            try {
                race.accept((await post('status')).state);
            } catch {
                // Still release our seat if the final state cannot be read.
            }
        }
        leave('pilot.disconnected');
    }

    async function accept() {
        if (stopped || voting || peer || !consent) return;
        voting = true;
        byId('accept').hidden = byId('decline').hidden = true;
        byId('withdraw').hidden = false;
        const {attempt} = consent;
        try {
            const approved = update(await post('vote', {attempt, answer: 'accept'}));
            if (!approved) return;
            peer = LanPartyDirect.create({
                policy: config.policy,
                iceServers: config.stun ? [{urls: config.stun}] : [],
                status: async () => update(await post('status')),
                send: message => post('send', {attempt, message: JSON.stringify(message)}),
                receive: async () => (await post('receive', {attempt})).message,
                action(turn, step) {
                    if (stopped || !connected) return;
                    report(turn, step).then(race.accept).catch(() => leave('pilot.disconnected'));
                },
                connected() {
                    if (stopped) return;
                    clearTimeout(connectionTimer);
                    connectionTimer = null;
                    connected = true;
                    byId('connection').textContent = copy['webrtc.consent.connected'];
                    render(race.current());
                },
                leave: disconnected,
            });
            peer.accept(approved);
            await peer.refresh();
        } catch {
            leave('rooms.state.unavailable');
        } finally {
            voting = false;
        }
    }

    async function poll() {
        try {
            if (peer) await peer.refresh();
            else if (!voting) update(await post('status'));
            if (!stopped) timer = setTimeout(poll, 1500);
        } catch {
            stop('rooms.state.unavailable');
        }
    }

    steps.forEach(step => byId('step-' + step).addEventListener('click', () => {
        if (!stopped && !byId('step-' + step).disabled) {
            race.move(step).catch(() => direct ? leave('pilot.disconnected') : stop('rooms.state.unavailable'));
        }
    }));
    byId('leave').addEventListener('click', () => leave());
    if (direct) {
        if (config.policy !== 'direct') return leave(config.policy === 'relay-only' ? 'webrtc.relay_only.unavailable' : 'rooms.state.unavailable');
        byId('accept').addEventListener('click', accept);
        byId('decline').addEventListener('click', () => leave('webrtc.consent.declined', 'decline'));
        byId('withdraw').addEventListener('click', () => {
            leave(connected ? 'rooms.status.closed' : 'webrtc.consent.withdrawn', 'withdraw');
        });
        window.addEventListener('pagehide', () => {
            if (voting || peer) leave('rooms.status.closed', 'withdraw');
        });
    }
    poll();
})();
