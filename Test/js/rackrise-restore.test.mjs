import assert from 'node:assert/strict';
import test from 'node:test';
import core from '../../Games/rackrise/rackrise-core.js';

const jsonCopy = (value) => JSON.parse(JSON.stringify(value));
const game = () => core.newGame({ site: 'mesa', budget: 'backed', seed: 'rackrise' });

function install(state, bay, u, part) {
  const result = core.place(state, bay, u, part);
  assert.equal(result.ok, true);
  return result.unit;
}

function validSave() {
  const state = game();
  state.standing = 2;
  assert.equal(core.buyUpgrade(state, 'cage4').ok, true);
  assert.equal(core.buyUpgrade(state, 'feed2').ok, true);
  assert.equal(core.buyUpgrade(state, 'feed3').ok, true);
  assert.equal(core.addBay(state, 1, 'cooler').ok, true);
  install(state, 0, 1, 'switch1u');
  const unit = install(state, 0, 2, 'store2u');
  install(state, 0, 4, 'blank1u');
  assert.ok(core.startIncident(state, 'drive', { bay: 0, unit }));
  assert.ok(core.startIncident(state, 'cooler', { bay: 1, unit: state.bays[1].id }));
  assert.ok(core.startIncident(state, 'outage'));
  state.t = 1;
  state.log.push({ t: 0, text: 'Cage opened.' });
  return jsonCopy(state);
}

// Kills restoring a fresh game, omitting saved fields, or changing the RNG or incident order.
test('a purchased cage with open incidents resumes the same seeded simulation', () => {
  const state = game();
  assert.equal(core.buyUpgrade(state, 'feed2').ok, true);
  assert.equal(core.buyUpgrade(state, 'monitoring').ok, true);
  install(state, 0, 1, 'switch1u');
  install(state, 0, 2, 'cable1u');
  install(state, 0, 3, 'store2u');
  assert.equal(core.advance(state, 500).ticks, 500);
  assert.ok(state.incidents.length > 0);
  const restored = core.restore(jsonCopy(state));
  assert.deepEqual(restored, state);
  for (let i = 0; i < 200; i++) {
    core.tick(state);
    core.tick(restored);
    assert.deepEqual(restored, state);
  }
  assert.equal(restored.t, 700);
});

// Kills rejecting valid endpoints or treating all numeric fields as unsigned integers.
test('save validation accepts inclusive limits and signed cents', () => {
  const save = validSave();
  Object.assign(save, { seed: 'A0_.-abcdefghijk', rng: 4294967295, t: 1e9, nextId: 1e9,
    cash: -1e13, rep: 0.5, standing: 5, lastDay: 1e13, lowTicks: 1e9, over: 'repossessed' });
  save.stats = { peakDay: 50000000, earned: 1e13, spent: -1e13, answered: 1e9, missed: 1e9 };
  save.incidents[2].cover[0] = 1000;
  assert.deepEqual(core.restore(save), save);
  Object.assign(save, { seed: 'a', rng: 0, rep: 100, standing: 1 });
  assert.deepEqual(core.restore(save), save);
});

// Kills treating a missing or non-record save as an empty new game.
test('restore rejects non-record saves', () => {
  for (const value of [null, undefined, [], 1, '{}']) assert.equal(core.restore(value), null);
});

const cases = [
  ['version', 'v', '1'],
  ['site', 'site', 'constructor'],
  ['budget', 'budget', '__proto__'],
  ['seed type', 'seed', 123],
  ['seed alphabet', 'seed', 'bad seed'],
  ['seed trailing newline', 'seed', 'rackrise\n'],
  ['seed minimum length', 'seed', ''],
  ['seed maximum length', 'seed', 'a'.repeat(17)],
  ['RNG lower bound', 'rng', -1],
  ['RNG upper bound', 'rng', 4294967296],
  ['RNG integer', 'rng', 1.5],
  ['peak lower bound', 'stats.peakDay', -1],
  ['peak upper bound', 'stats.peakDay', 50000001],
  ['peak integer', 'stats.peakDay', 0.5],
  ['reputation lower bound', 'rep', -0.01],
  ['reputation upper bound', 'rep', 100.01],
  ['reputation finiteness', 'rep', NaN],
  ['standing lower bound', 'standing', 0],
  ['standing upper bound', 'standing', 6],
  ['standing integer', 'standing', 2.5],
  ['day record', 'day', null],
  ['stats record', 'stats', null],
  ['upgrade array', 'upgrades', {}],
  ['known upgrade', 'upgrades.3', 'constructor'],
  ['unique upgrade', 'upgrades.2', 'feed2'],
  ['upgrade prerequisite', 'upgrades.1', 'monitoring'],
  ['bay array', 'bays', { ...validSave().bays, length: 4 }],
  ['cage bay count', 'bays', [...validSave().bays, null]],
  ['bay kind', 'bays.3', { kind: 'shelf' }],
  ['rack unit array', 'bays.0.units', { ...validSave().bays[0].units, length: 3 }],
  ['unit record', 'bays.0.units.1', null],
  // The array coerces to a valid catalog key if the known-part check is removed.
  ['known part', 'bays.0.units.0.part', ['switch1u']],
  ['unit position lower bound', 'bays.0.units.0.u', 0],
  ['unit position integer', 'bays.0.units.0.u', 1.5],
  ['part height above 42U', 'bays.0.units.1.u', 42],
  ['unit overlap', 'bays.0.units.0.u', 3],
  ['thermal latch boolean', 'bays.0.units.0.hot', 0],
  ['unit id lower bound', 'bays.0.units.0.id', 0],
  ['cooler id required', 'bays.1.id', undefined],
  ['duplicate unit ids', 'bays.0.units.0.id', validSave().bays[0].units[2].id],
  ['id shared with a cooler', 'bays.0.units.0.id', validSave().bays[1].id],
  ['id shared with an incident', 'bays.0.units.0.id', validSave().incidents[0].id],
  ['id strictly below nextId', 'bays.0.units.0.id', validSave().nextId],
  ['id integer', 'bays.0.units.0.id', 1.5],
  ['incident array', 'incidents', {}],
  ['incident record', 'incidents.0', null],
  ['known incident', 'incidents.0.type', 'constructor'],
  ['incident stage range', 'incidents.0.stage', 3],
  ['incident stage integer', 'incidents.0.stage', 1.5],
  ['stage two availability', 'incidents.2.stage', 2],
  ['target must be in a rack', 'incidents.0.bay', 3],
  ['target must exist', 'incidents.0.unit', 999],
  ['target must support drives', 'incidents.0.unit', validSave().bays[0].units[0].id],
  ['cooler target bay', 'incidents.1.bay', 0],
  ['cooler target id', 'incidents.1.unit', 999],
  ['site-wide incident bay', 'incidents.2.bay', 0],
  ['site-wide incident unit', 'incidents.2.unit', 1],
  ['incident start order', 'incidents.0.t0', 1],
  ['incident stage start order', 'incidents.0.since', 2],
  ['incident start integer', 'incidents.0.t0', -0.5],
  ['incident stage start integer', 'incidents.0.since', 0.5],
  ['required end', 'incidents.2.until', null],
  ['unexpected end', 'incidents.0.until', 20],
  ['end integer', 'incidents.2.until', 2.5],
  ['required deadline', 'incidents.0.deadline', null],
  ['unexpected deadline', 'incidents.2.deadline', 20],
  ['deadline integer', 'incidents.0.deadline', 2 ** 53],
  ['outage cover array', 'incidents.2.cover', null],
  ['outage cover bay count', 'incidents.2.cover', [0, 0, 0]],
  ['outage cover minimum', 'incidents.2.cover.0', -1],
  ['outage cover maximum', 'incidents.2.cover.0', 1001],
  ['outage cover integer', 'incidents.2.cover.0', Infinity],
  ['non-outage cover null', 'incidents.0.cover', [0, 0, 0, 0]],
  ['log array', 'log', {}],
  ['log record', 'log.0', null],
  ['log tick integer', 'log.0.t', -0],
  ['log text type', 'log.0.text', ['text']],
  ['log text length', 'log.0.text', 'x'.repeat(161)],
  ['game over enum', 'over', 'finished'],
];

for (const path of ['t', 'nextId', 'lowTicks', 'stats.answered', 'stats.missed']) {
  for (const value of [2 ** 53, 1e9 + 1, -1, 1.5, NaN, Infinity, -0]) {
    cases.push([`${path} range and integer (${Object.is(value, -0) ? '-0' : value})`, path, value]);
  }
}
for (const path of ['cash', 'day.revenue', 'day.cost', 'lastDay', 'stats.earned', 'stats.spent']) {
  for (const value of [1e13 + 1, -1e13 - 1, 0.5, -0]) {
    cases.push([`${path} range and integer (${Object.is(value, -0) ? '-0' : value})`, path, value]);
  }
}
for (const path of ['rng', 'standing', 'stats.peakDay', 'incidents.0.bay', 'incidents.0.t0',
  'incidents.0.since', 'incidents.2.until', 'incidents.0.deadline', 'incidents.2.cover.0']) {
  cases.push([`${path} negative zero`, path, -0]);
}

for (const [rule, path, value] of cases) {
  // Kills omitting this validation rule while every other save field remains valid.
  test(`restore rejects invalid ${rule}`, () => {
    const save = validSave();
    const keys = path.split('.');
    const key = keys.pop();
    const parent = keys.reduce((object, name) => object[name], save);
    parent[key] = value;
    assert.equal(core.restore(save), null);
  });
}

// Kills requiring a deadline on stage two or accepting a deadline after escalation.
test('stage two incidents must have no deadline', () => {
  const save = validSave();
  save.t = 48;
  Object.assign(save.incidents[0], { stage: 2, since: 48, deadline: null });
  assert.deepEqual(core.restore(save), save);
  save.incidents[0].deadline = 48;
  assert.equal(core.restore(save), null);
});

function fullCage() {
  const state = game();
  state.standing = 4;
  state.cash = 50000000;
  for (const upgrade of ['feed2', 'feed3', 'feed4', 'cage4', 'cage6', 'cage8']) {
    assert.equal(core.buyUpgrade(state, upgrade).ok, true);
  }
  for (let bay = 0; bay < 8; bay++) {
    if (bay > 0) assert.equal(core.addBay(state, bay, 'rack').ok, true);
    install(state, bay, 1, 'switch1u');
    const unit = install(state, bay, 2, 'node1u');
    install(state, bay, 3, 'cable1u');
    for (let u = 4; u <= 42; u++) install(state, bay, u, 'blank1u');
    // Populate the save format's incident limit independently of incident generation's alert cap.
    for (const [type, deadline] of [['fan', 72], ['psu', null]]) {
      state.incidents.push({ id: state.nextId++, type, bay, unit, t0: 0, since: 0,
        until: null, deadline, stage: 1, cover: null });
    }
  }
  state.log = Array.from({ length: 40 }, () => ({ t: 0, text: '界'.repeat(160) }));
  return state;
}

// Kills off-by-one limits and retaining oversized fields in a legal full-cage save.
test('a full cage fits in 60000 bytes and restores', () => {
  const json = JSON.stringify(fullCage());
  assert.ok(Buffer.byteLength(json, 'utf8') < 60000);
  const save = JSON.parse(json);
  const restored = core.restore(save);
  assert.deepEqual(restored, save);
  assert.ok(Buffer.byteLength(JSON.stringify(restored), 'utf8') < 60000);
});

for (const [field, violate] of [
  ['17 incidents', (save) => {
    save.incidents.push({ id: save.nextId++, type: 'dust', bay: null, unit: null, t0: 0, since: 0,
      until: null, deadline: null, stage: 1, cover: null });
  }],
  ['41 log lines', (save) => save.log.push({ t: 0, text: 'Another line' })],
]) {
  // Kills accepting a collection beyond its cap.
  test(`restore rejects ${field}`, () => {
    const save = fullCage();
    violate(save);
    assert.equal(core.restore(save), null);
  });
}

// Kills omitting the unit count cap even when the separate overlap check would also reject 43 units.
test('restore rejects 43 units before inspecting the extra entry', () => {
  const save = fullCage();
  let inspected = false;
  Object.defineProperty(save.bays[0].units, 42, { get() {
    inspected = true;
    return { id: save.nextId - 1, part: 'blank1u', u: 42, hot: false };
  } });
  assert.equal(core.restore(save), null);
  assert.equal(inspected, false);
});

function addUnknowns(value) {
  if (!value || typeof value !== 'object') return;
  for (const child of Object.values(value)) addUnknowns(child);
  Object.defineProperties(value, Object.getOwnPropertyDescriptors(
    JSON.parse('{"extra":true,"__proto__":{"polluted":true},"constructor":{"prototype":{"polluted":true}}}')
  ));
  Object.freeze(value);
}

function assertDetached(restored, original) {
  if (!restored || typeof restored !== 'object') return;
  assert.notEqual(restored, original);
  assert.equal(Object.getPrototypeOf(restored), Array.isArray(restored) ? Array.prototype : Object.prototype);
  for (const [key, child] of Object.entries(restored)) assertDetached(child, original[key]);
}

// Kills returning the argument, copying record keys with spread, sharing nested objects, or editing the input.
test('restore drops unknown keys at every level and rebuilds all containers', () => {
  const save = validSave();
  const expected = jsonCopy(save);
  addUnknowns(save);
  const before = JSON.stringify(save);
  const restored = core.restore(save);
  assert.deepEqual(restored, expected);
  assertDetached(restored, save);
  assert.equal(JSON.stringify(save), before);
  assert.equal(Object.hasOwn(Object.prototype, 'polluted'), false);
});
