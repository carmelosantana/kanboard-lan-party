import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';
import catalog from '../../Games/rackrise/rackrise-catalog.js';
import core from '../../Games/rackrise/rackrise-core.js';

const options = { site: 'mesa', budget: 'seed', seed: 'cable-2' };
const game = () => core.newGame(options);
const refused = (reason) => ({ ok: false, reason });
const closeTo = (actual, expected) => assert.ok(Math.abs(actual - expected) < 1e-10, `${actual} ≠ ${expected}`);

function rack(state, bay, ...parts) {
  state.bays[bay] ??= { kind: 'rack', units: [] };
  for (const [part, u, hot = false] of parts) {
    state.bays[bay].units.push({ id: state.nextId++, part, u, hot });
  }
}

function nearFeed() {
  const state = game();
  state.standing = 4;
  rack(state, 0, ['switch1u', 1], ['dense2u', 2], ['dense2u', 4]);
  rack(state, 1, ['pdu1u', 1], ['switch1u', 2], ['switch1u', 3], ['blade10u', 4]);
  return state;
}

// Kills hashing a different seed, starting the RNG at zero, and omitting or misinitializing saved fields.
test('newGame creates the initial JSON state in integer cents', () => {
  assert.deepEqual(game(), {
    v: 1, ...options, rng: 539236185, t: 0, cash: 3000000, rep: 60, standing: 1,
    bays: [{ kind: 'rack', units: [] }, null], upgrades: [], incidents: [], nextId: 1,
    day: { revenue: 0, cost: 0 }, lastDay: 0,
    stats: { peakDay: 0, earned: 0, spent: 0, answered: 0, missed: 0 },
    lowTicks: 0, over: null, log: [],
  });
  assert.equal(core.newGame({ ...options, budget: 'shoestring' }).cash, 1200000);
  assert.equal(core.newGame({ ...options, budget: 'backed' }).cash, 8000000);
});

// Kills accepting inherited catalog keys, coercing input types, and relaxing either seed boundary.
test('newGame rejects unknown sites, budgets, and malformed seeds', () => {
  for (const [field, values] of Object.entries({
    site: ['other', 'constructor', ['mesa']],
    budget: ['other', '__proto__', ['seed']],
    seed: ['', '12345678901234567', 'bad seed', 'bad\n', 7, null],
  })) {
    for (const value of values) assert.equal(core.newGame({ ...options, [field]: value }), null);
  }
  assert.equal(core.newGame({ ...options, seed: '0Z_.-123456789xy' }).seed, '0Z_.-123456789xy');
});

// Kills the wrong mulberry32 transform or increment, hidden RNG state, and unseeded randomness.
// The browser catalog substitutes thresholds either side of the pinned first draw.
test('eligible placements use the saved mulberry32 stream', () => {
  const source = readFileSync(new URL('../../Games/rackrise/rackrise-core.js', import.meta.url), 'utf8');
  assert.doesNotMatch(source, /\bMath\s*\.\s*random\b/);
  const catalogSource = readFileSync(new URL('../../Games/rackrise/rackrise-catalog.js', import.meta.url), 'utf8');
  assert.doesNotMatch(catalogSource, /\bMath\s*\.\s*random\b/);
  function drawAt(placeChance) {
    const window = { RackriseCatalog: {
      ...catalog, THREATS: { ...catalog.THREATS, cable: { ...catalog.THREATS.cable, placeChance } },
    } };
    runInNewContext(source, { window });
    const browserCore = window.RackriseCore;
    const state = browserCore.newGame(options);
    browserCore.place(state, 0, 1, 'switch1u');
    browserCore.place(state, 0, 2, 'node1u');
    assert.equal(state.rng, 539236185);
    browserCore.place(state, 0, 3, 'blank1u');
    assert.equal(state.rng, 2370801998);
    return state;
  }
  const firstDraw = 0.02259098389185965;
  assert.equal(drawAt(firstDraw).incidents.length, 0);
  const faulted = drawAt(firstDraw + 2 ** -32);
  assert.equal(faulted.incidents[0].type, 'cable');
  assert.equal(faulted.incidents[0].unit, 2);
  function stream() {
    const state = game();
    rack(state, 0, ['switch1u', 1], ['node1u', 2], ['node1u', 3]);
    return [4, 5, 6].map((u) => {
      core.place(state, 0, u, 'blank1u');
      return state.rng;
    });
  }
  assert.deepEqual(stream(), stream());
  assert.deepEqual(stream(), [2370801998, 4202367811, 1738966328]);
});

const placementCases = [
  ['over', 'bay', () => {
    const state = game();
    state.over = 'repossessed';
    return [state, 1, 1, 'blank1u'];
  }],
  ['bay', 'part', () => [game(), 1, 1, 'constructor']],
  ['part', 'locked', () => [game(), 0, 1, 'unknown']],
  ['locked', 'fit', () => [game(), 0, 42, 'dense2u']],
  ['fit', 'cash', () => {
    const state = game();
    state.cash = 0;
    return [state, 0, 42, 'store2u'];
  }],
  ['cash', 'rackPower', () => {
    const state = nearFeed();
    state.cash = 0;
    return [state, 0, 6, 'node1u'];
  }],
  ['rackPower', 'feed', () => [nearFeed(), 0, 6, 'node1u']],
  ['feed', 'ports', () => {
    const state = nearFeed();
    state.bays[0].units.shift();
    rack(state, 0, ['pdu1u', 1]);
    return [state, 0, 6, 'store2u'];
  }],
  ['ports', null, () => [game(), 0, 1, 'node1u']],
];

for (const [reason, later, args] of placementCases) {
  // Kills swapping adjacent placement checks, returning the wrong reason, or mutating on refusal.
  test(`placement checks ${reason}${later ? ` before ${later}` : ''}`, () => {
    const [state, ...placement] = args();
    const before = structuredClone(state);
    assert.deepEqual(core.canPlace(state, ...placement), refused(reason));
    assert.deepEqual(core.place(state, ...placement), refused(reason));
    assert.deepEqual(state, before);
  });
}

// Kills ignoring part height, rejecting a unit ending at 42U, and treating fit as a purchase check.
test('lowestFreeU finds the first contiguous span and placement charges the catalog price', () => {
  const state = game();
  rack(state, 0, ['blank1u', 2], ['blank1u', 5]);
  assert.equal(core.lowestFreeU(state, 0, 'store2u'), 3);
  assert.equal(core.lowestFreeU(state, 0, 'node1u'), 1);
  assert.equal(core.lowestFreeU(state, 0, 'dense2u'), 3);
  assert.equal(core.lowestFreeU(state, 1, 'store2u'), 0);
  assert.equal(core.lowestFreeU(state, 0, 'constructor'), 0);
  assert.deepEqual(core.canPlace(state, 0, 4, 'store2u'), refused('fit'));
  assert.deepEqual(core.canPlace(state, 0, 1.5, 'blank1u'), refused('fit'));
  assert.deepEqual(core.canPlace(state, 0, 41, 'ups2u'), { ok: true });
  assert.deepEqual(core.place(state, 0, 41, 'ups2u'), { ok: true, unit: 3 });
  assert.deepEqual(state.bays[0].units.at(-1), { id: 3, part: 'ups2u', u: 41, hot: false });
  assert.equal(state.cash, 2720000);
  state.bays[0].units = Array.from({ length: 42 }, (_, i) => ({ part: 'blank1u', u: i + 1 }));
  assert.equal(core.lowestFreeU(state, 0, 'blank1u'), 0);
});

// Kills removing a required PDU or switch, checking gone before over, and refunding in dollars or full price.
test('sell preserves installed limits and refunds half in cents', () => {
  const state = nearFeed();
  state.upgrades.push('feed2');
  rack(state, 0, ['pdu1u', 6], ['node1u', 7], ['cable1u', 8]);
  const before = structuredClone(state);
  assert.deepEqual(core.sell(state, 8), refused('rackPower'));
  assert.deepEqual(core.sell(state, 1), refused('ports'));
  assert.deepEqual(core.sell(state, 999), refused('gone'));
  assert.deepEqual(state, before);
  assert.deepEqual(core.sell(state, 10), { ok: true, refund: 4500 });
  assert.equal(state.cash, before.cash + 4500);
  assert.ok(!state.bays[0].units.some(({ id }) => id === 10));
  state.over = 'repossessed';
  assert.deepEqual(core.sell(state, 999), refused('over'));
});

// Kills swapping bay checks, paying for a refused cooler, or charging the wrong bay prices.
test('addBay checks over, bay, kind, locked, cash, and feed in order', () => {
  const state = nearFeed();
  state.bays.push(null, null);
  state.upgrades.push('cage4');
  state.over = 'repossessed';
  assert.deepEqual(core.addBay(state, 0, 'unknown'), refused('over'));
  state.over = null;
  assert.deepEqual(core.addBay(state, 0, 'unknown'), refused('bay'));
  state.standing = 1;
  state.cash = 0;
  assert.deepEqual(core.addBay(state, 2, 'unknown'), refused('kind'));
  assert.deepEqual(core.addBay(state, 2, 'cooler'), refused('locked'));
  state.standing = 4;
  const before = structuredClone(state);
  assert.deepEqual(core.addBay(state, 2, 'cooler'), refused('cash'));
  assert.deepEqual(state, before);
  state.cash = 1500000;
  assert.deepEqual(core.addBay(state, 2, 'cooler'), refused('feed'));
  assert.equal(state.cash, 1500000);
  assert.deepEqual(core.addBay(state, 2, 'rack'), { ok: true });
  assert.deepEqual(state.bays[2], { kind: 'rack', units: [] });
  assert.equal(state.cash, 1350000);
  state.upgrades.push('feed2');
  assert.deepEqual(core.addBay(state, 3, 'cooler'), { ok: true });
  assert.deepEqual(state.bays[3], { kind: 'cooler', id: 8 });
  assert.equal(state.cash, 150000);
  assert.equal(state.rng, before.rng);
});

// Kills swapping upgrade checks, borrowing for an upgrade, and forgetting to append new bays.
test('buyUpgrade checks over, id, owned, locked, needs, and cash in order', () => {
  const state = game();
  state.over = 'repossessed';
  assert.deepEqual(core.buyUpgrade(state, 'constructor'), refused('over'));
  state.over = null;
  state.upgrades.push('constructor');
  assert.deepEqual(core.buyUpgrade(state, 'constructor'), refused('id'));
  state.upgrades.pop();
  state.upgrades.push('cage6');
  assert.deepEqual(core.buyUpgrade(state, 'cage6'), refused('owned'));
  state.upgrades.pop();
  state.cash = 799999;
  const before = structuredClone(state);
  assert.deepEqual(core.buyUpgrade(state, 'cage6'), refused('locked'));
  assert.deepEqual(core.buyUpgrade(state, 'feed3'), refused('needs'));
  assert.deepEqual(state, before);
  state.standing = 3;
  assert.deepEqual(core.buyUpgrade(state, 'cage4'), refused('cash'));
  assert.equal(state.cash, 799999);
  state.cash++;
  assert.deepEqual(core.buyUpgrade(state, 'cage4'), { ok: true });
  assert.deepEqual(state.upgrades, ['cage4']);
  assert.deepEqual(state.bays.slice(1), [null, null, null]);
  assert.equal(state.cash, 0);
  assert.equal(state.rng, before.rng);
});

// Kills mixing live and installed watts, omitting PDU/switch capacity, and counting gaps above the top.
// Also kills using position as height in the temperature denominator, omitting containment, or mutating metrics.
test('metrics derives rack load, capacity, ports, gaps and unit temperatures without mutation', () => {
  const state = game();
  rack(state, 0, ['store2u', 4], ['pdu1u', 2], ['switch1u', 1], ['node1u', 6, true]);
  const before = structuredClone(state);
  const result = core.metrics(state);
  assert.deepEqual(state, before);
  const [view] = result.racks;
  assert.equal(view.kw, 0.6);
  assert.equal(view.nameplateKw, 0.9);
  assert.equal(view.capKw, 7);
  assert.equal(view.ports, 48);
  assert.equal(view.portsUsed, 4);
  assert.equal(result.cageKw, 0.6);
  assert.equal(result.cageNameplateKw, 0.9);
  assert.equal(view.gapU, 1);
  assert.deepEqual(view.units.map(({ id }) => id), [3, 2, 1, 4]);
  closeTo(view.inlet, 18 + 0.35 * 0.6 / 5);
  closeTo(view.units[2].temp, view.inlet + 3 * 4 / 42 + 450 / 2 / 100);
  assert.equal(view.units[3].status, 'off');
  state.upgrades.push('containment');
  const [contained] = core.metrics(state).racks;
  closeTo(contained.inlet, 18 + (view.inlet - 18) * 0.4);
  assert.equal(core.place(state, 0, 3, 'blank1u').ok, true);
  const [filled] = core.metrics(state).racks;
  assert.equal(filled.gapU, 0);
  assert.equal(filled.inlet, 18);
});

// Kills omitting above-design derating, reversing the cooling deficit, or including cooler watts as rack heat.
test('metrics raises supply when heat exceeds derated cooling', () => {
  const state = nearFeed();
  state.t = 90 * 24 + 15;
  const view = core.metrics(state);
  assert.equal(view.ambient, 44);
  closeTo(view.heat, 9.75);
  closeTo(view.cooling, 6.56);
  closeTo(view.supply, 18 + 14 * (9.75 - 6.56) / 6.56);
  state.bays.push({ kind: 'cooler', id: state.nextId++ });
  const cooled = core.metrics(state);
  closeTo(cooled.cooling, (8 + 35) * 0.82);
  closeTo(cooled.heat, 9.75);
  closeTo(cooled.cageKw, 11.25);
  assert.equal(cooled.supply, 18);
});
