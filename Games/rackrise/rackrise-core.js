/* Rackrise rules. Saved money is in cents; hourly projections use dollars. */
(function () {
  'use strict';

  const commonJS = typeof module !== 'undefined' && module.exports;
  const { PARTS, SITES, BUDGETS, UPGRADES, STANDINGS, THREATS, RULES } = commonJS
    ? require('./rackrise-catalog.js')
    : window.RackriseCatalog;

  const cents = (dollars) => Math.round(dollars * 100);
  const refused = (reason) => ({ ok: false, reason });
  const owns = (state, id) => state.upgrades.includes(id);
  const known = (table, id) => typeof id === 'string' && Object.hasOwn(table, id);
  const validBay = (state, bay) => Number.isInteger(bay) && bay >= 0 && bay < state.bays.length;
  const emptyRack = () => ({ kind: 'rack', units: [] });
  const orderedUnits = (rack) => [...rack.units].sort((a, b) => a.u - b.u);
  const isServer = (unit) => PARTS[unit.part].kind === 'server';

  function seedToInt(seed) {
    let hash = 0x811c9dc5;
    for (let i = 0; i < seed.length; i++) {
      hash = Math.imul(hash ^ seed.charCodeAt(i), 0x01000193);
    }
    return hash >>> 0;
  }

  function draw(state) {
    state.rng = (state.rng + 0x6d2b79f5) >>> 0;
    let bits = Math.imul(state.rng ^ (state.rng >>> 15), 1 | state.rng);
    bits = (bits + Math.imul(bits ^ (bits >>> 7), 61 | bits)) ^ bits;
    return ((bits ^ (bits >>> 14)) >>> 0) / 4294967296;
  }

  function newGame({ site, budget, seed } = {}) {
    if (!known(SITES, site) || !known(BUDGETS, budget) ||
        typeof seed !== 'string' || !/^[A-Za-z0-9_.-]{1,16}$/.test(seed)) return null;
    return {
      v: 1, seed, rng: seedToInt(seed), site, budget, t: 0,
      cash: cents(BUDGETS[budget].cash), rep: 60, standing: 1,
      bays: [emptyRack(), null], upgrades: [], incidents: [], nextId: 1,
      day: { revenue: 0, cost: 0 }, lastDay: 0,
      stats: { peakDay: 0, earned: 0, spent: 0, answered: 0, missed: 0 },
      lowTicks: 0, over: null, log: [],
    };
  }

  function feedKw(state) {
    return RULES.feedKw.findLast((_, level) => level === 0 || owns(state, 'feed' + (level + 1)));
  }

  function rackLimits(units, extra) {
    const limits = { watts: 0, capKw: RULES.rackBaseKw, ports: 0, portsUsed: 0 };
    const parts = units.map((unit) => PARTS[unit.part]);
    if (extra) parts.push(extra);
    for (const part of parts) {
      limits.watts += part.watts;
      limits.capKw += part.kw || 0;
      limits.ports += part.provides || 0;
      limits.portsUsed += part.ports;
    }
    return limits;
  }

  function cageNameplateWatts(state) {
    return state.bays.reduce((watts, bay) => {
      if (bay?.kind === 'rack') return watts + rackLimits(bay.units).watts;
      if (bay?.kind === 'cooler') return watts + RULES.coolerWatts;
      return watts;
    }, 0);
  }

  function fits(rack, u, part) {
    return Number.isInteger(u) && u >= 1 && u + part.u - 1 <= RULES.rackU &&
      rack.units.every((unit) => u + part.u <= unit.u || unit.u + PARTS[unit.part].u <= u);
  }

  function canPlace(state, bay, u, partId) {
    if (state.over) return refused('over');
    if (!validBay(state, bay) || state.bays[bay]?.kind !== 'rack') return refused('bay');
    if (!known(PARTS, partId)) return refused('part');
    const rack = state.bays[bay];
    const part = PARTS[partId];
    if (state.standing < part.standing) return refused('locked');
    if (!fits(rack, u, part)) return refused('fit');
    if (state.cash < cents(part.price)) return refused('cash');
    const limits = rackLimits(rack.units, part);
    if (limits.watts > limits.capKw * 1000) return refused('rackPower');
    if (cageNameplateWatts(state) + part.watts > feedKw(state) * 1000) return refused('feed');
    if (limits.portsUsed > limits.ports) return refused('ports');
    return { ok: true };
  }

  function lowestFreeU(state, bay, partId) {
    if (!validBay(state, bay) || state.bays[bay]?.kind !== 'rack' || !known(PARTS, partId)) return 0;
    const rack = state.bays[bay];
    const part = PARTS[partId];
    for (let u = 1; u <= RULES.rackU - part.u + 1; u++) {
      if (fits(rack, u, part)) return u;
    }
    return 0;
  }

  function rackPower(state, bay, outage) {
    if (!outage) return { down: false, carried: false };
    const carried = state.t - outage.t0 < (outage.cover[bay] || 0);
    return { down: !carried, carried };
  }

  function downReason(state, unit, power) {
    if (power.down) return 'power';
    const faults = state.incidents.filter((incident) => incident.unit === unit.id);
    if (faults.some(({ type, stage }) => type === 'psu' ||
      ((type === 'fan' || type === 'drive') && stage === 2))) return 'fault';
    if (faults.some(({ type }) => type === 'cable')) return 'cable';
    return unit.hot ? 'heat' : '';
  }

  function maybeStartCable(state, bay, placed) {
    const units = orderedUnits(state.bays[bay]);
    const outage = state.incidents.find(({ type }) => type === 'outage');
    const power = rackPower(state, bay, outage);
    const servers = units.filter(isServer);
    const target = servers.find((unit) => unit !== placed && !downReason(state, unit, power));
    if (!target || state.incidents.length >= RULES.maxIncidents) return;
    const answerable = state.incidents.filter(({ type, stage }) => THREATS[type].responses[stage]?.length);
    if (answerable.length >= RULES.maxAnswerable) return;
    const managers = units.filter((unit) => unit.part === 'cable1u').length;
    const tidiness = Math.min(1, managers * 8 / servers.length);
    const chance = THREATS.cable.placeChance * (1 - tidiness);
    if (chance <= 0 || draw(state) >= chance) return;
    state.incidents.push({
      id: state.nextId++, type: 'cable', bay, unit: target.id,
      t0: state.t, since: state.t, until: null, deadline: null, stage: 1, cover: null,
    });
  }

  function place(state, bay, u, partId) {
    const allowed = canPlace(state, bay, u, partId);
    if (!allowed.ok) return allowed;
    const unit = { id: state.nextId++, part: partId, u, hot: false };
    state.bays[bay].units.push(unit);
    state.cash -= cents(PARTS[partId].price);
    maybeStartCable(state, bay, unit);
    return { ok: true, unit: unit.id };
  }

  function sell(state, unitId) {
    if (state.over) return refused('over');
    for (const rack of state.bays) {
      if (rack?.kind !== 'rack') continue;
      const index = rack.units.findIndex(({ id }) => id === unitId);
      if (index === -1) continue;
      const unit = rack.units[index];
      if (unit.part === 'pdu1u' || unit.part === 'switch1u') {
        const limits = rackLimits(rack.units.filter((entry) => entry !== unit));
        if (unit.part === 'pdu1u' && limits.watts > limits.capKw * 1000) return refused('rackPower');
        if (unit.part === 'switch1u' && limits.portsUsed > limits.ports) return refused('ports');
      }
      rack.units.splice(index, 1);
      state.incidents = state.incidents.filter(({ unit }) => unit !== unitId);
      const refund = cents(PARTS[unit.part].price / 2);
      state.cash += refund;
      return { ok: true, refund };
    }
    return refused('gone');
  }

  function addBay(state, bay, kind) {
    if (state.over) return refused('over');
    if (!validBay(state, bay) || state.bays[bay] !== null) return refused('bay');
    if (kind !== 'rack' && kind !== 'cooler') return refused('kind');
    const cooler = kind === 'cooler';
    if (cooler && state.standing < RULES.coolerStanding) return refused('locked');
    const price = cents(cooler ? RULES.coolerPrice : RULES.rackPrice);
    if (state.cash < price) return refused('cash');
    if (cooler && cageNameplateWatts(state) + RULES.coolerWatts > feedKw(state) * 1000) return refused('feed');
    state.bays[bay] = cooler ? { kind, id: state.nextId++ } : emptyRack();
    state.cash -= price;
    return { ok: true };
  }

  function buyUpgrade(state, id) {
    if (state.over) return refused('over');
    if (!known(UPGRADES, id)) return refused('id');
    if (owns(state, id)) return refused('owned');
    const upgrade = UPGRADES[id];
    if (state.standing < upgrade.standing) return refused('locked');
    if (upgrade.needs && !owns(state, upgrade.needs)) return refused('needs');
    const price = cents(upgrade.price);
    if (state.cash < price) return refused('cash');
    state.upgrades.push(id);
    state.cash -= price;
    const cageSize = RULES.bays.find((size) => id === 'cage' + size);
    if (cageSize) {
      const added = cageSize - state.bays.length;
      state.bays.push(...Array(added).fill(null));
      const outage = state.incidents.find(({ type }) => type === 'outage');
      if (outage) outage.cover.push(...Array(added).fill(0));
    }
    return { ok: true };
  }

  function standingNeeds(state, standing, revenue = state.lastDay) {
    const requirement = STANDINGS[standing];
    const needs = [
      { label: '$' + requirement.revenue + ' server revenue in a day', met: revenue >= cents(requirement.revenue) },
      { label: requirement.rep + ' reputation', met: state.rep >= requirement.rep },
    ];
    const racks = state.bays.filter((bay) => bay?.kind === 'rack');
    if (requirement.upsPerServerRack) {
      needs.push({
        label: 'A UPS in every rack with a server',
        met: racks.every(({ units }) => !units.some(isServer) || units.some(({ part }) => part === 'ups2u')),
      });
    }
    if (requirement.firewall) {
      needs.push({
        label: 'A firewall',
        met: racks.some(({ units }) => units.some(({ part }) => part === 'fw1u')),
      });
    }
    for (const id of requirement.needs || []) {
      needs.push({ label: 'Upgrade: ' + id, met: owns(state, id) });
    }
    return needs;
  }

  // Keep the unrounded hourly revenue and cost with the conditions that produced them.
  function deriveHour(state) {
    const site = SITES[state.site];
    const hasIncident = (type) => state.incidents.some((incident) => incident.type === type);
    const day = Math.floor(state.t / 24);
    const hour = state.t % 24;
    const ambient = site.mean + site.season * Math.sin(2 * Math.PI * day / 360) +
      site.dayAmp * Math.sin(2 * Math.PI * (hour - 9) / 24) + (hasIncident('heatwave') ? 9 : 0);
    const outage = state.incidents.find(({ type }) => type === 'outage');
    const coolers = [];
    const racks = [];
    let heatWatts = 0;
    let nameplateWatts = 0;
    let activeCoolers = 0;
    state.bays.forEach((bay, index) => {
      if (bay?.kind === 'cooler') {
        const down = outage || state.incidents.some(({ type, unit }) => type === 'cooler' && unit === bay.id);
        if (!down) activeCoolers++;
        coolers.push({ bay: index, id: bay.id, status: down ? 'off' : 'ok' });
        nameplateWatts += RULES.coolerWatts;
      }
      if (bay?.kind !== 'rack') return;
      const power = rackPower(state, index, outage);
      const units = orderedUnits(bay).map((unit) => ({ unit, why: downReason(state, unit, power) }));
      const limits = rackLimits(bay.units);
      let watts = 0;
      let occupied = 0;
      let top = 0;
      for (const { unit, why } of units) {
        const part = PARTS[unit.part];
        if (!why) watts += part.watts;
        occupied += part.u;
        top = unit.u + part.u - 1;
      }
      heatWatts += watts;
      nameplateWatts += limits.watts;
      racks.push({
        bay: index, kw: watts / 1000, nameplateKw: limits.watts / 1000, capKw: limits.capKw,
        ports: limits.ports, portsUsed: limits.portsUsed, gapU: top - occupied, carried: power.carried, units,
      });
    });

    const heat = heatWatts / 1000;
    const cageKw = (heatWatts + activeCoolers * RULES.coolerWatts) / 1000;
    const derating = Math.max(0.4, 1 - 0.03 * Math.max(0, ambient - site.design));
    const cooling = (site.baseCooling + RULES.coolerKw * activeCoolers) * derating *
      (hasIncident('dust') ? 0.75 : 1);
    const supply = 18 + 14 * Math.max(0, heat - cooling) / Math.max(1, cooling);
    const containment = owns(state, 'containment') ? 0.4 : 1;
    const firewall = racks.some(({ units }) => units.some(({ unit, why }) => unit.part === 'fw1u' && !why));
    const traffic = hasIncident('ddos') ? (firewall ? 0.9 : 0.4) : 1;
    let revenue = 0;
    let portCost = 0;
    let servers = 0;
    let online = 0;
    const latchChanges = [];
    for (const rack of racks) {
      rack.inlet = supply + 0.35 * rack.gapU * (rack.kw / 5) * containment;
      const patch = rack.units.some(({ unit }) => unit.part === 'patch1u');
      portCost += rack.portsUsed * (patch ? 1 : 2) / 24;
      rack.units = rack.units.map(({ unit, why }) => {
        const part = PARTS[unit.part];
        const fan = state.incidents.some(({ type, unit: target }) => type === 'fan' && target === unit.id);
        const temp = why ? rack.inlet : rack.inlet + 3 * unit.u / RULES.rackU + part.watts / part.u / 100 +
          (fan ? 6 : 0);
        const status = why ? 'off' : temp >= 35 ? 'throttled' : 'ok';
        const server = isServer(unit);
        if (unit.hot ? rack.inlet < 30 : server && temp >= 42) latchChanges.push(unit);
        if (server) {
          servers++;
          if (!why) {
            online++;
            const drive = state.incidents.some(({ type, unit: target }) => type === 'drive' && target === unit.id);
            revenue += part.revenue / 24 * site.price * (0.6 + 0.4 * state.rep / 100) *
              (status === 'throttled' ? 0.5 : 1) * (drive ? 0.8 : 1) * traffic;
          }
        }
        return { id: unit.id, temp, status, why };
      });
    }

    const pue = 1.15 + 0.02 * Math.max(0, ambient - 10);
    const lines = {
      power: cageKw * pue * site.powerRate / 24 * (hasIncident('spike') ? 2 : 1),
      rent: (racks.length + coolers.length) * site.rent / 24,
      ports: portCost,
      upgrades: state.upgrades.reduce((sum, id) => sum + UPGRADES[id].daily / 24, 0),
    };
    const cost = lines.power + lines.rent + lines.ports + lines.upgrades;
    return {
      ambient, supply, cooling, heat, cageKw, cageNameplateKw: nameplateWatts / 1000,
      feedKw: feedKw(state), revenue, cost, lines, racks, coolers, servers, online, latchChanges,
    };
  }

  function metrics(state) {
    const { revenue, cost, lines, servers, online, latchChanges, ...conditions } = deriveHour(state);
    const standing = state.standing + 1;
    return {
      ...conditions,
      revenueDay: revenue * 24,
      costDay: cost * 24,
      lines: Object.fromEntries(Object.entries(lines).map(([id, rate]) => [id, rate * 24])),
      next: Object.hasOwn(STANDINGS, standing) ? { standing, needs: standingNeeds(state, standing) } : null,
    };
  }

  function changeRep(state, amount) {
    state.rep = Math.max(0, Math.min(100, state.rep + amount));
  }

  function closeDay(state) {
    const revenue = state.day.revenue;
    state.stats.peakDay = Math.max(state.stats.peakDay, Math.floor(revenue / 100));
    let next = state.standing + 1;
    while (Object.hasOwn(STANDINGS, next) && standingNeeds(state, next, revenue).every(({ met }) => met)) {
      state.standing = next++;
    }
    state.lastDay = revenue;
    state.day = { revenue: 0, cost: 0 };
  }

  function tick(state, { away = false } = {}) {
    if (state.over) return state;
    const hour = deriveHour(state);

    // Settle the hour using the conditions before any latch changes.
    for (const unit of hour.latchChanges) {
      unit.hot = !unit.hot;
      if (unit.hot) changeRep(state, -2);
    }
    const revenue = cents(away && !owns(state, 'hands') ? hour.revenue / 2 : hour.revenue);
    const cost = cents(hour.cost);
    state.cash += revenue - cost;
    state.day.revenue += revenue;
    state.day.cost += cost;
    state.stats.earned += revenue;
    state.stats.spent += cost;

    if (hour.servers) {
      changeRep(state, hour.online === hour.servers ? 0.02 : -2 * (1 - hour.online / hour.servers));
    }

    state.t++;
    if (state.t % 24 === 0) closeDay(state);

    state.lowTicks = state.cash < -cents(BUDGETS[state.budget].credit) ? state.lowTicks + 1 : 0;
    if (state.lowTicks >= 72) state.over = 'repossessed';
    return state;
  }

  function advance(state, ticks, options) {
    const { earned, spent } = state.stats;
    let ran = 0;
    for (; ran < ticks && !state.over; ran++) tick(state, options);
    return {
      ticks: ran,
      revenue: (state.stats.earned - earned) / 100,
      cost: (state.stats.spent - spent) / 100,
      incidents: [],
      standing: state.standing,
    };
  }

  function awayTicks(elapsedMs) {
    if (!Number.isFinite(elapsedMs) || elapsedMs <= 0) return 0;
    return Math.min(Math.floor(elapsedMs / RULES.tickMs), RULES.awayCap);
  }

  function score(state) {
    return Math.min(state.stats.peakDay, RULES.scoreMax);
  }

  const core = { newGame, tick, advance, awayTicks, score, canPlace, place, lowestFreeU, sell, addBay, buyUpgrade, metrics };
  if (commonJS) {
    module.exports = core;
  } else {
    window.RackriseCore = core;
  }
}());
