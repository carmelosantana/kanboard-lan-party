// Test harness only. Load before the race scripts in each isolated pilot page.
// Read window.lanPartyPilotCounts() on both clients at each evidence checkpoint.
(() => {
    'use strict';
    const config = document.getElementById('race')?.dataset;
    if (globalThis.lanPartyPilotCounts || !['turn-race', 'direct-race'].includes(config?.slug)) return;

    const endpoint = new URL(config.endpoint, location.href).href;
    const Peer = globalThis.RTCPeerConnection;
    const counts = {webRtcEnabled: Number(typeof Peer === 'function')};
    for (const event of ['peerConnections', 'candidateGatherings', 'negotiations', 'signalingSends']) {
        counts[event] = counts[event + 'After'] = 0;
    }
    let authorized = false;
    function count(event) {
        counts[authorized ? event + 'After' : event]++;
    }

    if (counts.webRtcEnabled) {
        globalThis.RTCPeerConnection = class extends Peer {
            constructor(...args) {
                count('peerConnections');
                super(...args);
                this.addEventListener('icegatheringstatechange', () => {
                    if (this.iceGatheringState === 'gathering') count('candidateGatherings');
                });
            }
            createOffer(...args) {
                count('negotiations');
                return super.createOffer(...args);
            }
            createAnswer(...args) {
                count('negotiations');
                return super.createAnswer(...args);
            }
        };
    }

    // Observe the same JSON parse the client performs. No cloning, storage or extra requests.
    const send = globalThis.fetch.bind(globalThis);
    globalThis.fetch = async (url, options) => {
        if (typeof url !== 'string' || options?.method !== 'POST' ||
            !(options.body instanceof URLSearchParams) || new URL(url, location.href).href !== endpoint) {
            return send(url, options);
        }
        const command = options.body.get('command');
        if (command === 'send') count('signalingSends');
        if (command === 'leave') authorized = false;
        const response = await send(url, options);
        if (command === 'status' || command === 'vote') {
            const parse = response.json.bind(response);
            response.json = async () => {
                const result = await parse();
                const consent = result?.consent;
                authorized = response.ok && result?.ok === true && consent?.authorized === true &&
                    consent.votes === 2 && !consent.closed;
                return result;
            };
        }
        return response;
    };
    globalThis.lanPartyPilotCounts = () => ({...counts});
})();
