/* Rackrise balance tables. Prices are in dollars, rates are per game day, and durations are in hours. */
(function () {
  'use strict';

  const PARTS = {
    node1u: {
      name: 'Compute node', u: 1, kind: 'server', price: 2400, watts: 300, revenue: 150, ports: 2, standing: 1,
    },
    store2u: {
      name: 'Storage server', u: 2, kind: 'server', price: 5500, watts: 450, revenue: 300, ports: 2,
      standing: 1, drives: true,
    },
    dense2u: {
      name: 'Four-node chassis', u: 2, kind: 'server', price: 11000, watts: 1400, revenue: 760, ports: 8,
      standing: 2,
    },
    gpu4u: {
      name: 'GPU server', u: 4, kind: 'server', price: 38000, watts: 3000, revenue: 2900, ports: 4, standing: 3,
    },
    blade10u: {
      name: 'Blade chassis', u: 10, kind: 'server', price: 95000, watts: 6500, revenue: 7400, ports: 16,
      standing: 4,
    },
    switch1u: {
      name: '48-port switch', u: 1, kind: 'switch', price: 1800, watts: 150, revenue: 0, ports: 0,
      standing: 1, provides: 48,
    },
    fw1u: {
      name: 'Firewall', u: 1, kind: 'firewall', price: 4000, watts: 120, revenue: 0, ports: 0, standing: 2,
    },
    pdu1u: {
      name: 'Power strip', u: 1, kind: 'pdu', price: 600, watts: 0, revenue: 0, ports: 0, standing: 1, kw: 4,
    },
    ups2u: {
      name: 'UPS', u: 2, kind: 'ups', price: 2800, watts: 30, revenue: 0, ports: 0, standing: 1, kwh: 6,
    },
    patch1u: {
      name: 'Patch panel', u: 1, kind: 'patch', price: 150, watts: 0, revenue: 0, ports: 0, standing: 1,
    },
    cable1u: {
      name: 'Cable manager', u: 1, kind: 'tidy', price: 90, watts: 0, revenue: 0, ports: 0, standing: 1,
    },
    kvm1u: {
      name: 'Console drawer', u: 1, kind: 'kvm', price: 1200, watts: 25, revenue: 0, ports: 0, standing: 2,
    },
    blank1u: {
      name: 'Blanking panel', u: 1, kind: 'blank', price: 12, watts: 0, revenue: 0, ports: 0, standing: 1,
    },
  };

  // Sites use °C, kW, dollars per kW-day for powerRate, and a revenue multiplier for price.
  const SITES = {
    fjord: {
      name: 'Nordvik Fjord', mean: 6, season: 8, dayAmp: 3, design: 15, baseCooling: 12,
      powerRate: 70, price: 0.85, rent: 40, heatwave: 0, outage: 0.010, dust: 0.003, spike: 0.010,
    },
    harbor: {
      name: 'Port Calloway', mean: 17, season: 9, dayAmp: 4, design: 28, baseCooling: 8,
      powerRate: 130, price: 1.25, rent: 160, heatwave: 0.020, outage: 0.008, dust: 0.003, spike: 0.030,
    },
    mesa: {
      name: 'Mesa Roja', mean: 26, season: 10, dayAmp: 8, design: 38, baseCooling: 8,
      powerRate: 90, price: 1.00, rent: 60, heatwave: 0.060, outage: 0.020, dust: 0.050, spike: 0.010,
    },
    prairie: {
      name: 'Tallgrass Junction', mean: 12, season: 14, dayAmp: 6, design: 30, baseCooling: 8,
      powerRate: 80, price: 0.95, rent: 50, heatwave: 0.030, outage: 0.040, dust: 0.015, spike: 0.010,
    },
  };

  // Budget order is also the scoring mode order.
  const BUDGETS = {
    seed: { cash: 30000, credit: 10000 },
    shoestring: { cash: 12000, credit: 3000 },
    backed: { cash: 80000, credit: 25000 },
  };

  const UPGRADES = {
    feed2: { price: 6000, daily: 0, standing: 1, needs: null },
    feed3: { price: 20000, daily: 0, standing: 1, needs: 'feed2' },
    feed4: { price: 65000, daily: 0, standing: 1, needs: 'feed3' },
    feed5: { price: 180000, daily: 0, standing: 1, needs: 'feed4' },
    cage4: { price: 8000, daily: 0, standing: 2, needs: null },
    cage6: { price: 25000, daily: 0, standing: 3, needs: 'cage4' },
    cage8: { price: 70000, daily: 0, standing: 4, needs: 'cage6' },
    monitoring: { price: 2500, daily: 0, standing: 1, needs: null },
    hands: { price: 5000, daily: 90, standing: 2, needs: null },
    locks: { price: 4000, daily: 0, standing: 2, needs: null },
    containment: { price: 12000, daily: 0, standing: 3, needs: null },
    generator: { price: 18000, daily: 60, standing: 3, needs: null },
    noc: { price: 15000, daily: 250, standing: 3, needs: null },
  };

  const STANDINGS = {
    1: { name: 'Closet', revenue: 0, rep: 0 },
    2: { name: 'Cage', revenue: 1500, rep: 65 },
    3: { name: 'Suite', revenue: 8000, rep: 75, upsPerServerRack: true, firewall: true },
    4: { name: 'Hall', revenue: 30000, rep: 85, needs: ['generator', 'containment'] },
    5: { name: 'Campus', revenue: 80000, rep: 92, needs: ['noc'] },
  };

  // This order determines incident draws. Duration ranges include both endpoints.
  const THREATS = {
    heatwave: { siteKey: 'heatwave', duration: [48, 120], deadline: null, responses: {} },
    outage: {
      siteKey: 'outage', duration: [1, 6], generatorDuration: 1, deadline: null,
      responses: { 1: [{ id: 'generator', label: 'Rent a mobile generator', price: 2000 }] },
    },
    spike: { siteKey: 'spike', duration: [24, 72], deadline: null, responses: {} },
    dust: {
      siteKey: 'dust', duration: null, deadline: null,
      responses: { 1: [{ id: 'filters', label: 'Change filters', price: 300 }] },
    },
    drive: {
      chance: 1 / 40, duration: null, deadline: 48,
      responses: {
        1: [{ id: 'swap', label: 'Swap the drive', price: 180 }],
        2: [{ id: 'rebuild', label: 'Rebuild the array', price: 1500 }],
      },
    },
    fan: {
      chance: 1 / 120, duration: null, deadline: 72,
      responses: {
        1: [{ id: 'fan', label: 'Replace the fan', price: 60 }],
        2: [{ id: 'repair', label: 'Repair the server', price: 400 }],
      },
    },
    psu: {
      chance: 1 / 200, duration: null, deadline: null,
      responses: { 1: [{ id: 'psu', label: 'Replace the power supply', price: 350 }] },
    },
    cooler: {
      chance: 1 / 90, duration: null, deadline: null,
      responses: { 1: [{ id: 'repair', label: 'Repair the cooler', price: 900 }] },
    },
    ddos: {
      chance: 1 / 25, standing: 2, duration: 12, firewallDuration: 2, deadline: null,
      responses: { 1: [{ id: 'scrub', label: 'Buy traffic scrubbing', price: 1200 }] },
    },
    intrusion: {
      chance: 1 / 30, standing: 2, duration: null, deadline: 12,
      responses: { 1: [{ id: 'patch', label: 'Emergency patch', price: 800 }] },
    },
    audit: { chance: 1 / 30, standing: 2, duration: 24, deadline: null, responses: {} },
    cable: {
      placeChance: 0.08, duration: null, deadline: null,
      responses: { 1: [{ id: 'reseat', label: 'Reseat the cable', price: 0 }] },
    },
  };

  const INCIDENT_RULES = {
    targets: { drive: 'drive', fan: 'server', psu: 'server', cooler: 'cooler', cable: 'server' },
    drive: { missedRep: -5 },
    intrusion: { blockedRep: 0.5, missedRep: -15, minFine: 2000, fineRate: 0.10 },
    audit: { passRep: 8, failRep: -4 },
  };

  const RULES = {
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
  };

  function deepFreeze(value) {
    if (value !== null && typeof value === 'object') {
      Object.values(value).forEach(deepFreeze);
      Object.freeze(value);
    }
    return value;
  }

  const catalog = deepFreeze({ PARTS, SITES, BUDGETS, UPGRADES, STANDINGS, THREATS, INCIDENT_RULES, RULES });
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = catalog;
  } else {
    window.RackriseCatalog = catalog;
  }
}());
