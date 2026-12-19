import assert from 'node:assert/strict';
import test from 'node:test';
import core from '../../Games/rackrise/rackrise-core.js';

const quiet = (state) => core.tick(state, { quiet: true });
const refused = (reason) => ({ ok: false, reason });
const closeTo = (actual, expected) => assert.ok(Math.abs(actual - expected) < 1e-9, `${actual} ≠ ${expected}`);
const rngAfter = (rng, draws) => (rng + draws * 0x6d2b79f5) >>> 0;
const game = (site = 'mesa', seed = 'cable-2') => core.newGame({ site, seed, budget: 'backed' });

function rig() {
  const state = game();
  state.t = 9;
  state.standing = 3;
  assert.equal(core.place(state, 0, 1, 'switch1u').ok, true);
  const { unit } = core.place(state, 0, 2, 'store2u');
  return { state, target: { bay: 0, unit } };
}

function unitView(state, target) {
  return core.metrics(state).racks.find(({ bay }) => bay === target.bay).units.find(({ id }) => id === target.unit);
}

function checkResponse(state, incident, id, label, price) {
  assert.deepEqual(core.responses(state, incident.id), id ? [{ id, label, price }] : []);
  const before = structuredClone(state);
  state.over = 'repossessed';
  assert.deepEqual(core.respond(state, incident.id, 'wrong'), refused('over'));
  state.over = null;
  assert.deepEqual(core.respond(state, incident.id, 'wrong'), refused('gone'));
  assert.deepEqual(state, before);
  if (!id) return;
  if (price) {
    state.cash = price * 100 - 1;
    assert.deepEqual(core.respond(state, incident.id, id), refused('cash'));
    assert.deepEqual(state, { ...before, cash: price * 100 - 1 });
  }
  state.cash = price * 100;
  assert.deepEqual(core.respond(state, incident.id, id), { ok: true });
  assert.equal(state.cash, 0);
  assert.equal(state.stats.spent, before.stats.spent + price * 100);
  assert.equal(state.stats.answered, before.stats.answered + 1);
  assert.deepEqual(core.responses(state, incident.id), []);
  assert.deepEqual(core.respond(state, incident.id, id), refused('gone'));
  assert.equal(state.cash, 0);
}

const rows = {
  heatwave: { revenue: 1050, cost: 638, duration: [48, 120], effect: (view) => assert.equal(view.ambient, 35) },
  outage: {
    revenue: 0, cost: 267, duration: [1, 6], answer: ['generator', 'Rent a mobile generator', 2000],
    effect: (view) => assert.equal(view.racks[0].units[1].why, 'power'),
  },
  spike: {
    revenue: 1050, cost: 928, duration: [24, 72],
    effect: (view) => closeTo(view.lines.power, 158.76),
  },
  dust: {
    revenue: 1050, cost: 597, answer: ['filters', 'Change filters', 300],
    effect: (view) => assert.equal(view.cooling, 6),
  },
  drive: {
    unit: true, revenue: 840, cost: 597, deadline: 48, answer: ['swap', 'Swap the drive', 180],
    effect: (view) => closeTo(view.revenueDay, 201.6),
  },
  fan: {
    unit: true, revenue: 1050, cost: 597, deadline: 72, answer: ['fan', 'Replace the fan', 60],
    effect: (view, clean) => closeTo(view.racks[0].units[1].temp, clean.racks[0].units[1].temp + 6),
  },
  psu: {
    unit: true, revenue: 0, cost: 349, answer: ['psu', 'Replace the power supply', 350],
    effect: (view) => assert.equal(view.racks[0].units[1].why, 'fault'),
  },
  cooler: {
    cooler: true, revenue: 1050, cost: 847, answer: ['repair', 'Repair the cooler', 900],
    effect: (view) => {
      assert.equal(view.cooling, 8);
      assert.equal(view.coolers[0].status, 'off');
    },
  },
  ddos: {
    revenue: 420, cost: 597, duration: [12, 12], answer: ['scrub', 'Buy traffic scrubbing', 1200],
    effect: (view) => closeTo(view.revenueDay, 100.8),
  },
  intrusion: { revenue: 1050, cost: 597, deadline: 12, answer: ['patch', 'Emergency patch', 800] },
  audit: { revenue: 1050, cost: 597, duration: [24, 24] },
  cable: {
    unit: true, revenue: 0, cost: 349, answer: ['reseat', 'Reseat the cable', 0],
    effect: (view) => assert.equal(view.racks[0].units[1].why, 'cable'),
  },
};

for (const [type, row] of Object.entries(rows)) {
  // Kills dropping the open effect, using the wrong amount or timing, and charging any refused response.
  test(`${type} applies its stage-one effect and exposes only its current response`, () => {
    const { state, target } = rig();
    if (row.cooler) assert.equal(core.addBay(state, 1, 'cooler').ok, true);
    const control = structuredClone(state);
    const clean = core.metrics(control);
    const at = row.cooler ? { bay: 1, unit: state.bays[1].id } : row.unit ? target : undefined;
    const rng = state.rng;
    const incident = core.startIncident(state, type, at);
    assert.deepEqual(incident, {
      id: state.nextId - 1, type, bay: at?.bay ?? null, unit: at?.unit ?? null,
      t0: 9, since: 9, stage: 1, cover: type === 'outage' ? [0, 0] : null,
      deadline: row.deadline ? 9 + row.deadline : null, until: incident.until,
    });
    if (row.duration) {
      assert.ok(incident.until >= 9 + row.duration[0] && incident.until <= 9 + row.duration[1]);
    } else assert.equal(incident.until, null);
    const [min, max] = row.duration ?? [];
    assert.equal(state.rng, rngAfter(rng, min !== max ? 1 : 0));
    const view = core.metrics(state);
    if (row.effect) row.effect(view, clean);
    else assert.deepEqual(view, clean);
    const cash = state.cash;
    quiet(state);
    assert.deepEqual(state.day, { revenue: row.revenue, cost: row.cost });
    assert.equal(state.cash, cash + row.revenue - row.cost);
    assert.equal(state.stats.missed, 0);
    checkResponse(state, incident, ...(row.answer ?? []));
    if (row.answer) {
      control.t = state.t;
      control.rep = state.rep;
      assert.deepEqual(core.metrics(state), core.metrics(control));
      assert.equal(state.incidents.length, 0);
    }
  });
}

for (const [type, duration] of [['heatwave', 48], ['outage', 1], ['spike', 24], ['ddos', 12], ['audit', 24]]) {
  // Kills expiring a timed incident early or keeping its effect or response after its end.
  test(`${type} closes at its until tick`, () => {
    const { state } = rig();
    const { id, until } = core.startIncident(state, type);
    assert.ok(until >= state.t + duration);
    state.t = until - 1;
    quiet(state);
    assert.equal(state.incidents.length, 1);
    const control = structuredClone(state);
    control.incidents = [];
    if (type === 'audit') control.rep -= 4;
    quiet(state);
    assert.deepEqual(state.incidents, []);
    assert.deepEqual(core.responses(state, id), []);
    assert.deepEqual(core.respond(state, id, rows[type].answer?.[0]), refused('gone'));
    assert.equal(state.stats.missed, 0);
    control.t = state.t;
    const repChange = type === 'outage' ? -2 : 0.02;
    closeTo(state.rep, control.rep + repChange);
    control.rep += repChange;
    assert.deepEqual(core.metrics(state), core.metrics(control));
  });
}

for (const type of ['dust', 'psu', 'cooler', 'cable']) {
  // Kills expiring an incident that stays open or marking it missed in the absence of a deadline.
  test(`${type} stays open until answered`, () => {
    const { state, target } = rig();
    if (type === 'cooler') core.addBay(state, 1, 'cooler');
    const at = type === 'cooler' ? { bay: 1, unit: state.bays[1].id } : type === 'dust' ? undefined : target;
    const incident = core.startIncident(state, type, at);
    state.t += 120;
    quiet(state);
    assert.deepEqual(state.incidents, [incident]);
    assert.equal(state.stats.missed, 0);
    checkResponse(state, incident, ...rows[type].answer);
  });
}

for (const [type, penalty, answer] of [
  ['drive', 5, ['rebuild', 'Rebuild the array', 1500]],
  ['fan', 0, ['repair', 'Repair the server', 400]],
]) {
  // Kills a deadline running twice, failing to take the server down, or retaining the stage-one response.
  test(`${type} deadline advances the stage once and the new response restores service`, () => {
    const { state, target } = rig();
    state.upgrades.push('monitoring');
    const incident = core.startIncident(state, type, target);
    const deadline = 9 + rows[type].deadline * 1.5;
    assert.equal(incident.deadline, deadline);
    state.t = deadline - 1;
    quiet(state);
    assert.equal(state.incidents[0].stage, 1);
    const rep = state.rep;
    quiet(state);
    assert.deepEqual(state.incidents[0], { ...incident, since: deadline, stage: 2, deadline: null });
    assert.equal(state.stats.missed, 1);
    closeTo(state.rep, rep + 0.02 - penalty);
    assert.equal(unitView(state, target).why, 'fault');
    const cash = state.cash;
    assert.deepEqual(core.respond(state, incident.id, rows[type].answer[0]), refused('gone'));
    assert.equal(state.cash, cash);
    const earned = state.stats.earned;
    quiet(state);
    assert.equal(state.stats.earned, earned);
    assert.equal(state.stats.missed, 1);
    closeTo(state.rep, rep + 0.02 - penalty - 2);
    checkResponse(state, incident, ...answer);
    assert.equal(unitView(state, target).status, 'ok');
  });
}

// Kills calculating the intrusion fine in the wrong denomination, before hourly money, or more than once.
test('intrusion deadline fines the greater of $2000 and 10% of settled cash', () => {
  for (const [cash, fine] of [[100000, 200000], [3000004, 300046]]) {
    const { state } = rig();
    const incident = core.startIncident(state, 'intrusion');
    state.t = incident.deadline - 1;
    quiet(state);
    assert.equal(state.incidents.length, 1);
    state.cash = cash;
    const control = structuredClone(state);
    control.incidents = [];
    quiet(control);
    quiet(state);
    assert.equal(state.cash, control.cash - fine);
    assert.equal(state.stats.spent, control.stats.spent + fine);
    closeTo(state.rep, control.rep - 15);
    assert.equal(state.stats.missed, 1);
    assert.deepEqual(state.incidents, []);
    quiet(state);
    assert.equal(state.stats.missed, 1);
    assert.deepEqual(core.respond(state, incident.id, 'patch'), refused('gone'));
  }
});

// Kills omitting any audit condition, adding the bonus to server revenue, or leaving reputation above 100.
test('audits require locks, no unit at 30°C or higher, and no other open incident', () => {
  for (const failure of [null, 'locks', 'temperature', 'incident']) {
    const { state } = rig();
    if (failure !== 'locks') state.upgrades.push('locks');
    if (failure === 'temperature') {
      const rack = state.bays[0];
      rack.units[1].u = 34;
      rack.units.push({ id: state.nextId++, part: 'gpu4u', u: 36, hot: false });
      assert.ok(core.metrics(state).racks[0].units.at(-1).temp >= 30);
    }
    if (failure === 'incident') core.startIncident(state, 'dust');
    const { until } = core.startIncident(state, 'audit');
    state.t = until;
    state.rep = 96;
    state.lastDay = 12345;
    const control = structuredClone(state);
    control.incidents = control.incidents.filter(({ type }) => type !== 'audit');
    quiet(control);
    quiet(state);
    assert.equal(state.rep, failure ? control.rep - 4 : 100);
    assert.equal(state.cash, control.cash + (failure ? 0 : 12345));
    assert.equal(state.stats.earned, control.stats.earned + (failure ? 0 : 12345));
    assert.deepEqual(state.day, control.day);
  }
});

// Kills omitting eligibility, using a daily chance for an hourly draw, or ignoring the fan heat multiplier.
test('incident chances use site, standing, part, temperature and placement eligibility', () => {
  const { state, target } = rig();
  const switchTarget = { bay: 0, unit: 1 };
  core.addBay(state, 1, 'cooler');
  const cooler = { bay: 1, unit: state.bays[1].id };
  for (const [site, heatwave, outage, spike, dust] of [
    ['fjord', 0, .010, .010, .003], ['harbor', .020, .008, .030, .003],
    ['mesa', .060, .020, .010, .050], ['prairie', .030, .040, .010, .015],
  ]) {
    state.site = site;
    for (const [type, chance] of Object.entries({ heatwave, outage, spike, dust })) {
      closeTo(core.incidentChance(state, type), chance / 24);
      assert.equal(core.incidentChance(state, type, target), 0);
    }
  }
  for (const [type, chance, eligible, ineligible] of [
    ['drive', 1 / 40 / 24, target, switchTarget],
    ['fan', 1 / 120 / 24, target, switchTarget],
    ['psu', 1 / 200 / 24, target, switchTarget],
    ['cooler', 1 / 90 / 24, cooler, target],
    ['cable', .08, target, switchTarget],
  ]) {
    closeTo(core.incidentChance(state, type, eligible), chance);
    for (const invalid of [undefined, ineligible, { bay: 0, unit: 999 }, { bay: 2, unit: eligible.unit }]) {
      assert.equal(core.incidentChance(state, type, invalid), 0);
    }
  }
  for (const [type, rate] of [['ddos', 1 / 25], ['intrusion', 1 / 30], ['audit', 1 / 30]]) {
    state.standing = 1;
    assert.equal(core.incidentChance(state, type), 0);
    assert.equal(core.startIncident(state, type), null);
    state.standing = 2;
    closeTo(core.incidentChance(state, type), rate / 24);
  }
  state.bays[0].units[1].part = 'gpu4u';
  state.bays[0].units[1].u = 39;
  assert.ok(unitView(state, target).temp >= 35);
  closeTo(core.incidentChance(state, 'fan', target), 3 / 120 / 24);
  assert.equal(core.incidentChance(state, 'constructor'), 0);
});

// Kills changing catalog draw order, advancing the clock before incidents, or counting extra draws after a hit.
test('rackrise seed starts dust at tick 63 and advance reports it', () => {
  const state = game('mesa', 'rackrise');
  assert.deepEqual(core.advance(state, 63).incidents, []);
  assert.deepEqual(core.advance(state, 1).incidents, ['dust']);
  assert.deepEqual(state.incidents.map(({ type, t0 }) => [type, t0]), [['dust', 63]]);
  assert.equal(state.rng, 2875413047);
});

// Kills drawing when full or duplicated, or applying the four-alert cap to non-answerable incidents.
test('answerable incidents are capped and a type can open once per target', () => {
  const { state, target } = rig();
  core.place(state, 0, 4, 'cable1u');
  const { unit } = core.place(state, 0, 5, 'node1u');
  const other = { bay: 0, unit };
  assert.ok(core.startIncident(state, 'drive', target));
  assert.equal(core.incidentChance(state, 'drive', target), 0);
  assert.equal(core.startIncident(state, 'drive', target), null);
  assert.ok(core.startIncident(state, 'psu', target));
  assert.ok(core.startIncident(state, 'psu', other));
  assert.ok(core.startIncident(state, 'dust'));
  const rng = state.rng;
  assert.equal(core.startIncident(state, 'outage'), null);
  assert.equal(core.incidentChance(state, 'fan', other), 0);
  assert.equal(state.rng, rng);
  for (const type of ['heatwave', 'spike', 'audit']) assert.ok(core.startIncident(state, type));
  assert.equal(core.startIncident(state, 'audit'), null);
  const fullRng = state.rng;
  core.tick(state);
  assert.equal(state.rng, fullRng);
});

// Kills continuing the catalog walk after a start when another incident would also win its roll.
test('a tick stops drawing after the first incident and its duration', () => {
  const state = game();
  // The first and third draws beat the heatwave and outage thresholds respectively.
  state.rng = 780946;
  core.tick(state);
  assert.deepEqual(state.incidents.map(({ type, t0, until }) => [type, t0, until]), [['heatwave', 0, 109]]);
  assert.equal(state.rng, rngAfter(780946, 2));
});

// Kills recomputing the fan chance after the thermal latch changes.
test('a fan roll uses the temperature before a server recovers from overheating', () => {
  const { state, target } = rig();
  assert.equal(core.place(state, 0, 4, 'cable1u').ok, true);
  assert.equal(core.place(state, 0, 5, 'pdu1u').ok, true);
  const gpu = core.place(state, 0, 39, 'gpu4u');
  assert.equal(gpu.ok, true);
  const gpuTarget = { ...target, unit: gpu.unit };
  state.bays[0].units.find(({ id }) => id === gpu.unit).hot = true;
  assert.equal(unitView(state, gpuTarget).why, 'heat');
  closeTo(core.incidentChance(state, 'fan', gpuTarget), 1 / 2880);
  // The GPU's fan roll is 0.000789, between the base and hot chances.
  state.rng = 173;
  core.tick(state);
  assert.equal(unitView(state, gpuTarget).status, 'throttled');
  assert.deepEqual(state.incidents, []);
  assert.equal(state.rng, rngAfter(173, 12));
});

// Kills applying deadlines before NOC.
test('NOC answers an incident on its deadline tick before the penalty applies', () => {
  const { state, target } = rig();
  state.rep = 100;
  const drive = core.startIncident(state, 'drive', target);
  state.t = drive.deadline - 1;
  quiet(state);
  assert.equal(state.t, drive.deadline);
  assert.deepEqual(state.incidents, [drive]);
  assert.equal(state.stats.answered, 0);
  const spent = state.stats.spent;
  const cost = state.day.cost;
  state.upgrades.push('noc');
  quiet(state);
  assert.equal(state.stats.answered, 1);
  assert.equal(state.stats.missed, 0);
  assert.equal(state.rep, 100);
  assert.equal(state.stats.spent - spent, state.day.cost - cost + 18000);
  assert.deepEqual(state.incidents, []);
});

// Kills answering before two ticks in the current stage.
test('NOC waits two ticks after a deadline changes the stage', () => {
  const late = rig();
  const fan = core.startIncident(late.state, 'fan', late.target);
  late.state.t = fan.deadline;
  quiet(late.state);
  late.state.upgrades.push('noc');
  quiet(late.state);
  assert.equal(late.state.incidents[0].stage, 2);
  quiet(late.state);
  assert.equal(late.state.stats.answered, 1);
  assert.deepEqual(late.state.incidents, []);
});

// Kills rejecting a manual free response while cash is negative.
test('the player can reseat a cable while using credit', () => {
  const { state, target } = rig();
  const cable = core.startIncident(state, 'cable', target);
  const spent = state.stats.spent;
  state.cash = -1000;
  assert.deepEqual(core.respond(state, cable.id, 'reseat'), { ok: true });
  assert.equal(state.cash, -1000);
  assert.equal(state.stats.spent, spent);
  assert.equal(state.stats.answered, 1);
  assert.deepEqual(state.incidents, []);
});

// Kills skipping a free NOC answer while cash is negative or answering it too early.
test('NOC reseats a cable after two ticks while using credit', () => {
  const { state, target } = rig();
  const cable = core.startIncident(state, 'cable', target);
  state.cash = -1000;
  state.upgrades.push('noc');
  quiet(state);
  quiet(state);
  assert.deepEqual(state.incidents, [cable]);
  const { cash } = state;
  const { cost } = state.day;
  const { spent } = state.stats;
  quiet(state);
  const hourlyCost = state.day.cost - cost;
  assert.equal(state.cash, cash - hourlyCost);
  assert.equal(state.stats.spent, spent + hourlyCost);
  assert.equal(state.stats.answered, 1);
  assert.deepEqual(state.incidents, []);
});

// Kills auto-answering in array order, borrowing to pay, skipping retry, or charging full price with a KVM.
test('NOC uses id order and retries after an unaffordable response', () => {
  const { state, target } = rig();
  assert.equal(core.place(state, 0, 4, 'cable1u').ok, true);
  assert.equal(core.place(state, 0, 5, 'kvm1u').ok, true);
  state.upgrades.push('noc');
  const drive = core.startIncident(state, 'drive', target);
  const dust = core.startIncident(state, 'dust');
  assert.deepEqual(core.responses(state, drive.id), [{ id: 'swap', label: 'Swap the drive', price: 90 }]);
  state.incidents.reverse();
  state.t += 2;
  state.cash = 31000;
  quiet(state);
  assert.deepEqual(state.incidents.map(({ id }) => id), [dust.id]);
  assert.equal(state.stats.answered, 1);
  assert.ok(state.cash >= 0);
  state.cash = 32000;
  quiet(state);
  assert.ok(state.cash >= 0);
  assert.equal(state.stats.answered, 2);
  assert.deepEqual(state.incidents, []);
});

// Kills letting an incident ending later in id order block an audit in the same end pass.
test('an incident expiring in the audit hour no longer blocks the audit', () => {
  const { state } = rig();
  state.upgrades.push('locks');
  state.lastDay = 12000;
  core.startIncident(state, 'audit');
  state.t = 21;
  core.startIncident(state, 'ddos');
  state.t = 33;
  quiet(state);
  assert.equal(state.stats.earned - state.day.revenue, 12000);
  assert.deepEqual(state.incidents, []);
});

// Kills using live watts for UPS cover, keeping coolers on, or ignoring the fixed generator upgrade.
test('outages use nameplate UPS cover and either generator restores power', () => {
  for (const generator of [false, true]) {
    const { state, target } = rig();
    state.rep = 100;
    core.place(state, 0, 4, 'cable1u');
    assert.equal(core.place(state, 0, 5, 'ups2u').ok, true);
    core.addBay(state, 1, 'cooler');
    const fault = core.startIncident(state, 'psu', target);
    if (generator) state.upgrades.push('generator');
    const outage = core.startIncident(state, 'outage');
    assert.equal(outage.cover[0], generator ? 1 : 9);
    if (generator) assert.equal(outage.until, state.t + 1);
    assert.equal(core.metrics(state).racks[0].carried, true);
    assert.equal(core.metrics(state).coolers[0].status, 'off');
    core.respond(state, fault.id, 'psu');
    assert.equal(unitView(state, target).status, 'ok');
    if (generator) {
      // The outage starts after this tick has already settled.
      state.t++;
      assert.equal(core.metrics(state).racks[0].carried, true);
      quiet(state);
      assert.equal(state.day.revenue, 1250);
      assert.deepEqual(state.incidents, []);
    } else {
      assert.equal(core.respond(state, outage.id, 'generator').ok, true);
    }
    assert.equal(core.metrics(state).coolers[0].status, 'ok');
  }
});

for (const [batteries, cover] of [[1, 1], [2, 3]]) {
  // Kills counting the already-settled start hour against the UPS or carrying one hour too many.
  test(`UPS cover of ${cover} expires after that many settled outage hours`, () => {
    const { state, target } = rig();
    assert.equal(core.place(state, 0, 4, 'cable1u').ok, true);
    assert.equal(core.place(state, 0, 5, 'pdu1u').ok, true);
    assert.equal(core.place(state, 0, 6, 'ups2u').ok, true);
    assert.equal(core.place(state, 0, 8, 'gpu4u').ok, true);
    if (batteries === 2) assert.equal(core.place(state, 0, 12, 'ups2u').ok, true);
    state.rng = 4; // Gives the outage six hours, longer than either battery configuration.
    const outage = core.startIncident(state, 'outage');
    assert.equal(outage.cover[0], cover);
    assert.ok(outage.until > outage.t0 + cover + 1);
    state.t++;
    for (let hour = 1; hour <= cover; hour++) {
      assert.equal(core.metrics(state).racks[0].carried, true, `hour ${hour}`);
      const { revenue } = state.day;
      quiet(state);
      assert.ok(state.day.revenue > revenue, `hour ${hour}`);
    }
    assert.equal(core.metrics(state).racks[0].carried, false);
    assert.equal(unitView(state, target).why, 'power');
    const { revenue } = state.day;
    quiet(state);
    assert.equal(state.day.revenue, revenue);
  });
}

// Kills treating a powered-down firewall as live or turning a blocked intrusion into a payable alert.
test('live firewalls shorten and mitigate DDoS and turn away intrusions', () => {
  const { state, target } = rig();
  core.place(state, 0, 4, 'cable1u');
  core.place(state, 0, 5, 'fw1u');
  const ddos = core.startIncident(state, 'ddos');
  assert.equal(ddos.until, state.t + 2);
  quiet(state);
  assert.equal(state.day.revenue, 945);
  core.respond(state, ddos.id, 'scrub');
  state.rep = 99.75;
  assert.equal(core.startIncident(state, 'intrusion'), null);
  assert.equal(state.rep, 100);
  assert.equal(state.log.at(-1).t, state.t);
  assert.deepEqual(state.incidents, []);

  const outage = core.startIncident(state, 'outage');
  assert.ok(core.startIncident(state, 'intrusion'));
  assert.equal(core.startIncident(state, 'ddos').until, state.t + 12);
  core.respond(state, outage.id, 'generator');
  const firewall = state.bays[0].units.find(({ part }) => part === 'fw1u');
  firewall.hot = true;
  assert.equal(unitView(state, target).status, 'ok');
  closeTo(core.metrics(state).revenueDay, 120);
});

// Kills drawing on the first placement or with no eligible target and hitting the newly installed server.
test('placement cable draws use the lowest previously running untidy server', () => {
  const { state, target } = rig();
  const before = state.rng;
  assert.equal(before, 539236185);
  assert.equal(core.place(state, 0, 4, 'node1u').ok, true);
  assert.equal(state.rng, rngAfter(before, 1));
  assert.equal(state.incidents[0].unit, target.unit);
  assert.equal(unitView(state, { bay: 0, unit: 3 }).status, 'ok');

  const tidy = rig();
  core.place(tidy.state, 0, 4, 'cable1u');
  core.place(tidy.state, 0, 5, 'blank1u');
  assert.equal(tidy.state.rng, before);
  assert.deepEqual(tidy.state.incidents, []);

  const down = rig();
  core.startIncident(down.state, 'psu', down.target);
  core.place(down.state, 0, 4, 'node1u');
  assert.equal(down.state.rng, before);
  assert.equal(down.state.incidents.length, 1);
  assert.equal(core.place(down.state, 0, 4, 'blank1u').ok, false);
  assert.equal(down.state.rng, before);
});

// Kills clearing a shared down state on the first repair and keeping stale incident targets after a sale.
test('overlapping incidents keep a unit down until both close and selling closes its alerts', () => {
  const { state, target } = rig();
  const cable = core.startIncident(state, 'cable', target);
  const psu = core.startIncident(state, 'psu', target);
  assert.equal(core.respond(state, psu.id, 'psu').ok, true);
  assert.equal(unitView(state, target).why, 'cable');
  assert.equal(core.respond(state, cable.id, 'reseat').ok, true);
  assert.equal(unitView(state, target).status, 'ok');
  const drive = core.startIncident(state, 'drive', target);
  core.startIncident(state, 'fan', target);
  assert.equal(core.sell(state, target.unit).ok, true);
  assert.deepEqual(state.incidents, []);
  assert.deepEqual(core.respond(state, drive.id, 'swap'), refused('gone'));
  assert.equal(core.startIncident(state, 'drive', target), null);
  assert.equal(core.incidentChance(state, 'fan', target), 0);
});
