import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const require = createRequire(import.meta.url);
const catalogPath = '../../Games/rackrise/rackrise-catalog.js';
const catalog = require(catalogPath);

function assertRows(table, columns, rows) {
  assert.deepEqual(Object.keys(table), rows.map(([id]) => String(id)));
  for (const [id, ...values] of rows) {
    const record = Object.fromEntries(columns.map((key, index) => [key, values[index]]));
    assert.deepEqual(table[id], { ...record, ...values[columns.length] }, String(id));
  }
}

test('parts match the hardware table', () => {
  // Kills changed prices, missing extras, and omitted or renamed parts.
  assertRows(catalog.PARTS, ['name', 'u', 'kind', 'price', 'watts', 'revenue', 'ports', 'standing'], [
    ['node1u', 'Compute node', 1, 'server', 2400, 300, 150, 2, 1],
    ['store2u', 'Storage server', 2, 'server', 5500, 450, 300, 2, 1, { drives: true }],
    ['dense2u', 'Four-node chassis', 2, 'server', 11000, 1400, 760, 8, 2],
    ['gpu4u', 'GPU server', 4, 'server', 38000, 3000, 2900, 4, 3],
    ['blade10u', 'Blade chassis', 10, 'server', 95000, 6500, 7400, 16, 4],
    ['switch1u', '48-port switch', 1, 'switch', 1800, 150, 0, 0, 1, { provides: 48 }],
    ['fw1u', 'Firewall', 1, 'firewall', 4000, 120, 0, 0, 2],
    ['pdu1u', 'Power strip', 1, 'pdu', 600, 0, 0, 0, 1, { kw: 4 }],
    ['ups2u', 'UPS', 2, 'ups', 2800, 30, 0, 0, 1, { kwh: 6 }],
    ['patch1u', 'Patch panel', 1, 'patch', 150, 0, 0, 0, 1],
    ['cable1u', 'Cable manager', 1, 'tidy', 90, 0, 0, 0, 1],
    ['kvm1u', 'Console drawer', 1, 'kvm', 1200, 25, 0, 0, 2],
    ['blank1u', 'Blanking panel', 1, 'blank', 12, 0, 0, 0, 1],
  ]);
});

test('sites include all climate, finance, and incident columns', () => {
  // Kills dropped columns and transposed site values, including zero heatwave chance at the fjord.
  const columns = [
    'name', 'mean', 'season', 'dayAmp', 'design', 'baseCooling', 'powerRate', 'price', 'rent',
    'heatwave', 'outage', 'dust', 'spike',
  ];
  assertRows(catalog.SITES, columns, [
    ['fjord', 'Nordvik Fjord', 6, 8, 3, 15, 12, 70, 0.85, 40, 0, 0.010, 0.003, 0.010],
    ['harbor', 'Port Calloway', 17, 9, 4, 28, 8, 130, 1.25, 160, 0.020, 0.008, 0.003, 0.030],
    ['mesa', 'Mesa Roja', 26, 10, 8, 38, 8, 90, 1.00, 60, 0.060, 0.020, 0.050, 0.010],
    ['prairie', 'Tallgrass Junction', 12, 14, 6, 30, 8, 80, 0.95, 50, 0.030, 0.040, 0.015, 0.010],
  ]);
});

test('budgets preserve scoring mode order and starting funds', () => {
  // Kills swapping scoring modes or changing the starting cash or credit.
  assertRows(catalog.BUDGETS, ['cash', 'credit'], [
    ['seed', 30000, 10000],
    ['shoestring', 12000, 3000],
    ['backed', 80000, 25000],
  ]);
});

test('upgrades include prices, recurring fees, standings, and prerequisites', () => {
  // Kills removed prerequisites, reduced standing gates, and altered one-time or daily charges.
  assertRows(catalog.UPGRADES, ['price', 'daily', 'standing', 'needs'], [
    ['feed2', 6000, 0, 1, null],
    ['feed3', 20000, 0, 1, 'feed2'],
    ['feed4', 65000, 0, 1, 'feed3'],
    ['feed5', 180000, 0, 1, 'feed4'],
    ['cage4', 8000, 0, 2, null],
    ['cage6', 25000, 0, 3, 'cage4'],
    ['cage8', 70000, 0, 4, 'cage6'],
    ['monitoring', 2500, 0, 1, null],
    ['hands', 5000, 90, 2, null],
    ['locks', 4000, 0, 2, null],
    ['containment', 12000, 0, 3, null],
    ['generator', 18000, 60, 3, null],
    ['noc', 15000, 250, 3, null],
  ]);
});

test('standings include thresholds and equipment or upgrade requirements', () => {
  // Kills changed thresholds and missing equipment or upgrade requirements.
  assertRows(catalog.STANDINGS, ['name', 'revenue', 'rep'], [
    [1, 'Closet', 0, 0],
    [2, 'Cage', 1500, 65],
    [3, 'Suite', 8000, 75, { upsPerServerRack: true, firewall: true }],
    [4, 'Hall', 30000, 85, { needs: ['generator', 'containment'] }],
    [5, 'Campus', 80000, 92, { needs: ['noc'] }],
  ]);
});

test('threats preserve draw order, timing, and stage responses', () => {
  // Kills reordered draws, changed chances or timing, and responses moved to the wrong stage.
  const response = (id, label, price) => [{ id, label, price }];
  assertRows(catalog.THREATS, ['duration', 'deadline', 'responses'], [
    ['heatwave', [48, 120], null, {}, { siteKey: 'heatwave' }],
    ['outage', [1, 6], null, { 1: response('generator', 'Rent a mobile generator', 2000) },
      { siteKey: 'outage', generatorDuration: 1 }],
    ['spike', [24, 72], null, {}, { siteKey: 'spike' }],
    ['dust', null, null, { 1: response('filters', 'Change filters', 300) }, { siteKey: 'dust' }],
    ['drive', null, 48, {
      1: response('swap', 'Swap the drive', 180),
      2: response('rebuild', 'Rebuild the array', 1500),
    }, { chance: 1 / 40 }],
    ['fan', null, 72, {
      1: response('fan', 'Replace the fan', 60),
      2: response('repair', 'Repair the server', 400),
    }, { chance: 1 / 120 }],
    ['psu', null, null, { 1: response('psu', 'Replace the power supply', 350) }, { chance: 1 / 200 }],
    ['cooler', null, null, { 1: response('repair', 'Repair the cooler', 900) }, { chance: 1 / 90 }],
    ['ddos', 12, null, { 1: response('scrub', 'Buy traffic scrubbing', 1200) },
      { chance: 1 / 25, standing: 2, firewallDuration: 2 }],
    ['intrusion', null, 12, { 1: response('patch', 'Emergency patch', 800) },
      { chance: 1 / 30, standing: 2 }],
    ['audit', 24, null, {}, { chance: 1 / 30, standing: 2 }],
    ['cable', null, null, { 1: response('reseat', 'Reseat the cable', 0) }, { placeChance: 0.08 }],
  ]);
});

test('rules match the specified timing, capacities, prices, and limits', () => {
  // Kills changes to time, limits, costs, array entries, or array order.
  assert.deepEqual(catalog.RULES, {
    tickMs: 1250,
    awayCap: 2880,
    scoreMax: 50000000,
    rackU: 42,
    rackBaseKw: 3,
    coolerKw: 35,
    coolerWatts: 1500,
    rackPrice: 1500,
    coolerPrice: 12000,
    coolerStanding: 2,
    feedKw: [10, 25, 60, 150, 300],
    bays: [2, 4, 6, 8],
    maxAnswerable: 4,
    maxIncidents: 16,
    logLines: 40,
    logText: 160,
  });
});

function assertFrozen(value, path) {
  if (value === null || typeof value !== 'object') return;
  assert.ok(Object.isFrozen(value), path);
  for (const [key, child] of Object.entries(value)) {
    assertFrozen(child, `${path}.${key}`);
  }
}

test('the catalog and all nested records and arrays are frozen', () => {
  // Kills removing the freeze or freezing only the export or its tables.
  assertFrozen(catalog, 'RackriseCatalog');
});

test('the browser global exposes the same frozen catalog', () => {
  // Kills removing or renaming the browser export, or publishing a different or mutable catalog there.
  const window = {};
  runInNewContext(readFileSync(require.resolve(catalogPath), 'utf8'), { window });
  assert.equal(JSON.stringify(window.RackriseCatalog), JSON.stringify(catalog));
  assertFrozen(window.RackriseCatalog, 'window.RackriseCatalog');
});
