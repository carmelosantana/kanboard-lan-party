(function (root) {
    'use strict';
    function create(api) {
        let consent = null;
        let peer = null;
        let channel = null;
        let stopped = false;
        let busy = false;
        let received = -1;

        const same = state => consent && state && state.attempt === consent.attempt &&
            state.revision === consent.revision && state.seat === consent.seat;
        const ready = state => !stopped && same(state) && state.authorized === true &&
            state.votes === 2 && !state.closed && api.policy === 'direct';

        function reset() {
            consent = null;
            channel?.close?.();
            channel = null;
            peer?.close();
            peer = null;
            received = -1;
        }
        function stop(reason) {
            if (stopped) return;
            stopped = true;
            reset();
            return api.leave(reason);
        }
        function accept(state) {
            if (!stopped && !state.closed && state.attempt && Number.isInteger(state.revision) &&
                [0,1].includes(state.seat)) {
                consent = { attempt:state.attempt, revision:state.revision, seat:state.seat };
            }
        }
        function bind(data) {
            if (channel || !consent || stopped) { data.close(); return; }
            channel = data;
            data.onopen = () => api.connected?.();
            data.onclose = () => stop('disconnect');
            data.onmessage = event => {
                if (stopped || !consent || typeof event.data !== 'string' || event.data.length > 128) return;
                let move;
                try { move = JSON.parse(event.data); } catch { return; }
                if (!move || !Number.isInteger(move.turn) || move.turn < 0 || move.turn > 27 ||
                    move.turn % 2 === consent.seat || move.turn <= received || ![1,2,3].includes(move.step)) return;
                received = move.turn;
                api.action?.(move.turn, move.step);
            };
        }
        async function publish(connection, description) {
            if (connection !== peer || !ready(await api.status()) || stopped) return;
            await connection.setLocalDescription(description);
            if (connection.iceGatheringState !== 'complete') {
                await new Promise((resolve,reject) => {
                    const timer = setTimeout(() => reject(new Error('ICE timeout')), 10000);
                    connection.onicegatheringstatechange = () => {
                        if (connection.iceGatheringState === 'complete') {
                            clearTimeout(timer);
                            resolve();
                        }
                    };
                });
            }
            if (connection !== peer || !ready(await api.status()) || stopped) return;
            const { type, sdp } = connection.localDescription;
            await api.send({ type, sdp });
        }
        async function refresh() {
            if (stopped || busy) return;
            busy = true;
            try {
                const state = await api.status();
                if (stopped) return;
                if (!state || state.closed || api.policy !== 'direct') return stop(state?.closed || 'unavailable');
                if (!same(state)) { reset(); return; }
                if (!ready(state)) { if (peer) reset(); return; }
                if (!peer) {
                    const connection = new root.RTCPeerConnection({ iceServers:api.iceServers || [] });
                    peer = connection;
                    connection.onconnectionstatechange = () => {
                        if (peer === connection && ['failed','disconnected','closed'].includes(connection.connectionState)) {
                            stop('disconnect');
                        }
                    };
                    if (state.seat === 0) {
                        bind(connection.createDataChannel('race/1', { ordered:true }));
                        await publish(connection, await connection.createOffer());
                    } else {
                        connection.ondatachannel = event => bind(event.channel);
                    }
                }
                const connection = peer;
                if (!connection || connection.remoteDescription) return;
                const message = await api.receive();
                if (!message || connection !== peer || message.type !== (state.seat === 0 ? 'answer' : 'offer') ||
                    !ready(await api.status()) || stopped) return;
                await connection.setRemoteDescription(message);
                if (state.seat === 1) await publish(connection, await connection.createAnswer());
            } catch {
                return stop('failure');
            } finally {
                busy = false;
            }
        }
        function send(turn, step) {
            if (!consent || stopped || channel?.readyState !== 'open' || !Number.isInteger(turn) ||
                turn < 0 || turn > 27 || turn % 2 !== consent.seat || ![1,2,3].includes(step)) return false;
            channel.send(JSON.stringify({ turn, step }));
            return true;
        }
        return { accept, refresh, stop, send };
    }
    root.LanPartyDirect = { create };
})(globalThis);
