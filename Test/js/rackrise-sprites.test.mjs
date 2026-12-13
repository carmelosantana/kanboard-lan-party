// Rackrise art: every part the catalog sells has a Blender sprite of the right size, with its LEDs inside it,
// and the whole game stays small. Each test names the mistake it catches.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { existsSync, readdirSync, statSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const require = createRequire(import.meta.url);
const GAME = fileURLToPath(new URL('../../Games/rackrise/', import.meta.url));
const Catalog = require('../../Games/rackrise/rackrise-catalog.js');
const Sprites = require('../../Games/rackrise/rackrise-sprites.js');

const U_MM = 44.45, PANEL_MM = 482.6;

// Catches: a part added to the catalog with no art, or art left behind for a part that was removed.
test('there is one sprite per catalog part, plus the rack and the cooler', () => {
  assert.deepEqual(Object.keys(Sprites.parts).sort(), [...Object.keys(Catalog.PARTS), 'rack', 'cooler'].sort());
});

// Catches: a sprite rendered at the wrong height for its rack units, or at another scale.
test('a unit sprite is round(mm x scale) pixels each way', () => {
  for (const [id, part] of Object.entries(Catalog.PARTS)) {
    const s = Sprites.parts[id];
    assert.equal(s.scale, 2, id);
    assert.equal(s.w, Math.round(PANEL_MM * s.scale), id + ' width');
    assert.equal(s.h, Math.round(part.u * U_MM * s.scale), id + ' height');
  }
  assert.deepEqual([Sprites.parts.rack.w, Sprites.parts.rack.h, Sprites.parts.rack.scale], [600, 2000, 1]);
  assert.deepEqual([Sprites.parts.cooler.w, Sprites.parts.cooler.h, Sprites.parts.cooler.scale], [300, 2000, 1]);
});

// Catches: a renamed or missing image, and an image too heavy for a game that loads fifteen of them.
test('every sprite file exists and weighs at most 150 KB', () => {
  for (const [id, s] of Object.entries(Sprites.parts)) {
    assert.match(s.file, /^parts\/[a-z0-9]+\.webp$/, id);
    const file = path.join(GAME, s.file);
    assert.ok(existsSync(file), s.file + ' is missing');
    assert.ok(statSync(file).size <= 150 * 1024, s.file + ' is ' + statSync(file).size + ' bytes');
  }
});

// Catches: an LED exported in millimetres, mirrored, or with a role the page cannot light.
test('LEDs lie inside their sprite and use known roles', () => {
  const roles = new Set(['power', 'status', 'act', 'link', 'bay', 'fault', 'screen']);
  for (const [id, s] of Object.entries(Sprites.parts)) {
    for (const led of s.leds) {
      assert.ok(roles.has(led.role), id + ' role ' + led.role);
      assert.ok(led.x - led.w / 2 >= 0 && led.x + led.w / 2 <= s.w, id + ' LED x ' + led.x);
      assert.ok(led.y - led.h / 2 >= 0 && led.y + led.h / 2 <= s.h, id + ' LED y ' + led.y);
    }
  }
  // Every powered part shows that it is on.
  for (const [id, part] of Object.entries(Catalog.PARTS)) {
    if (part.watts > 0) { assert.ok(Sprites.parts[id].leds.length > 0, id + ' has no LED'); }
  }
});

// Catches: the rack's unit grid drifting from the 19 in standard the unit sprites are drawn to.
test('the rack records where its units go', () => {
  const meta = Sprites.parts.rack.meta;
  assert.equal(meta.units, Catalog.RULES.rackU);
  assert.equal(meta.u, U_MM);
  assert.ok(Math.abs(meta.openX - (600 - PANEL_MM) / 2) < 1e-9);
});

// Catches: art growing past what a launcher game should cost to load.
test('the game folder stays under 2 MB', () => {
  let total = 0;
  const walk = (dir) => {
    for (const name of readdirSync(dir, { withFileTypes: true })) {
      const full = path.join(dir, name.name);
      if (name.isDirectory()) { walk(full); } else { total += statSync(full).size; }
    }
  };
  walk(GAME);
  assert.ok(total <= 2 * 1024 * 1024, 'folder is ' + total + ' bytes');
});
