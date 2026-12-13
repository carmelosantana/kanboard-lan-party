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

const quietTick = (state) => core.tick(state, { quiet: true });

// Kills shifting the daily or seasonal phase and settling power at the next hour.
test('tick settles the ambient temperature of the current hour', () => {
  const state = core.newGame({ ...options, site: 'harbor' });
  rack(state, 0, ['switch1u', 1], ['node1u', 2]);
  for (const [t, ambient] of [[3, 13], [9, 17], [15, 21], [90 * 24 + 15, 30], [270 * 24 + 3, 4]]) {
    state.t = t;
    closeTo(core.metrics(state).ambient, ambient);
  }
  state.t = 9;
  assert.equal(quietTick(state), state);
  assert.equal(state.day.cost, 998);
  assert.equal(state.t, 10);
});

// Kills ignoring the site price or the reputation multiplier, and changing reputation before revenue.
test('tick credits one node in integer cents at every site and both reputation levels', () => {
  for (const [site, at60, at100] of [
    ['fjord', 446, 531], ['harbor', 656, 781], ['mesa', 525, 625], ['prairie', 499, 594],
  ]) {
    for (const [rep, expected] of [[60, at60], [100, at100]]) {
      const state = core.newGame({ ...options, site });
      state.rep = rep;
      rack(state, 0, ['switch1u', 1], ['node1u', 2]);
      quietTick(state);
      assert.equal(state.day.revenue, expected, site);
      assert.equal(state.stats.earned, expected, site);
    }
  }
  const state = core.newGame({ ...options, site: 'harbor' });
  state.rep = 99.99;
  rack(state, 0, ['switch1u', 1], ['blade10u', 2], ['pdu1u', 12]);
  quietTick(state);
  assert.equal(state.day.revenue, 38540);
  assert.equal(state.rep, 100);
});

// Kills rounding per day, updating the peak mid-day, and closing a day a tick early or late.
test('rollovers at ticks 24 and 48 record the completed day and preserve the peak', () => {
  const state = core.newGame({ ...options, site: 'harbor' });
  state.rep = 100;
  rack(state, 0, ['switch1u', 1], ['store2u', 2], ['dense2u', 4]);
  quietTick(state);
  assert.equal(state.t, 1);
  assert.equal(state.day.revenue, 5521);
  assert.equal(state.stats.peakDay, 0);
  for (let i = 1; i < 23; i++) quietTick(state);
  assert.equal(state.t, 23);
  assert.equal(state.day.revenue, 126983);
  assert.equal(state.stats.peakDay, 0);
  assert.equal(state.lastDay, 0);
  quietTick(state);
  assert.equal(state.t, 24);
  assert.equal(state.stats.earned, 132504);
  assert.equal(state.lastDay, 132504);
  assert.equal(state.stats.peakDay, 1325);
  assert.deepEqual(state.day, { revenue: 0, cost: 0 });

  state.bays[0].units.length = 0;
  for (let i = 0; i < 23; i++) quietTick(state);
  assert.equal(state.t, 47);
  assert.equal(state.lastDay, 132504);
  quietTick(state);
  assert.equal(state.t, 48);
  assert.equal(state.lastDay, 0);
  assert.equal(state.stats.peakDay, 1325);
  assert.deepEqual(state.day, { revenue: 0, cost: 0 });
});

// Kills using a strict comparison at 35 °C, missing the throttling discount, or rounding per server.
test('a GPU at exactly 35 °C earns half its normal revenue', () => {
  const state = core.newGame({ ...options, site: 'fjord' });
  state.rep = 62;
  rack(state, 0, ['switch1u', 1], ['store2u', 2], ['dense2u', 4], ['pdu1u', 6], ['gpu4u', 35]);
  for (let u = 7; u <= 14; u++) rack(state, 0, ['blank1u', u]);
  const gpu = core.metrics(state).racks[0].units.at(-1);
  assert.equal(gpu.temp, 35);
  assert.equal(gpu.status, 'throttled');
  quietTick(state);
  assert.equal(state.day.revenue, 7538);
  assert.equal(state.bays[0].units[4].hot, false);
});

// Kills ignoring exactly 42 °C, settling with the new latch or reputation, and charging the latch penalty twice.
test('the 42 °C latch cuts service on the next tick and releases for the tick after a cool inlet', () => {
  const state = core.newGame({ ...options, site: 'fjord' });
  state.rep = 100;
  rack(state, 0, ['switch1u', 1], ['blade10u', 2], ['node1u', 12], ['kvm1u', 13], ['kvm1u', 14], ['gpu4u', 35]);
  const gpu = state.bays[0].units.at(-1);
  rack(state, 0, ['pdu1u', 39], ['pdu1u', 40]);
  state.upgrades.push('feed2');
  assert.equal(core.metrics(state).racks[0].units[5].temp, 42);
  quietTick(state);
  assert.equal(gpu.hot, true);
  assert.equal(state.day.revenue, 18505);
  closeTo(state.rep, 98.02);

  // Dust and extra heat keep the inlet over the release threshold for this tick.
  state.incidents.push({ type: 'dust' });
  rack(state, 1, ['switch1u', 1], ['blade10u', 2], ['pdu1u', 12]);
  assert.ok(core.metrics(state).racks[0].inlet >= 30);
  quietTick(state);
  assert.equal(gpu.hot, true);
  closeTo(state.rep, 97.52);

  state.incidents.length = 0;
  state.bays[1] = null;
  const before = state.day.revenue;
  assert.ok(core.metrics(state).racks[0].inlet < 30);
  quietTick(state);
  assert.equal(gpu.hot, false);
  assert.equal(state.day.revenue - before, 26474);
  assert.equal(core.metrics(state).racks[0].units[5].status, 'throttled');
});

// Kills changing the cost line order, billing null bays, ignoring patch discounts or fees, and rounding each line.
test('power, filled bay rent, ports and upgrade fees are charged in one rounded sum', () => {
  const state = game();
  state.t = 9;
  state.upgrades.push('hands', 'generator', 'noc', 'cage4');
  state.bays.push(null, null);
  rack(state, 0, ['switch1u', 1], ['node1u', 2]);
  const before = state.cash;
  for (const [rent, ports, expected] of [[60, 4, 2181], [60, 2, 2173], [120, 2, 2423]]) {
    const { lines } = core.metrics(state);
    assert.deepEqual(Object.keys(lines), ['power', 'rent', 'ports', 'upgrades']);
    closeTo(lines.power, 59.535);
    closeTo(lines.rent, rent);
    closeTo(lines.ports, ports);
    closeTo(lines.upgrades, 400);
    const spent = state.stats.spent;
    quietTick(state);
    assert.equal(state.stats.spent - spent, expected);
    if (ports === 4) rack(state, 0, ['patch1u', 3]);
    if (rent === 60 && ports === 2) rack(state, 2);
    state.t = 9;
  }
  assert.equal(state.day.cost, 6777);
  assert.equal(state.cash, before + state.day.revenue - state.day.cost);
});

// Kills rewarding an empty rack, using a flat outage penalty, or omitting either reputation clamp.
test('reputation follows the online fraction and remains in the range 0–100', () => {
  const state = game();
  quietTick(state);
  assert.equal(state.rep, 60);
  rack(state, 0, ['switch1u', 1], ['node1u', 2], ['node1u', 3], ['node1u', 4]);
  quietTick(state);
  closeTo(state.rep, 60.02);
  state.incidents.push({ type: 'psu', unit: 3 }, { type: 'psu', unit: 4 });
  quietTick(state);
  closeTo(state.rep, 60.02 - 2 * (1 - 1 / 3));
  state.rep = 0.5;
  quietTick(state);
  assert.equal(state.rep, 0);
  state.rep = 99.99;
  state.incidents.length = 0;
  quietTick(state);
  assert.equal(state.rep, 100);
});

// Kills checking yesterday's revenue or lifetime earnings, moving only one step, and demoting a standing.
test('standing can rise multiple steps on a qualifying day and never drops', () => {
  const state = game();
  state.rep = 80;
  rack(state, 0, ['switch1u', 1], ['node1u', 2], ['ups2u', 3], ['fw1u', 5]);
  state.t = 22;
  state.day.revenue = 799000;
  quietTick(state);
  assert.equal(state.standing, 1);
  assert.equal(state.lastDay, 0);
  quietTick(state);
  assert.equal(state.lastDay, 800150);
  assert.equal(state.standing, 3);
  state.rep = 1;
  state.t = 47;
  quietTick(state);
  assert.equal(state.standing, 3);

  const weak = game();
  weak.rep = 100;
  weak.t = 23;
  weak.lastDay = weak.stats.earned = 10000000;
  quietTick(weak);
  assert.equal(weak.standing, 1);
  assert.equal(weak.lastDay, 0);
});

// Kills counting the exact credit boundary as low, ending one tick early or late, or continuing after repossession.
test('72 consecutive ticks below credit end the game and advance reports only completed ticks', () => {
  const state = game();
  state.cash = -1000001;
  quietTick(state);
  assert.equal(state.lowTicks, 1);
  state.cash = -999750;
  quietTick(state);
  assert.equal(state.cash, -1000000);
  assert.equal(state.lowTicks, 0);
  for (let i = 0; i < 71; i++) quietTick(state);
  assert.equal(state.lowTicks, 71);
  assert.equal(state.over, null);
  assert.deepEqual(core.advance(state, 10, { quiet: true }), {
    ticks: 1, revenue: 0, cost: 2.5, incidents: [], standing: 1,
  });
  assert.equal(state.lowTicks, 72);
  assert.equal(state.t, 74);
  assert.equal(state.over, 'repossessed');
  const before = structuredClone(state);
  assert.equal(quietTick(state), state);
  assert.deepEqual(core.advance(state, 5, { quiet: true }), {
    ticks: 0, revenue: 0, cost: 0, incidents: [], standing: 1,
  });
  for (const [action, args] of [
    ['canPlace', [1, 1, 'missing']], ['place', [1, 1, 'missing']], ['sell', [0]],
    ['addBay', [0, 'unknown']], ['buyUpgrade', ['unknown']],
  ]) {
    assert.deepEqual(core[action](state, ...args), refused('over'));
  }
  assert.deepEqual(state, before);
});

// Kills rounding elapsed time up, coercing non-numbers, accepting infinities, and an off-by-one away cap.
test('awayTicks counts whole ticks from positive finite elapsed milliseconds', () => {
  for (const value of [-1250, 0, NaN, Infinity, '1250', null, undefined, {}]) {
    assert.equal(core.awayTicks(value), 0);
  }
  assert.equal(core.awayTicks(1249), 0);
  assert.equal(core.awayTicks(1250), 1);
  assert.equal(core.awayTicks(3599999), 2879);
  assert.equal(core.awayTicks(3600000), 2880);
  assert.equal(core.awayTicks(3601250), 2880);
});

// Kills returning cents, halving after hourly rounding, halving with hands, or applying it to costs.
test('advance reports dollars and halves each away tick before rounding unless hands is owned', () => {
  for (const [away, hands, revenue, cost] of [
    [false, false, 15.62, 19.91], [true, false, 7.80, 19.91], [true, true, 15.62, 27.41],
  ]) {
    const state = core.newGame({ ...options, site: 'harbor' });
    state.rep = 99.85;
    state.t = 8;
    rack(state, 0, ['switch1u', 1], ['node1u', 2]);
    if (hands) state.upgrades.push('hands');
    assert.deepEqual(core.advance(state, 2, { away, quiet: true }), {
      ticks: 2, revenue, cost, incidents: [], standing: 1,
    });
    assert.equal(state.stats.earned, Math.round(revenue * 100));
    assert.equal(state.stats.spent, Math.round(cost * 100));
    assert.equal(state.t, 10);
  }
});

// Kills using current revenue as the score, returning an uncapped peak, or modifying the peak when scoring.
test('score reads the best whole-dollar day up to the score cap', () => {
  const state = game();
  state.day.revenue = 100000000;
  state.stats.peakDay = 1325;
  assert.equal(core.score(state), 1325);
  state.stats.peakDay = catalog.RULES.scoreMax + 1;
  assert.equal(core.score(state), 50000000);
  assert.equal(state.stats.peakDay, 50000001);
});
