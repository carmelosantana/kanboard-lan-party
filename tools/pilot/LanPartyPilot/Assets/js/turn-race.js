(function (root) {
    'use strict';
    function client(seat, send, render = () => {}) {
        let current = null;
        let pending = false;
        function accept(state) {
            if (!state || !Number.isInteger(state.turn) || state.turn < 0 || state.turn > 28 ||
                (current && state.turn <= current.turn) || !Array.isArray(state.positions) ||
                state.positions.length !== 2 || !state.positions.every(n => Number.isInteger(n) && n >= 0 && n <= 16) ||
                ![0, 1, null].includes(state.winner) || !Number.isInteger(state.target) ||
                state.target < 10 || state.target > 14) return false;
            current = state;
            render(state);
            return true;
        }
        async function move(step) {
            if (pending || !current || current.winner !== null || current.turn % 2 !== seat ||
                ![1, 2, 3].includes(step)) return false;
            pending = true;
            try {
                return accept(await send(current.turn, step));
            } finally {
                pending = false;
            }
        }
        return { accept, move, current: () => current };
    }
    root.LanPartyRace = { client };
})(globalThis);
