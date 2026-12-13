/* Rackrise rules. Saved money is in cents; hourly projections use dollars. */
(function () {
  'use strict';

  const commonJS = typeof module !== 'undefined' && module.exports;
  const { PARTS, SITES, BUDGETS, UPGRADES, STANDINGS, THREATS, INCIDENT_RULES, RULES } = commonJS
    ? require('./rackrise-catalog.js')
    : window.RackriseCatalog;

  const cents = (dollars) => Math.round(dollars * 100);
  const refused = (reason) => ({ ok: false, reason });
  const owns = (state, id) => state.upgrades.includes(id);
  const known = (table, id) => typeof id === 'string' && Object.hasOwn(table, id);
  const validSeed = (seed) => typeof seed === 'string' && seed.length >= 1 && seed.length <= 16 &&
    !/[^A-Za-z0-9_.-]/.test(seed);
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
    if (!known(SITES, site) || !known(BUDGETS, budget) || !validSeed(seed)) return null;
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

  const outageIn = (state) => state.incidents.find(({ type }) => type === 'outage');

  function rackPower(state, bay, outage) {
    if (!outage) return { down: false, carried: false };
    const cover = outage.cover[bay] || 0;
    // The outage starts after its first tick has settled.
    const carried = cover > 0 && state.t - outage.t0 <= cover;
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
    for (const unit of units) {
      if (unit === placed || !isServer(unit)) continue;
      const target = { bay, unit: unit.id };
      const chance = incidentChance(state, 'cable', target);
      if (!chance) continue;
      if (draw(state) < chance) startIncident(state, 'cable', target);
      return;
    }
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
      const outage = outageIn(state);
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
    const outage = outageIn(state);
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
        const fan = state.incidents.some(({ type, stage, unit: target }) =>
          type === 'fan' && stage === 1 && target === unit.id);
        const temp = why ? rack.inlet : rack.inlet + 3 * unit.u / RULES.rackU + part.watts / part.u / 100 +
          (fan ? 6 : 0);
        const status = why ? 'off' : temp >= 35 ? 'throttled' : 'ok';
        const server = isServer(unit);
        if (unit.hot ? rack.inlet < 30 : server && temp >= 42) latchChanges.push(unit);
        if (server) {
          servers++;
          if (!why) {
            online++;
            const drive = state.incidents.some(({ type, stage, unit: target }) =>
              type === 'drive' && stage === 1 && target === unit.id);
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
      feedKw: feedKw(state), revenue, cost, lines, racks, coolers, servers, online, latchChanges, firewall,
    };
  }

  function metrics(state) {
    const { revenue, cost, lines, servers, online, latchChanges, firewall, ...conditions } = deriveHour(state);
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

  function stageResponses(incident) {
    return THREATS[incident.type].responses[incident.stage] || [];
  }

  function responses(state, incidentId) {
    const incident = state.incidents.find(({ id }) => id === incidentId);
    if (!incident) return [];
    const rack = state.bays[incident.bay];
    const discount = incident.unit !== null && rack?.kind === 'rack' &&
      rack.units.some(({ part }) => part === 'kvm1u');
    return stageResponses(incident).map(({ id, label, price }) => ({ id, label, price: discount ? price / 2 : price }));
  }

  function closeIncident(state, id) {
    state.incidents = state.incidents.filter((incident) => incident.id !== id);
  }

  function respond(state, incidentId, responseId) {
    if (state.over) return refused('over');
    const response = responses(state, incidentId).find(({ id }) => id === responseId);
    if (!response) return refused('gone');
    const price = cents(response.price);
    if (price > 0 && state.cash < price) return refused('cash');
    state.cash -= price;
    state.stats.spent += price;
    state.stats.answered++;
    closeIncident(state, incidentId);
    return { ok: true };
  }

  function eligibleTarget(state, kind, target) {
    if (!kind) return target == null || (target.bay === null && target.unit === null);
    if (!target || !validBay(state, target.bay)) return false;
    const bay = state.bays[target.bay];
    if (kind === 'cooler') return bay?.kind === 'cooler' && bay.id === target.unit;
    const unit = bay?.kind === 'rack' && bay.units.find(({ id }) => id === target.unit);
    return !!unit && (kind === 'drive' ? PARTS[unit.part].drives === true : isServer(unit));
  }

  function cableChance(state, target) {
    const rack = state.bays[target.bay];
    const unit = rack.units.find(({ id }) => id === target.unit);
    if (downReason(state, unit, rackPower(state, target.bay, outageIn(state)))) return 0;
    const servers = rack.units.filter(isServer).length;
    const managers = rack.units.filter(({ part }) => part === 'cable1u').length;
    return THREATS.cable.placeChance * (1 - Math.min(1, managers * 8 / servers));
  }

  function incidentRate(state, type, target) {
    if (state.over || !known(THREATS, type)) return 0;
    const threat = THREATS[type];
    if (state.standing < (threat.standing || 1) || !eligibleTarget(state, INCIDENT_RULES.targets[type], target)) return 0;
    if (state.incidents.some((incident) => incident.type === type &&
      incident.bay === (target?.bay ?? null) && incident.unit === (target?.unit ?? null))) return 0;
    if (state.incidents.length >= RULES.maxIncidents) return 0;
    if (threat.responses[1]?.length &&
        state.incidents.filter((incident) => stageResponses(incident).length).length >= RULES.maxAnswerable) return 0;
    if (type === 'cable') return cableChance(state, target);
    return (threat.siteKey ? SITES[state.site][threat.siteKey] : threat.chance) / 24;
  }

  function incidentChance(state, type, target, hour) {
    const chance = incidentRate(state, type, target);
    if (!chance || type !== 'fan') return chance;
    // The tick pass uses the temperature measured before its thermal latch changes.
    const rack = (hour || deriveHour(state)).racks.find(({ bay }) => bay === target.bay);
    const { temp } = rack.units.find(({ id }) => id === target.unit);
    return chance * (temp >= 35 ? 3 : 1);
  }

  function outageCover(state, duration) {
    return state.bays.map((bay) => {
      if (bay?.kind !== 'rack') return 0;
      const kwh = bay.units.reduce((sum, { part }) => sum + (PARTS[part].kwh || 0), 0);
      if (kwh && owns(state, 'generator')) return duration;
      return Math.floor(kwh / Math.max(0.1, rackLimits(bay.units).watts / 1000));
    });
  }

  function startIncident(state, type, target) {
    if (!incidentRate(state, type, target)) return null;
    const threat = THREATS[type];
    const firewall = (type === 'intrusion' || type === 'ddos') && deriveHour(state).firewall;
    if (type === 'intrusion' && firewall) {
      changeRep(state, INCIDENT_RULES.intrusion.blockedRep);
      state.log.push({ t: state.t, text: 'Firewall blocked an intrusion.' });
      if (state.log.length > RULES.logLines) state.log.shift();
      return null;
    }

    let duration = threat.duration;
    if (type === 'outage' && owns(state, 'generator')) duration = threat.generatorDuration;
    if (type === 'ddos' && firewall) duration = threat.firewallDuration;
    if (Array.isArray(duration)) {
      const [min, max] = duration;
      duration = min + Math.floor(draw(state) * (max - min + 1));
    }
    const incident = {
      id: state.nextId++, type, bay: target?.bay ?? null, unit: target?.unit ?? null,
      t0: state.t, since: state.t, until: duration === null ? null : state.t + duration,
      deadline: threat.deadline === null ? null : state.t + threat.deadline * (owns(state, 'monitoring') ? 1.5 : 1),
      stage: 1, cover: type === 'outage' ? outageCover(state, duration) : null,
    };
    state.incidents.push(incident);
    return incident;
  }

  function settleAudit(state) {
    const { passRep, failRep } = INCIDENT_RULES.audit;
    const passed = owns(state, 'locks') && state.incidents.length === 0 &&
      deriveHour(state).racks.every(({ units }) => units.every(({ temp }) => temp < 30));
    changeRep(state, passed ? passRep : failRep);
    if (passed) {
      state.cash += state.lastDay;
      state.stats.earned += state.lastDay;
    }
  }

  function missDeadline(state, incident) {
    if (stageResponses(incident).length) state.stats.missed++;
    changeRep(state, INCIDENT_RULES[incident.type]?.missedRep || 0);
    if (incident.type === 'intrusion') {
      const { minFine, fineRate } = INCIDENT_RULES.intrusion;
      const fine = Math.max(cents(minFine), Math.round(state.cash * fineRate));
      state.cash -= fine;
      state.stats.spent += fine;
      closeIncident(state, incident.id);
    } else {
      incident.stage = 2;
      incident.since = state.t;
      incident.deadline = null;
    }
  }

  function* incidentTargets(state, kind) {
    if (!kind) {
      yield null;
      return;
    }
    for (const [bay, slot] of state.bays.entries()) {
      if (kind === 'cooler' && slot?.kind === 'cooler') yield { bay, unit: slot.id };
      if (kind !== 'cooler' && slot?.kind === 'rack') {
        for (const unit of orderedUnits(slot)) yield { bay, unit: unit.id };
      }
    }
  }

  function runIncidents(state, quiet, hour) {
    const ordered = [...state.incidents].sort((a, b) => a.id - b.id);
    if (owns(state, 'noc')) {
      for (const incident of ordered) {
        const [response] = stageResponses(incident);
        if (response && state.t - incident.since >= 2) respond(state, incident.id, response.id);
      }
    }

    const open = new Set(state.incidents);
    const ended = ordered.filter((incident) => open.has(incident) && incident.until != null && incident.until <= state.t);
    for (const incident of ended) closeIncident(state, incident.id);
    for (const incident of ended) {
      if (incident.type === 'audit') settleAudit(state);
    }

    for (const incident of ordered) {
      if (state.incidents.includes(incident) && incident.deadline != null && incident.deadline <= state.t) {
        missDeadline(state, incident);
      }
    }
    if (quiet) return null;
    for (const type of Object.keys(THREATS)) {
      if (type === 'cable') continue;
      for (const target of incidentTargets(state, INCIDENT_RULES.targets[type])) {
        const chance = incidentChance(state, type, target, hour);
        if (chance && draw(state) < chance) return startIncident(state, type, target);
      }
    }
    return null;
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

  function settleTick(state, { away = false, quiet = false } = {}) {
    if (state.over) return null;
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

    const started = runIncidents(state, quiet, hour);
    state.t++;
    if (state.t % 24 === 0) closeDay(state);

    state.lowTicks = state.cash < -cents(BUDGETS[state.budget].credit) ? state.lowTicks + 1 : 0;
    if (state.lowTicks >= 72) state.over = 'repossessed';
    return started;
  }

  function tick(state, options) {
    settleTick(state, options);
    return state;
  }

  function advance(state, ticks, options) {
    const { earned, spent } = state.stats;
    const incidents = [];
    let ran = 0;
    for (; ran < ticks && !state.over; ran++) {
      const started = settleTick(state, options);
      if (started) incidents.push(started.type);
    }
    return {
      ticks: ran,
      revenue: (state.stats.earned - earned) / 100,
      cost: (state.stats.spent - spent) / 100,
      incidents,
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

  function savedInteger(value, min = Number.MIN_SAFE_INTEGER, max = Number.MAX_SAFE_INTEGER) {
    return Number.isSafeInteger(value) && !Object.is(value, -0) && value >= min && value <= max;
  }

  const savedCounter = (value) => savedInteger(value, 0, 1e9);
  const savedMoney = (value) => savedInteger(value, -1e13, 1e13);
  const record = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);

  function restoreBay(value, claimId) {
    if (!record(value)) return null;
    if (value.kind === 'cooler' && claimId(value.id)) return { kind: 'cooler', id: value.id };
    if (value.kind !== 'rack' || !Array.isArray(value.units) || value.units.length > RULES.rackU) return null;
    const rack = emptyRack();
    for (let i = 0; i < value.units.length; i++) {
      const unit = value.units[i];
      if (!record(unit)) return null;
      const { id, part, u, hot } = unit;
      if (!claimId(id) || !known(PARTS, part) || !fits(rack, u, PARTS[part]) || typeof hot !== 'boolean') return null;
      rack.units.push({ id, part, u, hot });
    }
    return rack;
  }

  function restoreIncident(value, state, claimId) {
    if (!record(value)) return null;
    const { id, type, bay, unit, t0, since, until, deadline, stage, cover } = value;
    if (!claimId(id) || !known(THREATS, type)) return null;
    const threat = THREATS[type];
    if (stage !== 1 && (stage !== 2 || !threat.responses[2])) return null;
    const kind = INCIDENT_RULES.targets[type];
    if ((kind && !savedInteger(bay, 0, state.bays.length - 1)) || !eligibleTarget(state, kind, { bay, unit })) {
      return null;
    }
    if (!savedInteger(t0) || !savedInteger(since, t0, state.t) ||
        (threat.duration === null ? until !== null : !savedInteger(until)) ||
        (threat.deadline === null || stage === 2 ? deadline !== null : !savedInteger(deadline))) return null;

    let coverCopy = null;
    if (type === 'outage') {
      if (!Array.isArray(cover) || cover.length !== state.bays.length) return null;
      coverCopy = [];
      for (let i = 0; i < cover.length; i++) {
        if (!savedInteger(cover[i], 0, 1000)) return null;
        coverCopy.push(cover[i]);
      }
    } else if (cover !== null) {
      return null;
    }
    return { id, type, bay, unit, t0, since, until, deadline, stage, cover: coverCopy };
  }

  function restore(value) {
    if (!record(value)) return null;
    const { v, seed, rng, site, budget, t, cash, rep, standing, nextId, lastDay, lowTicks, over } = value;
    if (v !== 1 || !known(SITES, site) || !known(BUDGETS, budget) || !validSeed(seed) ||
        !savedInteger(rng, 0, 4294967295) || !savedCounter(t) || !savedCounter(nextId) || !savedCounter(lowTicks) ||
        !savedMoney(cash) || !savedMoney(lastDay) || !Number.isFinite(rep) || rep < 0 || rep > 100 ||
        !savedInteger(standing, 1, 5) || (over !== null && over !== 'repossessed')) return null;

    if (!record(value.day) || !record(value.stats)) return null;
    const { revenue, cost } = value.day;
    const { peakDay, earned, spent, answered, missed } = value.stats;
    if (!savedMoney(revenue) || !savedMoney(cost) || !savedMoney(earned) || !savedMoney(spent) ||
        !savedInteger(peakDay, 0, RULES.scoreMax) || !savedCounter(answered) || !savedCounter(missed)) return null;

    const upgrades = [];
    if (!Array.isArray(value.upgrades) || value.upgrades.length > Object.keys(UPGRADES).length) return null;
    for (let i = 0; i < value.upgrades.length; i++) {
      const id = value.upgrades[i];
      if (!known(UPGRADES, id) || upgrades.includes(id)) return null;
      upgrades.push(id);
    }
    if (upgrades.some((id) => UPGRADES[id].needs && !upgrades.includes(UPGRADES[id].needs))) return null;

    const ids = new Set();
    function claimId(id) {
      if (!savedInteger(id, 1, nextId - 1) || ids.has(id)) return false;
      ids.add(id);
      return true;
    }

    const bays = [];
    const cageSize = RULES.bays.findLast((size) => upgrades.includes('cage' + size)) ?? RULES.bays[0];
    if (!Array.isArray(value.bays) || value.bays.length !== cageSize) return null;
    for (let i = 0; i < cageSize; i++) {
      const bay = value.bays[i];
      const restored = bay === null ? null : restoreBay(bay, claimId);
      if (bay !== null && restored === null) return null;
      bays.push(restored);
    }

    const incidents = [];
    if (!Array.isArray(value.incidents) || value.incidents.length > RULES.maxIncidents) return null;
    const location = { bays, t };
    for (let i = 0; i < value.incidents.length; i++) {
      const incident = restoreIncident(value.incidents[i], location, claimId);
      if (!incident) return null;
      incidents.push(incident);
    }

    const log = [];
    if (!Array.isArray(value.log) || value.log.length > RULES.logLines) return null;
    for (let i = 0; i < value.log.length; i++) {
      const line = value.log[i];
      if (!record(line) || !savedInteger(line.t) || typeof line.text !== 'string' || line.text.length > RULES.logText) {
        return null;
      }
      log.push({ t: line.t, text: line.text });
    }

    return {
      v, seed, rng, site, budget, t, cash, rep, standing, bays, upgrades, incidents, nextId,
      day: { revenue, cost }, lastDay, stats: { peakDay, earned, spent, answered, missed }, lowTicks, over, log,
    };
  }

  const core = {
    newGame, tick, advance, awayTicks, score, restore, canPlace, place, lowestFreeU, sell, addBay, buyUpgrade, metrics,
    startIncident, incidentChance, responses, respond,
  };
  if (commonJS) {
    module.exports = core;
  } else {
    window.RackriseCore = core;
  }
}());
