// Rackrise balance: a plain-minded bot must be able to play every site, and the top standing must be reachable.
import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const Core = require('../../Games/rackrise/rackrise-core.js');
const { PARTS, SITES, UPGRADES, STANDINGS, RULES } = require('../../Games/rackrise/rackrise-catalog.js');

const SERVERS = ['blade10u', 'gpu4u', 'dense2u', 'store2u', 'node1u'];
const cash = (state) => state.cash / 100;
const racks = (state) => state.bays.map((bay, index) => ({ bay, index })).filter(({ bay }) => bay && bay.kind === 'rack');
const has = (state, part) => racks(state).some(({ bay }) => bay.units.some((unit) => unit.part === part));

/** Buys an upgrade when the bot can pay for it and keep `keep` dollars. */
function upgrade(state, id, keep) {
  if (state.upgrades.includes(id) || cash(state) - UPGRADES[id].price < keep) return false;
  return Core.buyUpgrade(state, id).ok;
}

function put(state, bay, part, keep) {
  if (cash(state) - PARTS[part].price < keep) return { ok: false, reason: 'cash' };
  const u = Core.lowestFreeU(state, bay, part);
  if (!u) return { ok: false, reason: 'fit' };
  const can = Core.canPlace(state, bay, u, part);
  return can.ok ? Core.place(state, bay, u, part) : can;
}

/**
 * One shopping trip, the way a careful beginner would: fix what a refusal names, keep a cushion, never add heat
 * to a hot room. Nothing here reads the incident dice or the future.
 */
function shop(state) {
  const keep = 1500 + 400 * state.standing * state.standing;
  const m = Core.metrics(state);
  const hottest = Math.max(0, ...m.racks.map((rack) => rack.inlet));
  const next = STANDINGS[state.standing + 1];

  // What the next standing asks for besides revenue.
  if (next && next.upsPerServerRack) {
    for (const { bay, index } of racks(state)) {
      if (bay.units.some((unit) => PARTS[unit.part].kind === 'server') && !bay.units.some((unit) => unit.part === 'ups2u')) put(state, index, 'ups2u', keep);
    }
  }
  if (next && next.firewall && !has(state, 'fw1u') && racks(state).length) put(state, racks(state)[0].index, 'fw1u', keep);
  for (const id of (next && next.needs) || []) upgrade(state, id, keep);
  if (state.standing >= 2) { upgrade(state, 'locks', keep + 3000); upgrade(state, 'hands', keep + 6000); }
  upgrade(state, 'monitoring', keep + 4000);

  if (hottest >= 27) {
    // Cool before growing: containment, then a cooler bay, then more room for one.
    if (state.standing >= 3) upgrade(state, 'containment', keep);
    const free = state.bays.indexOf(null);
    if (state.standing >= RULES.coolerStanding && free >= 0 && cash(state) - RULES.coolerPrice >= keep) {
      const added = Core.addBay(state, free, 'cooler');
      if (!added.ok && added.reason === 'feed') nextFeed(state, keep);
    } else if (free < 0) nextCage(state, keep);
    return;
  }

  for (let round = 0; round < 6; round++) {
    const part = SERVERS.find((id) => PARTS[id].standing <= state.standing && cash(state) - PARTS[id].price >= keep);
    if (!part) return;
    let placed = false, reasons = {};
    for (const { index } of racks(state)) {
      const res = put(state, index, part, keep);
      if (res.ok) { placed = true; break; }
      reasons[res.reason] = index;
      if (res.reason === 'ports') { if (put(state, index, 'switch1u', keep).ok) { placed = true; break; } }
      if (res.reason === 'rackPower') { if (put(state, index, 'pdu1u', keep).ok) { placed = true; break; } }
    }
    if (placed) continue;
    if ('feed' in reasons) { if (!nextFeed(state, keep)) return; continue; }
    // Every rack is full, or there is none: open a bay, or a bigger cage.
    const free = state.bays.indexOf(null);
    if (free >= 0 && cash(state) - RULES.rackPrice >= keep) { if (!Core.addBay(state, free, 'rack').ok) return; continue; }
    if (free < 0 && !nextCage(state, keep)) return;
    if (free >= 0) return;
  }
}

function nextFeed(state, keep) {
  return ['feed2', 'feed3', 'feed4', 'feed5'].some((id) => !state.upgrades.includes(id) && upgrade(state, id, keep));
}
function nextCage(state, keep) {
  return ['cage4', 'cage6', 'cage8'].some((id) => !state.upgrades.includes(id) && upgrade(state, id, keep));
}

/** Answers every open alert with its cheapest response it can pay for. */
function answer(state) {
  for (const incident of [...state.incidents]) {
    const options = Core.responses(state, incident.id).sort((a, b) => a.price - b.price);
    if (options.length && (options[0].price === 0 || cash(state) >= options[0].price)) Core.respond(state, incident.id, options[0].id);
  }
}

function play(site, budget, seed, days) {
  const state = Core.newGame({ site, budget, seed });
  let reached = { 1: 0 };
  for (let tick = 0; tick < days * 24 && !state.over; tick++) {
    if (tick % 4 === 0) { answer(state); }
    if (tick % 12 === 0) { shop(state); }
    Core.tick(state);
    if (!reached[state.standing]) reached[state.standing] = Math.ceil(state.t / 24);
  }
  return { state, reached };
}

const SEEDS = ['alpha', 'bravo', 'charlie', 'delta', 'echo'];

for (const site of Object.keys(SITES)) {
  test(`${site}: the bot reaches Cage within 90 days on the seed budget and is never repossessed in 300`, () => {
    // Kills: a site whose rent, power price or weather makes the opening unwinnable for ordinary play.
    for (const seed of SEEDS) {
      const { state, reached } = play(site, 'seed', seed, 300);
      assert.ok(!state.over, `${site}/${seed} was repossessed on day ${Math.ceil(state.t / 24)}`);
      assert.ok(reached[2] && reached[2] <= 90, `${site}/${seed} reached Cage on day ${reached[2] || 'never'}`);
      assert.ok(state.stats.peakDay >= STANDINGS[2].revenue, `${site}/${seed} peaked at ${state.stats.peakDay}`);
    }
  });
}

test('harbor on a shoestring: the bot stays solvent for 120 days and its best day grows', () => {
  // Kills: the hard start being a dead end rather than a slow one.
  for (const seed of SEEDS) {
    const early = play('harbor', 'shoestring', seed, 20).state.stats.peakDay;
    const { state } = play('harbor', 'shoestring', seed, 120);
    assert.ok(!state.over, `${seed} was repossessed on day ${Math.ceil(state.t / 24)}`);
    assert.ok(state.stats.peakDay > early && state.stats.peakDay >= 600, `${seed}: day 20 ${early}, day 120 ${state.stats.peakDay}`);
  }
});

/** A full Campus cage: five racks of three blade chassis each, three coolers. */
function campus(site) {
  const state = Core.newGame({ site, budget: 'backed', seed: 'campus' });
  state.cash = 5e9;
  state.standing = 5;
  state.rep = STANDINGS[5].rep;
  for (const id of Object.keys(UPGRADES)) assert.deepEqual(Core.buyUpgrade(state, id), { ok: true }, id);
  assert.equal(state.bays.length, 8);
  for (let bay = 0; bay < 8; bay++) {
    if (bay >= 5) { assert.deepEqual(Core.addBay(state, bay, 'cooler'), { ok: true }); continue; }
    if (!state.bays[bay]) assert.deepEqual(Core.addBay(state, bay, 'rack'), { ok: true });
    const order = ['switch1u', 'pdu1u', 'pdu1u', 'pdu1u', 'pdu1u', 'pdu1u', 'ups2u', 'blade10u', 'blade10u', 'blade10u', 'blank1u', 'blank1u', 'blank1u', 'blank1u'];
    for (const part of order) {
      const res = Core.place(state, bay, Core.lowestFreeU(state, bay, part), part);
      assert.equal(res.ok, true, `${part} in bay ${bay}: ${res.reason}`);
    }
  }
  state.incidents = [];   // a cable knocked loose while building is not what this measures
  return state;
}

for (const site of Object.keys(SITES)) {
  test(`${site}: a full Campus cage earns the Campus revenue at mean ambient with nothing throttled`, () => {
    // Kills: a top standing no cage can reach (plan review R01), or one that only a cold site can cool.
    const state = campus(site);
    let m = Core.metrics(state);
    for (let t = 0; t < 24 * 400 && Math.abs(m.ambient - SITES[site].mean) > 0.25; t++) { state.t = t; m = Core.metrics(state); }
    assert.ok(Math.abs(m.ambient - SITES[site].mean) <= 0.25, `no hour near the mean: ${m.ambient}`);
    const units = m.racks.flatMap((rack) => rack.units);
    assert.deepEqual(units.filter((unit) => unit.status !== 'ok').map((unit) => unit.status + ':' + unit.why), []);
    assert.ok(m.revenueDay >= STANDINGS[5].revenue, `${site} earns ${m.revenueDay} a day`);
    assert.ok(m.cageNameplateKw <= m.feedKw, `${m.cageNameplateKw} kW on a ${m.feedKw} kW feed`);
  });
}
