// Rackrise's cage view: layout, hit-testing and the save envelope, under node:test. Each test names the
// mutation of rackrise-view.js that it kills.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const View = require('../../Games/rackrise/rackrise-view.js');
const Core = require('../../Games/rackrise/rackrise-core.js');

const rack = (units = []) => ({ kind: 'rack', units });
const BAYS = [rack(), { kind: 'cooler', id: 9 }, null, rack([{ id: 1, part: 'store2u', u: 5, hot: false }])];

// Kills: a cooler laid out as wide as a rack, or bays that overlap.
test('bays sit side by side at their real widths', () => {
  const lay = View.layout(BAYS, { scale: 0.5 });
  assert.deepEqual(lay.bays.map((b) => b.kind), ['rack', 'cooler', 'empty', 'rack']);
  assert.deepEqual(lay.bays.map((b) => b.w), [300, 150, 300, 300]);
  for (let i = 1; i < lay.bays.length; i++) {
    assert.equal(lay.bays[i].x, lay.bays[i - 1].x + lay.bays[i - 1].w);
  }
  assert.equal(lay.width, (2 * View.SIDE + 600 + 300 + 600 + 600) * 0.5);
  assert.equal(lay.height, (View.TOP + View.RACK_H + View.FLOOR) * 0.5);
});

// Kills: phone layout showing every bay, or losing the bay's own index.
test('a single-bay layout keeps the bay index', () => {
  const lay = View.layout(BAYS, { scale: 0.6, only: 3 });
  assert.equal(lay.bays.length, 1);
  assert.equal(lay.bays[0].index, 3);
  assert.equal(lay.width, (2 * View.SIDE + 600) * 0.6);
});

// Kills: unit 1 at the top, an off-by-one in the unit grid, or a hit that ignores the scale.
for (const [name, opts] of [['desktop', { scale: 0.31 }], ['phone', { scale: 0.52, only: 3 }]]) {
  test('a click in the middle of a rack unit finds that unit (' + name + ')', () => {
    const lay = View.layout(BAYS, opts);
    const b = lay.bays.find((x) => x.index === 3);
    for (const u of [1, 2, 21, 41, 42]) {
      const r = View.unitRect(b, lay.scale, u, 1);
      assert.deepEqual(View.hitTest(lay, r.x + r.w / 2, r.y + r.h / 2), { bay: 3, kind: 'rack', u }, 'unit ' + u);
    }
    const two = View.unitRect(b, lay.scale, 5, 2);
    assert.equal(View.hitTest(lay, two.x + 2, two.y + two.h - 1).u, 5);
    assert.equal(View.hitTest(lay, two.x + 2, two.y + 1).u, 6);
  });
}

// Kills: treating the posts, the plinth or the top cap as rack units.
test('the frame of a rack is not a unit, and nothing is outside the bays', () => {
  const lay = View.layout(BAYS, { scale: 0.4 });
  const b = lay.bays[0];
  assert.deepEqual(View.hitTest(lay, b.x + 3, b.y + b.h / 2), { bay: 0, kind: 'rack', u: 0 });
  assert.equal(View.hitTest(lay, b.x + b.w / 2, b.y + b.h - 4).u, 0);
  assert.equal(View.hitTest(lay, b.x + b.w / 2, b.y + 4).u, 0);
  assert.equal(View.hitTest(lay, 1, 1), null);
  assert.deepEqual(View.hitTest(lay, lay.bays[1].x + 5, b.y + 50), { bay: 1, kind: 'cooler', u: 0 });
  assert.deepEqual(View.hitTest(lay, lay.bays[2].x + 5, b.y + 50), { bay: 2, kind: 'empty', u: 0 });
});

// Kills: matching only a unit's lowest rack unit.
test('unitAt finds a tall unit from any of its rack units', () => {
  assert.equal(View.unitAt(BAYS[3], 5).id, 1);
  assert.equal(View.unitAt(BAYS[3], 6).id, 1);
  assert.equal(View.unitAt(BAYS[3], 7), null);
  assert.equal(View.unitAt(BAYS[1], 5), null);
  assert.equal(View.unitAt(null, 5), null);
});

// Kills: scaling by the wrong axis.
test('fitScale offers a scale for each axis', () => {
  const fit = View.fitScale(1000, 700, BAYS, null);
  assert.equal(fit.byHeight, 700 / (View.TOP + View.RACK_H + View.FLOOR));
  assert.equal(fit.byWidth, 1000 / (2 * View.SIDE + 2100));
  assert.equal(View.fitScale(390, 700, BAYS, 1).byWidth, 390 / (2 * View.SIDE + 300));
});

// Kills: trusting a save without a time or with a bad state, or giving away days for a time in the future.
test('readEnvelope accepts only a current envelope with a restorable state', () => {
  const now = 1765600000000;
  const state = Core.newGame({ site: 'fjord', budget: 'seed', seed: 'abc' });
  const good = JSON.parse(JSON.stringify({ v: 1, savedAt: now - 5000, sent: 1200.7, state }));
  const env = View.readEnvelope(good, now, Core.restore);
  assert.equal(env.savedAt, now - 5000);
  assert.equal(env.sent, 1200);
  assert.deepEqual(env.state, state);
  assert.notEqual(env.state, good.state);

  for (const bad of [null, 7, 'x', [], {}, { ...good, v: 2 }, { ...good, savedAt: undefined }, { ...good, savedAt: '5' },
    { ...good, savedAt: NaN }, { ...good, savedAt: 0 }, { ...good, state: null },
    { ...good, state: { ...good.state, site: 'moon' } }]) {
    assert.equal(View.readEnvelope(bad, now, Core.restore), null, JSON.stringify(bad)?.slice(0, 60));
  }
  // A clock a few seconds ahead is tolerated, but never credits negative time.
  assert.equal(View.readEnvelope({ ...good, savedAt: now + 2000 }, now, Core.restore).savedAt, now);
  // A clock wound back by an hour keeps the cage and earns nothing: savedAt becomes now.
  assert.equal(View.readEnvelope({ ...good, savedAt: now + 3600000 }, now, Core.restore).savedAt, now);
  assert.equal(View.readEnvelope({ ...good, sent: -5 }, now, Core.restore).sent, 0);
  assert.equal(View.readEnvelope({ ...good, sent: 'x' }, now, Core.restore).sent, 0);
});

// Kills: dropping the sign or the thousands separators.
test('money formats whole dollars', () => {
  assert.equal(View.money(0), '$0');
  assert.equal(View.money(1234.4), '$1,234');
  assert.equal(View.money(1234567.5), '$1,234,568');
  assert.equal(View.money(-987.6), '-$988');
});

test('readOwed keeps only a best day the catalog could have produced', () => {
  // Kills: an edited save sending any score to any board, or a hostile key reaching the SDK call.
  const good = { score: 1325, mode: 'seed', level: 'harbor', seed: 'abc-1' };
  assert.deepEqual(View.readOwed({ owed: { ...good, extra: 1 } }), good);
  for (const bad of [undefined, null, 'x', {}, { owed: null }, { owed: [] }, { owed: { ...good, score: 0 } }, { owed: { ...good, score: 1.5 } },
    { owed: { ...good, score: '1325' } }, { owed: { ...good, score: 50000001 } }, { owed: { ...good, mode: 'toString' } },
    { owed: { ...good, mode: 'rich' } }, { owed: { ...good, level: 'constructor' } }, { owed: { ...good, level: 7 } },
    { owed: { ...good, seed: '' } }, { owed: { ...good, seed: 'x'.repeat(17) } }, { owed: { ...good, seed: '<b>' } }]) {
    assert.equal(View.readOwed(bad), null, JSON.stringify(bad));
  }
});
