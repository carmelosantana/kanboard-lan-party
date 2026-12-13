// Rackrise: the page. It owns time, the SDK calls and the DOM; every rule is in rackrise-core.js.
(function () {
  'use strict';

  var Catalog = window.RackriseCatalog, Core = window.RackriseCore, View = window.RackriseView;
  var PARTS = Catalog.PARTS, SITES = Catalog.SITES, RULES = Catalog.RULES;
  var money = View.money;

  // ---- words ---------------------------------------------------------------------------------------
  var PART_ORDER = ['node1u', 'store2u', 'dense2u', 'gpu4u', 'blade10u', 'switch1u', 'pdu1u', 'ups2u', 'blank1u',
    'cable1u', 'patch1u', 'fw1u', 'kvm1u'];
  var PART_TEXT = {
    node1u: 'The workhorse. Sells compute by the day.',
    store2u: 'Twelve drive bays. Steady income; drives fail now and then.',
    dense2u: 'Four servers in two units. Earns well, runs hot.',
    gpu4u: 'Top earner per unit, and a three-kilowatt heater.',
    blade10u: 'Sixteen blades in one chassis. Needs power, ports and cold air to match.',
    switch1u: 'Every server needs ports in its own rack.',
    pdu1u: 'Adds 4 kW to this rack\'s power capacity.',
    ups2u: 'Carries its rack through a power cut, for a while.',
    blank1u: 'Fills a gap so hot air can\'t loop back to the front.',
    cable1u: 'Tidy cables: fewer knocked plugs when you install. One covers 8 servers.',
    patch1u: 'Structured cabling: this rack\'s ports cost half.',
    fw1u: 'Blunts floods of junk traffic and stops break-ins for the whole cage.',
    kvm1u: 'A console in the rack: fixes on its units cost half.'
  };
  var SITE_TEXT = {
    fjord: 'Cold air and cheap hydro, far from customers. Almost nothing goes wrong with the weather.',
    harbor: 'A city full of customers who pay well. Rent and power cost the most.',
    mesa: 'Cheap desert land. Heatwaves and dust test your cooling.',
    prairie: 'Middle of everything. Storms take the grid down more than anywhere.'
  };
  var BUDGET_TEXT = {
    seed: ['Seed round', 'Enough for a careful start.'],
    shoestring: ['Shoestring', 'One switch, a few servers, no mistakes.'],
    backed: ['Well backed', 'Room to build fast and fail expensively.']
  };
  var UPGRADE_TEXT = {
    feed2: ['25 kW feed', 'The cage can draw 25 kW.'],
    feed3: ['60 kW feed', 'The cage can draw 60 kW.'],
    feed4: ['150 kW feed', 'The cage can draw 150 kW.'],
    feed5: ['300 kW feed', 'The cage can draw 300 kW.'],
    cage4: ['Four bays', 'Take the next two bays.'],
    cage6: ['Six bays', 'Take two more bays.'],
    cage8: ['Eight bays', 'The whole row.'],
    monitoring: ['Sensors', 'Earlier warnings: deadlines are half as long again.'],
    hands: ['Remote hands', 'Full revenue while you are away.'],
    locks: ['Badge reader and cameras', 'Lets you pass customer audits.'],
    containment: ['Hot-aisle containment', 'Much less hot air loops back through gaps.'],
    generator: ['Generator contract', 'Power cuts last one hour.'],
    noc: ['Night operations desk', 'Answers alerts for you, at the listed price.']
  };
  var INCIDENT_TEXT = {
    heatwave: ['Heatwave', 'It is 9 °C hotter outside. Cooling loses capacity.'],
    outage: ['Power cut', 'The grid is down. Racks run on their UPS until it is spent; coolers are off.'],
    spike: ['Power price spike', 'Power costs double until the market settles.'],
    dust: ['Clogged filters', 'Dust is choking the cooling: a quarter of it is gone.'],
    drive: ['Failed drive', 'The array is degraded and earns less. A second failure takes it down.'],
    fan: ['Failed fan', 'The unit runs 6 °C hotter. Leave it and the server fails.'],
    psu: ['Dead power supply', 'The unit is off.'],
    cooler: ['Cooler fault', 'This cooler is off.'],
    ddos: ['Traffic flood', 'Junk traffic is drowning your customers.'],
    intrusion: ['Break-in attempt', 'Someone is working on a way in. Patch before they manage.'],
    audit: ['Customer audit', 'An auditor arrives soon: locked cage, cool units, no open alerts.'],
    cable: ['Knocked cable', 'A plug came loose while you were installing.']
  };
  var REASON = {
    over: 'The cage was repossessed.', bay: 'That bay cannot take it.', part: 'Unknown part.', fit: 'No room there.',
    cash: 'Not enough cash.', rackPower: 'This rack can\'t carry the load. Add a power strip.',
    feed: 'The cage feed is full. Upgrade the feed.', ports: 'No free switch ports in this rack. Add a switch.',
    gone: 'That is already gone.', owned: 'Already owned.', needs: 'Needs the step before it.',
    kind: 'That can\'t go there.', id: 'Unknown upgrade.'
  };

  function reasonText(res, standing) {
    if (res.reason === 'locked') { return 'Unlocks at ' + Catalog.STANDINGS[standing].name + '.'; }
    return REASON[res.reason] || 'Not possible.';
  }

  // ---- tiny DOM helpers ------------------------------------------------------------------------------
  function $(id) { return document.getElementById(id); }
  function el(tag, attrs, kids) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') { node.textContent = attrs[k]; }
      else if (k === 'on') { Object.keys(attrs.on).forEach(function (ev) { node.addEventListener(ev, attrs.on[ev]); }); }
      else if (attrs[k] === true) { node.setAttribute(k, ''); }
      else if (attrs[k] !== false && attrs[k] != null) { node.setAttribute(k, attrs[k]); }
    });
    (kids || []).forEach(function (kid) { if (kid) { node.appendChild(typeof kid === 'string' ? document.createTextNode(kid) : kid); } });
    return node;
  }
  function fill(node, kids) {
    while (node.firstChild) { node.removeChild(node.firstChild); }
    kids.forEach(function (kid) { if (kid) { node.appendChild(kid); } });
  }

  // ---- state of the page -----------------------------------------------------------------------------
  var info = null;          // LanParty.ready()
  var state = null;         // the core's state
  var metrics = null;
  var sent = 0;             // the peak the board last accepted
  var owed = null;          // a finished cage's best day the board has not had yet: {score, mode, level, seed}
  var lastScoreAt = 0;      // ms; the page load or the last accepted score
  var speed = 1, acc = 0, lastFrame = 0, lastOverlay = 0, hiddenAt = 0;
  var selectedBay = 0, selectedUnit = 0, placing = null, hover = null;
  var tab = 'build', zoomed = false, narrow = false;
  var renderer = null, lay = null, baseDirty = true, layoutDirty = true;
  var saving = false, saveDirty = false, lastSaveAt = 0;
  var sigs = {};
  var choice = { site: 'fjord', budget: 'seed' };
  var toastTimer = 0;
  var VERSION = (/[?&]v=([^&]+)/.exec((document.currentScript || {}).src || '') || [0, '1'])[1];
  var prefs = { lights: true, sound: false };   // saved with the game
  var sound = new window.RackriseSound.Player(function (name) {
    var audio = new Audio('sounds/' + name + '.mp3?v=' + VERSION);
    audio.preload = 'auto';
    return audio;
  });
  var heard = { incident: 0, standing: 1 };   // what the last frame had already announced

  function toast(text) {
    var t = $('toast');
    t.textContent = text;
    t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.hidden = true; }, 3800);
  }

  function show(screen) {
    ['loading', 'start', 'play'].forEach(function (id) { $(id).hidden = id !== screen; });
  }

  var dialogDone = null;
  function ask(title, text, lines, ok, cancel) {
    $('dialog-title').textContent = title;
    $('dialog-text').textContent = text;
    fill($('dialog-list'), (lines || []).map(function (l) {
      return el('li', {}, [el('span', { text: l[0] }), el('span', { class: 'num', text: l[1] })]);
    }));
    $('dialog-ok').textContent = ok;
    $('dialog-cancel').textContent = cancel || '';
    $('dialog-cancel').hidden = !cancel;
    $('dialog').hidden = false;
    $('dialog-ok').focus();
    return new Promise(function (resolve) { dialogDone = resolve; });
  }
  function closeDialog(answer) {
    $('dialog').hidden = true;
    var done = dialogDone;
    dialogDone = null;
    if (done) { done(answer); }
  }

  // ---- saving and scores -----------------------------------------------------------------------------
  function envelope() { return { v: 1, savedAt: Date.now(), sent: sent, prefs: prefs, owed: owed, state: state }; }

  var savingDone = Promise.resolve();
  /** Saves the envelope. One save is in flight at a time; a call during one waits for it, then saves again. */
  function save(evenEmpty) {
    if (!state && !owed && !evenEmpty) { return Promise.resolve(); }
    if (saving) { saveDirty = true; return savingDone; }
    saving = true;
    saveDirty = false;
    lastSaveAt = Date.now();
    savingDone = LanParty.save(envelope()).catch(function (e) {
      if (e && e.code !== 'rate_limited') { toast('Could not save: ' + (e.message || e.code)); }
    }).then(function () {
      saving = false;
      if (saveDirty) { return save(true); }
    });
    return savingDone;
  }

  // LAN Party refuses a score sooner than 60 s after the page loaded or the last accepted one.
  function submitPeak() {
    var peak = Core.score(state);
    if (peak <= sent || Date.now() - lastScoreAt < 61000) { return Promise.resolve(false); }
    lastScoreAt = Date.now();
    return LanParty.submitScore({ score: peak, mode: state.budget, level: state.site, seed: state.seed })
      .then(function () { sent = peak; return save().then(function () { return true; }); })   // so the next visit does not send it again
      .catch(function () { return false; });
  }

  /**
   * A cage that ended with a best day the board has not seen leaves it in `owed`, saved with the game. It goes
   * out as soon as the 61 s rule allows, in this visit or the next.
   */
  var owedTimer = 0, owedTries = 0;
  function settleOwed() {
    clearTimeout(owedTimer);
    if (!owed) { return; }
    var wait = 61000 - (Date.now() - lastScoreAt);
    if (wait > 0) { owedTimer = setTimeout(settleOwed, wait + 50); return; }
    var debt = owed;
    lastScoreAt = Date.now();
    LanParty.submitScore({ score: debt.score, mode: debt.mode, level: debt.level, seed: debt.seed }).then(function () {
      if (owed === debt) { owed = null; }
      save(true);
    }, function (e) {
      // A refusal that will not change (too high, no such mode) is dropped; anything else is tried again.
      if (e && e.code !== 'rate_limited' && e.code !== 'missing') { if (owed === debt) { owed = null; save(true); } return; }
      if (++owedTries < 3) { owedTimer = setTimeout(settleOwed, 61000); }   // otherwise the next visit tries
    });
  }

  // ---- the start screen --------------------------------------------------------------------------------
  function randomSeed() {
    var chars = 'abcdefghjkmnpqrstuvwxyz23456789', out = '';
    for (var i = 0; i < 8; i++) { out += chars[Math.floor(Math.random() * chars.length)]; }
    return out;
  }

  function risk(p) { return p >= 0.04 ? 'often' : p >= 0.015 ? 'sometimes' : p > 0.005 ? 'rarely' : 'almost never'; }

  function drawChoices() {
    fill($('sites'), Object.keys(SITES).map(function (id) {
      var s = SITES[id];
      return el('button', {
        type: 'button', class: 'choice', role: 'radio', 'aria-checked': String(choice.site === id), 'data-site': id,
        on: { click: function () { choice.site = id; drawChoices(); } }
      }, [
        el('span', { class: 'name', text: s.name }),
        el('span', { class: 'muted', text: SITE_TEXT[id] }),
        el('dl', {}, [
          el('dt', { text: 'Outside' }), el('dd', { text: (s.mean - s.season) + ' to ' + (s.mean + s.season + s.dayAmp) + ' °C' }),
          el('dt', { text: 'Power' }), el('dd', { text: '$' + s.powerRate + ' /kW·day' }),
          el('dt', { text: 'Prices' }), el('dd', { text: '× ' + s.price.toFixed(2) }),
          el('dt', { text: 'Rent' }), el('dd', { text: '$' + s.rent + ' /bay·day' }),
          el('dt', { text: 'Heatwaves' }), el('dd', { text: risk(s.heatwave) }),
          el('dt', { text: 'Power cuts' }), el('dd', { text: risk(s.outage) }),
          el('dt', { text: 'Dust' }), el('dd', { text: risk(s.dust) })
        ])
      ]);
    }));
    fill($('budgets'), Object.keys(Catalog.BUDGETS).map(function (id) {
      var b = Catalog.BUDGETS[id];
      return el('button', {
        type: 'button', class: 'choice', role: 'radio', 'aria-checked': String(choice.budget === id), 'data-budget': id,
        on: { click: function () { choice.budget = id; drawChoices(); } }
      }, [
        el('span', { class: 'name', text: BUDGET_TEXT[id][0] }),
        el('span', { class: 'muted', text: BUDGET_TEXT[id][1] }),
        el('dl', {}, [
          el('dt', { text: 'Cash' }), el('dd', { text: money(b.cash) }),
          el('dt', { text: 'Credit line' }), el('dd', { text: money(b.credit) })
        ])
      ]);
    }));
  }

  function startScreen(saved) {
    show('start');
    applyPrefs();
    drawChoices();
    $('seed').value = (info.challenge && info.challenge.seed) || randomSeed();
    if (info.challenge && SITES[info.challenge.level]) {
      choice.site = info.challenge.level;
      drawChoices();
      $('challenge-note').textContent = 'Challenge: ' + SITES[choice.site].name + ', seed ' + info.challenge.seed + '. Same site, same luck.';
      $('challenge-note').hidden = false;
    }
    $('resume').hidden = !saved;
    if (saved) {
      var s = saved.state;
      $('resume-text').textContent = SITES[s.site].name + ', day ' + (Math.floor(s.t / 24) + 1) + ', ' +
        money(s.cash / 100) + ' in the bank, best day ' + money(s.stats.peakDay) + '.';
      $('continue').onclick = function () { resume(saved); };
    }
    $('begin').onclick = function () {
      var seed = $('seed').value.trim() || randomSeed();
      var fresh = Core.newGame({ site: choice.site, budget: choice.budget, seed: seed });
      if (!fresh) { toast('A seed is 1 to 16 letters, digits, dots, dashes or underscores.'); return; }
      var go = function () { state = fresh; sent = 0; enterPlay(); save(); };
      if (saved) {
        ask('Start over?', 'Your running cage will be given up.', null, 'Start a new cage', 'Keep my cage')
          .then(function (yes) { if (yes) { go(); } });
      } else { go(); }
    };
  }

  function resume(saved) {
    state = saved.state;
    sent = saved.sent;
    var ticks = Core.awayTicks(Date.now() - saved.savedAt);
    var report = ticks > 0 && !state.over ? Core.advance(state, ticks, { away: true }) : null;
    enterPlay();
    if (report && report.ticks >= 24) { awayCard(report); }
    save();
  }

  function awayCard(report) {
    var counts = {};
    report.incidents.forEach(function (t) { counts[t] = (counts[t] || 0) + 1; });
    var lines = [['Earned', money(report.revenue)], ['Spent', money(report.cost)]];
    Object.keys(counts).forEach(function (t) { lines.push([INCIDENT_TEXT[t][0], '× ' + counts[t]]); });
    var days = Math.floor(report.ticks / 24);
    ask('While you were away', days + (days === 1 ? ' day' : ' days') + ' passed in the cage' +
      (state.upgrades.indexOf('hands') < 0 ? ', at half revenue with nobody on site.' : '.'), lines, 'Back to work');
  }

  // ---- play ------------------------------------------------------------------------------------------------
  function enterPlay() {
    show('play');
    $('hud-site').textContent = SITES[state.site].name;
    selectedBay = 0; selectedUnit = 0; placing = null; hover = null;
    acc = 0; lastFrame = 0; sigs = {};
    baseDirty = layoutDirty = true;
    if (!renderer) {
      renderer = new View.Renderer($('cage-base'), $('cage-live'), function () { baseDirty = true; });
      requestAnimationFrame(frame);
    }
    refresh();
    setTimeout(function () { var w = $('cage-wrap'); w.scrollTop = w.scrollHeight; }, 0);
    listen();
    applyPrefs();
    if (state.over) { gameOver(); }
  }

  /** The core names an upgrade a standing needs by its id; the player sees its name. */
  function needLabel(label) {
    var id = /^Upgrade: (\w+)$/.exec(label);
    return id && UPGRADE_TEXT[id[1]] ? UPGRADE_TEXT[id[1]][0] : label.replace(/^\$(\d+)/, function (m, n) { return money(Number(n)); });
  }

  // ---- lights and sound --------------------------------------------------------------------------------------
  function newestIncident() {
    return state.incidents.reduce(function (max, i) { return Math.max(max, i.id); }, 0);
  }
  /** Marks everything in the state as already heard, so loading a game or coming back does not replay it. */
  function listen() {
    heard.incident = newestIncident();
    heard.standing = state.standing;
  }
  /** Plays what happened since the last call: a new alert, a power cut, a new standing. */
  function announce() {
    var newest = newestIncident();
    if (newest > heard.incident) {
      var cut = state.incidents.some(function (i) { return i.id > heard.incident && i.type === 'outage'; });
      sound.play(cut ? 'powerdown' : 'alert');
    }
    if (state.standing > heard.standing) { sound.play('rise'); }
    listen();
  }
  function applyPrefs() {
    document.body.classList.toggle('lights-off', !prefs.lights && !$('play').hidden);
    $('lights').setAttribute('aria-pressed', String(!prefs.lights));
    $('lights').textContent = prefs.lights ? 'Lights off' : 'Lights on';
    $('sound').setAttribute('aria-pressed', String(prefs.sound));
    $('sound').textContent = prefs.sound ? 'Sound on' : 'Sound off';
    sound.set(prefs.sound && !$('play').hidden);
    sound.quiet(document.hidden || !state || state.over);
    baseDirty = true;
  }
  function setPref(name, value) {
    prefs[name] = value;
    applyPrefs();
    if (name === 'lights') { sound.play('switch'); }
    saveDirty = true;
    save();
  }

  function gameOver() {
    sound.quiet(true);
    var ended = state, peak = Core.score(state);
    submitPeak().then(function (accepted) {
      // Refused only for being too soon after the last score: keep it, and send it when the rule allows.
      if (!accepted && peak > sent && !owed) {
        owed = { score: peak, mode: ended.budget, level: ended.site, seed: ended.seed };
        save();
        settleOwed();
      }
    });
    ask('Repossessed', 'The cage ran past its credit line for three days and the landlord took it back. Best day: ' +
      money(state.stats.peakDay) + '.', null, 'Start a new cage').then(function () {
      state = null;
      sent = 0;
      document.body.classList.remove('lights-off');
      sound.set(false);
      save(true);
      startScreen(null);
    });
  }

  function changed(redraw) {
    metrics = Core.metrics(state);
    if (redraw) { baseDirty = true; }
    refresh();
    saveDirty = true;
    setTimeout(function () { if (saveDirty) { save(); } }, 1200);
  }

  function relayout() {
    var wrap = $('cage-wrap');
    narrow = window.matchMedia('(max-width: 860px)').matches;
    var only = narrow ? selectedBay : null;
    var fit = View.fitScale(wrap.clientWidth - 2, wrap.clientHeight - 2, state.bays, only);
    var scale = narrow ? fit.byWidth : Math.max(0.24, Math.min(0.62, fit.byHeight)) * (zoomed ? 1.9 : 1);
    lay = View.layout(state.bays, { scale: scale, only: only });
    renderer.resize(lay, Math.min(2, window.devicePixelRatio || 1));
    layoutDirty = false;
    baseDirty = true;
  }

  function incidentMarks() {
    var units = {};
    state.incidents.forEach(function (i) { if (i.unit != null) { units[i.unit] = i.stage; } });
    return units;
  }

  function frame(now) {
    requestAnimationFrame(frame);
    if (!state || $('play').hidden) { return; }
    if (!lastFrame) { lastFrame = now; }
    var dt = Math.min(now - lastFrame, 2000);
    lastFrame = now;
    if (speed > 0 && !state.over && $('dialog').hidden) {
      acc += dt * speed;
      var ran = 0, day = Math.floor(state.t / 24);
      while (acc >= RULES.tickMs && ran < 12) {
        Core.tick(state);
        acc -= RULES.tickMs;
        ran++;
      }
      if (ran) {
        metrics = Core.metrics(state);
        announce();
        refresh();
        if (Math.floor(state.t / 24) !== day) { submitPeak(); }
        if (state.over) { gameOver(); }
        if (Date.now() - lastSaveAt > 30000) { save(); }
      }
    }
    if (layoutDirty) { relayout(); }
    if (baseDirty) { renderer.drawBase(state, { dark: !prefs.lights }); baseDirty = false; lastOverlay = 0; }
    if (now - lastOverlay > 110) {
      lastOverlay = now;
      var ghost = null;
      if (placing && hover && hover.u > 0) {
        var res = Core.canPlace(state, hover.bay, hover.u, placing);
        ghost = { bay: hover.bay, u: hover.u, part: placing, ok: res.ok };
      }
      renderer.drawOverlay(state, metrics, {
        now: now, selectedBay: selectedBay, selectedUnit: selectedUnit, ghost: ghost, incidentUnits: incidentMarks(),
        outage: state.incidents.some(function (i) { return i.type === 'outage'; }), dark: !prefs.lights
      });
    }
  }

  // ---- panels -------------------------------------------------------------------------------------------------
  var pressing = false;   // a pointer is down: a rebuild now would swallow the click
  /**
   * Rebuilds a pane when its signature changes. Not while a pointer is down on the page, and the button that had
   * the keyboard focus gets it back (the same button by position), so the panels stay usable while the clock runs.
   */
  function once(key, sig, build) {
    if (sigs[key] === sig || pressing) { return; }
    sigs[key] = sig;
    var active = document.activeElement, pane = active && active.closest ? active.closest('.pane, .bay-tabs') : null;
    var at = pane ? Array.prototype.indexOf.call(pane.querySelectorAll('button'), active) : -1;
    build();
    if (pane && at >= 0 && !pane.contains(document.activeElement)) {
      var again = pane.querySelectorAll('button')[at];
      if (again && !again.disabled) { again.focus({ preventScroll: true }); }
    }
  }

  function refresh() {
    if (!metrics) { metrics = Core.metrics(state); }
    var m = metrics;
    var hottest = 0;
    m.racks.forEach(function (r) { r.units.forEach(function (u) { if (PARTS[unitPart(u.id)].kind === 'server') { hottest = Math.max(hottest, u.temp); } }); });
    var net = m.revenueDay - m.costDay;
    setStat('hud-cash', money(state.cash / 100), state.cash < 0 ? 'bad' : '');
    setStat('hud-net', (net >= 0 ? '+' : '') + money(net), net < 0 ? 'bad' : 'good');
    setStat('hud-power', m.cageNameplateKw.toFixed(1) + ' / ' + m.feedKw + ' kW', m.cageNameplateKw > m.feedKw * 0.9 ? 'warn' : '');
    setStat('hud-temp', hottest ? hottest.toFixed(1) + ' °C' : '—', hottest >= 35 ? 'bad' : hottest >= 30 ? 'warn' : '');
    setStat('hud-rep', state.rep.toFixed(0), state.rep < 50 ? 'warn' : '');
    setStat('hud-standing', Catalog.STANDINGS[state.standing].name, '');
    var hour = state.t % 24;
    setStat('hud-clock', 'Day ' + (Math.floor(state.t / 24) + 1) + ', ' + (hour < 10 ? '0' : '') + hour + ':00', '');
    var answerable = state.incidents.length;
    $('alert-count').hidden = answerable === 0;
    $('alert-count').textContent = String(answerable);
    once('bays', state.bays.map(function (b) { return b ? b.kind[0] : '-'; }).join('') + '|' + selectedBay, drawBayTabs);
    once('placing', String(placing), function () {
      $('placing').hidden = !placing;
      if (placing) { $('placing').textContent = 'Placing ' + PARTS[placing].name + ': pick a free rack unit, or press Escape to stop.'; }
    });
    if (tab === 'build') { once('build', buildSig(), drawBuild); }
    if (tab === 'rack') { once('rack', rackSig(), drawRack); }
    if (tab === 'alerts') { once('alerts', JSON.stringify(state.incidents) + '|' + state.t + '|' + Math.floor(state.cash / 100), drawAlerts); }
    if (tab === 'cage') { once('cage', cageSig(), drawCage); }
    if (tab === 'ledger') { once('ledger', state.t + '|' + state.cash, drawLedger); }
  }

  function setStat(id, text, cls) {
    var node = $(id);
    if (node.textContent !== text) { node.textContent = text; }
    node.className = 'v' + (cls ? ' ' + cls : '');
  }

  function unitPart(id) {
    for (var b = 0; b < state.bays.length; b++) {
      var bay = state.bays[b];
      if (!bay || bay.kind !== 'rack') { continue; }
      for (var i = 0; i < bay.units.length; i++) { if (bay.units[i].id === id) { return bay.units[i].part; } }
    }
    return 'blank1u';
  }

  function drawBayTabs() {
    fill($('bay-tabs'), state.bays.map(function (bay, i) {
      var label = bay ? (bay.kind === 'cooler' ? 'Cooler ' : 'Rack ') + (i + 1) : 'Bay ' + (i + 1);
      return el('button', {
        type: 'button', 'aria-pressed': String(selectedBay === i), text: label,
        on: { click: function () { selectBay(i, true); } }
      });
    }));
  }

  function selectBay(i, openRack) {
    selectedBay = i;
    selectedUnit = 0;
    if (narrow) { layoutDirty = true; }
    if (openRack && (!state.bays[i] || state.bays[i].kind !== 'rack')) { setTab('rack'); }
    refresh();
  }

  function setTab(name) {
    tab = name;
    ['build', 'rack', 'alerts', 'cage', 'ledger'].forEach(function (t) {
      $('tab-' + t).setAttribute('aria-selected', String(t === name));
      $('pane-' + t).hidden = t !== name;
    });
    sigs[name] = null;
    refresh();
  }

  function buildSig() {
    return [selectedBay, placing, state.standing, Math.floor(state.cash / 100), state.bays.map(function (b) { return b && b.units ? b.units.length : 0; }).join(',')].join('|');
  }

  function drawBuild() {
    var bay = state.bays[selectedBay];
    var isRack = bay && bay.kind === 'rack';
    var kids = [];
    if (!isRack) { kids.push(el('p', { class: 'callout', text: 'Pick a rack to build in.' })); }
    PART_ORDER.forEach(function (id) {
      var p = PARTS[id];
      var locked = p.standing > state.standing;
      var u = isRack ? Core.lowestFreeU(state, selectedBay, id) : 0;
      var res = isRack ? (u ? Core.canPlace(state, selectedBay, u, id) : { ok: false, reason: 'fit' }) : { ok: false, reason: 'bay' };
      var facts = [p.u + 'U'];
      if (p.watts) { facts.push(p.watts + ' W'); }
      if (p.revenue) { facts.push('$' + p.revenue + '/day'); }
      if (p.ports) { facts.push(p.ports + ' ports'); }
      if (p.provides) { facts.push('+' + p.provides + ' ports'); }
      if (p.kw) { facts.push('+' + p.kw + ' kW'); }
      if (p.kwh) { facts.push(p.kwh + ' kWh'); }
      kids.push(el('div', { class: 'item' + (placing === id ? ' selected' : '') + (locked ? ' locked' : ''), 'data-part': id }, [
        el('div', { class: 'item-head' }, [el('h3', { text: p.name }), el('span', { class: 'price', text: money(p.price) })]),
        el('img', { class: 'sprite', alt: '', loading: 'lazy', src: window.RackriseSprites.parts[id].file + '?v=1', width: 965, height: Math.round(89 * p.u) }),
        el('p', { class: 'facts', text: facts.join(' · ') }),
        el('p', { class: 'muted', text: PART_TEXT[id] }),
        el('div', { class: 'actions' }, [
          el('button', {
            type: 'button', class: 'primary', disabled: !res.ok, text: 'Install', 'data-install': id,
            on: { click: function () { install(selectedBay, u, id); } }
          }),
          el('button', {
            type: 'button', disabled: locked, 'aria-pressed': String(placing === id), text: placing === id ? 'Stop placing' : 'Place by hand',
            on: { click: function () { placing = placing === id ? null : id; refresh(); } }
          }),
          !res.ok ? el('span', { class: 'why', text: reasonText(res, p.standing) }) : null
        ])
      ]));
    });
    fill($('pane-build'), kids);
  }

  function install(bay, u, part) {
    var res = Core.place(state, bay, u, part);
    if (!res.ok) { toast(reasonText(res, PARTS[part].standing)); return; }
    selectedUnit = res.unit;
    sound.play('install');
    if (state.incidents.some(function (i) { return i.type === 'cable' && i.t0 === state.t; })) { toast('A cable got knocked loose. See Alerts.'); }
    changed(true);
  }

  function rackSig() {
    var m = null;
    metrics.racks.forEach(function (r) { if (r.bay === selectedBay) { m = r; } });
    return [selectedBay, selectedUnit, state.standing, Math.floor(state.cash / 100), JSON.stringify(state.bays[selectedBay]),
      m ? m.inlet.toFixed(1) + m.units.map(function (u) { return u.status + u.temp.toFixed(0); }).join('') : '',
      JSON.stringify(metrics.coolers)].join('|');
  }

  function drawRack() {
    var bay = state.bays[selectedBay], kids = [];
    if (!bay) {
      var rackPrice = state.bays.some(function (b) { return b && b.kind === 'rack'; }) ? RULES.rackPrice : 0;
      kids.push(el('div', { class: 'item' }, [
        el('h3', { text: 'Bay ' + (selectedBay + 1) + ' is empty' }),
        el('p', { class: 'muted', text: 'A filled bay costs ' + money(SITES[state.site].rent) + ' a day in rent, and stays filled.' }),
        el('div', { class: 'actions' }, [
          el('button', { type: 'button', class: 'primary', text: 'Add a rack · ' + money(rackPrice), 'data-add': 'rack', on: { click: function () { addBay('rack'); } } }),
          el('button', { type: 'button', text: 'Add a cooler · ' + money(RULES.coolerPrice), 'data-add': 'cooler', on: { click: function () { addBay('cooler'); } } })
        ]),
        el('p', { class: 'muted', text: 'A cooler adds ' + RULES.coolerKw + ' kW of cooling and draws ' + (RULES.coolerWatts / 1000) + ' kW.' })
      ]));
    } else if (bay.kind === 'cooler') {
      var c = null;
      metrics.coolers.forEach(function (x) { if (x.bay === selectedBay) { c = x; } });
      kids.push(el('div', { class: 'item' }, [
        el('h3', { text: 'In-row cooler' }),
        el('p', { class: c && c.status !== 'ok' ? 'state bad' : 'muted', text: c && c.status !== 'ok' ? 'Off. See Alerts.' : 'Running: ' + RULES.coolerKw + ' kW of cooling.' })
      ]));
    } else {
      var rm = null;
      metrics.racks.forEach(function (r) { if (r.bay === selectedBay) { rm = r; } });
      kids.push(el('div', { class: 'item' }, [
        el('h3', { text: 'Rack ' + (selectedBay + 1) }),
        el('div', { class: 'rows' }, [
          row('Load', rm.nameplateKw.toFixed(1) + ' of ' + rm.capKw + ' kW'),
          row('Switch ports', rm.portsUsed + ' of ' + rm.ports),
          row('Cold-aisle air', rm.inlet.toFixed(1) + ' °C', rm.inlet >= 30 ? 'bad' : ''),
          row('Open gaps', rm.gapU ? rm.gapU + 'U (fill with blanking panels)' : 'none', rm.gapU ? 'warn' : '')
        ])
      ]));
      var temps = {};
      rm.units.forEach(function (u) { temps[u.id] = u; });
      var units = bay.units.slice().sort(function (a, b) { return b.u - a.u; });
      if (!units.length) { kids.push(el('p', { class: 'empty', text: 'Empty rack. Start with a switch, then servers from the bottom up.' })); }
      var list = el('div', { class: 'item' }, units.map(function (unit) {
        var p = PARTS[unit.part], t = temps[unit.id] || { temp: 0, status: 'ok', why: '' };
        var why = { power: 'no power', fault: 'fault', heat: 'overheated', cable: 'unplugged' }[t.why] || 'off';
        var stateText = t.status === 'off' ? why : t.status === 'throttled' ? 'throttled' : '';
        return el('div', { class: 'unit-row' + (selectedUnit === unit.id ? ' selected' : ''), 'data-unit': String(unit.id) }, [
          el('span', { class: 'pos', text: 'U' + unit.u }),
          el('span', {}, [p.name, stateText ? el('span', { class: 'state ' + (t.status === 'off' ? 'bad' : 'warn'), text: ' · ' + stateText }) : null]),
          el('span', { class: 'temp' + (t.temp >= 35 ? ' bad' : t.temp >= 30 ? ' warn' : ''), text: p.watts ? t.temp.toFixed(0) + '°' : '' }),
          el('button', { type: 'button', text: 'Sell ' + money(p.price / 2), on: { click: function () { sell(unit.id); } } })
        ]);
      }));
      if (units.length) { kids.push(list); }
    }
    fill($('pane-rack'), kids);
  }

  function row(label, value, cls) {
    return el('div', { class: 'row' }, [el('span', { text: label }), el('span', { class: 'num' + (cls ? ' state ' + cls : ''), text: value })]);
  }

  function sell(id) {
    var res = Core.sell(state, id);
    if (!res.ok) { toast(reasonText(res, 1)); return; }
    if (selectedUnit === id) { selectedUnit = 0; }
    sound.play('sell');
    changed(true);
  }

  function addBay(kind) {
    var res = Core.addBay(state, selectedBay, kind);
    if (!res.ok) { toast(reasonText(res, RULES.coolerStanding)); return; }
    layoutDirty = true;
    sound.play(kind === 'rack' ? 'install' : 'fan');
    changed(true);
    if (kind === 'rack') { setTab('build'); }
  }

  function where(incident) {
    if (incident.bay == null) { return 'The whole cage'; }
    var bay = state.bays[incident.bay];
    if (bay && bay.kind === 'cooler') { return 'Cooler ' + (incident.bay + 1); }
    var unit = null;
    if (bay && bay.units) { bay.units.forEach(function (u) { if (u.id === incident.unit) { unit = u; } }); }
    return 'Rack ' + (incident.bay + 1) + (unit ? ', U' + unit.u + ' ' + PARTS[unit.part].name : '');
  }

  function drawAlerts() {
    var kids = state.incidents.map(function (inc) {
      var text = INCIDENT_TEXT[inc.type];
      var left = inc.stage === 1 && inc.deadline != null ? inc.deadline - state.t : inc.until != null ? inc.until - state.t : null;
      var timer = left == null ? '' : inc.deadline != null && inc.stage === 1 ? Math.max(0, left) + ' h to act' : Math.max(0, left) + ' h left';
      var buttons = Core.responses(state, inc.id).map(function (r) {
        return el('button', {
          type: 'button', class: 'primary', 'data-respond': r.id, disabled: r.price * 100 > state.cash && r.price > 0,
          text: r.label + (r.price ? ' · ' + money(r.price) : ''),
          on: { click: function () { respond(inc.id, r.id); } }
        });
      });
      return el('div', { class: 'item', 'data-incident': inc.type }, [
        el('div', { class: 'item-head' }, [el('h3', { text: text[0] + (inc.stage === 2 ? ' (worse)' : '') }), el('span', { class: 'price', text: timer })]),
        el('p', { class: 'facts', text: where(inc) }),
        el('p', { class: 'muted', text: text[1] }),
        buttons.length ? el('div', { class: 'actions' }, buttons) : null
      ]);
    });
    if (!kids.length) { kids.push(el('p', { class: 'empty', text: 'All quiet.' })); }
    fill($('pane-alerts'), kids);
  }

  function respond(id, responseId) {
    var res = Core.respond(state, id, responseId);
    if (!res.ok) { toast(reasonText(res, 1)); } else { sound.play('fixed'); }
    listen();
    changed(false);
  }

  function cageSig() {
    return [state.standing, state.upgrades.join(','), Math.floor(state.cash / 100), state.rep.toFixed(0),
      metrics.next ? metrics.next.needs.map(function (n) { return n.met ? 1 : 0; }).join('') : ''].join('|');
  }

  function drawCage() {
    var kids = [];
    if (metrics.next) {
      kids.push(el('div', { class: 'item' }, [
        el('h3', { text: 'Next standing: ' + Catalog.STANDINGS[metrics.next.standing].name }),
        el('div', {}, metrics.next.needs.map(function (n) {
          return el('div', { class: 'check' + (n.met ? ' met' : '') }, [el('span', { class: 'mark', text: n.met ? '[x]' : '[ ]' }), el('span', { text: needLabel(n.label) })]);
        }))
      ]));
    } else {
      kids.push(el('div', { class: 'item' }, [el('h3', { text: 'Campus: the top standing' })]));
    }
    Object.keys(Catalog.UPGRADES).forEach(function (id) {
      var up = Catalog.UPGRADES[id], owned = state.upgrades.indexOf(id) >= 0;
      if (owned && /^(feed|cage)/.test(id)) { return; }
      if (up.needs && state.upgrades.indexOf(up.needs) < 0) { return; }
      var locked = up.standing > state.standing;
      kids.push(el('div', { class: 'item' + (locked ? ' locked' : ''), 'data-upgrade': id }, [
        el('div', { class: 'item-head' }, [
          el('h3', { text: UPGRADE_TEXT[id][0] }),
          el('span', { class: 'price', text: owned ? 'Owned' : money(up.price) + (up.daily ? ' + ' + money(up.daily) + '/day' : '') })
        ]),
        el('p', { class: 'muted', text: UPGRADE_TEXT[id][1] }),
        owned ? null : el('div', { class: 'actions' }, [
          el('button', {
            type: 'button', class: 'primary', disabled: locked || up.price * 100 > state.cash, text: 'Buy',
            on: { click: function () { buy(id); } }
          }),
          locked ? el('span', { class: 'why', text: 'Unlocks at ' + Catalog.STANDINGS[up.standing].name + '.' }) : null
        ])
      ]));
    });
    kids.push(el('div', { class: 'item' }, [
      el('h3', { text: 'Challenge a teammate' }),
      el('p', { class: 'muted', text: 'Same site, same seed, same luck.' }),
      el('div', { class: 'actions' }, [el('button', { type: 'button', text: 'Copy a challenge link', on: { click: share } })])
    ]));
    fill($('pane-cage'), kids);
  }

  function buy(id) {
    var res = Core.buyUpgrade(state, id);
    if (!res.ok) { toast(reasonText(res, Catalog.UPGRADES[id].standing)); return; }
    if (/^cage/.test(id)) { layoutDirty = true; }
    sound.play('fixed');
    changed(true);
  }

  function share() {
    var racks = state.bays.filter(function (b) { return b && b.kind === 'rack'; }).length;
    submitPeak().then(function () {
      return LanParty.share({
        level: state.site, seed: state.seed,
        text: 'My ' + racks + '-rack cage at ' + SITES[state.site].name + ' peaked at ' + money(state.stats.peakDay) + ' a day in Rackrise. Same site, same luck:'
      });
    }).then(function () { toast('Challenge link copied.'); }, function (e) { toast('Could not copy the link: ' + (e && e.message || 'try again')); });
  }

  function drawLedger() {
    var m = metrics;
    var kids = [
      el('div', { class: 'item' }, [
        el('h3', { text: 'Right now, per day' }),
        el('div', { class: 'rows' }, [
          row('Revenue', money(m.revenueDay)), row('Power', '-' + money(m.lines.power)), row('Rent', '-' + money(m.lines.rent)),
          row('Ports', '-' + money(m.lines.ports)), row('Services', '-' + money(m.lines.upgrades)),
          row('Cooling', m.heat.toFixed(1) + ' of ' + m.cooling.toFixed(1) + ' kW'), row('Outside', m.ambient.toFixed(1) + ' °C')
        ])
      ]),
      el('div', { class: 'item' }, [
        el('h3', { text: 'So far' }),
        el('div', { class: 'rows' }, [
          row('Best day', money(state.stats.peakDay)), row('Today', money(state.day.revenue / 100)),
          row('Earned', money(state.stats.earned / 100)), row('Spent', money(state.stats.spent / 100)),
          row('Alerts answered', String(state.stats.answered)), row('Alerts missed', String(state.stats.missed))
        ])
      ]),
      el('div', { class: 'item' }, [
        el('h3', { text: 'Log' }),
        el('div', { class: 'log' }, state.log.slice().reverse().map(function (l) {
          return el('span', { text: 'Day ' + (Math.floor(l.t / 24) + 1) + ' ' + ('0' + (l.t % 24)).slice(-2) + ':00  ' + l.text });
        }))
      ])
    ];
    fill($('pane-ledger'), kids);
  }

  // ---- input --------------------------------------------------------------------------------------------------
  function pointAt(ev) {
    var box = $('cage').getBoundingClientRect();
    return lay ? View.hitTest(lay, ev.clientX - box.left, ev.clientY - box.top) : null;
  }

  function wire() {
    $('cage').addEventListener('pointermove', function (ev) { hover = pointAt(ev); });
    $('cage').addEventListener('pointerleave', function () { hover = null; });
    $('cage').addEventListener('click', function (ev) {
      var hit = pointAt(ev);
      if (!hit) { return; }
      if (hit.bay !== selectedBay) { selectedBay = hit.bay; selectedUnit = 0; }
      var bay = state.bays[hit.bay];
      if (placing && hit.kind === 'rack' && hit.u > 0) {
        // The pointed unit is the part's lowest unit.
        install(hit.bay, hit.u, placing);
        return;
      }
      if (hit.kind === 'rack' && hit.u > 0) {
        var unit = View.unitAt(bay, hit.u);
        selectedUnit = unit ? unit.id : 0;
        if (unit) { setTab('rack'); return; }
      } else if (hit.kind !== 'rack') { setTab('rack'); return; }
      refresh();
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') {
        if (!$('dialog').hidden && !$('dialog-cancel').hidden) { closeDialog(false); }
        else if (placing) { placing = null; refresh(); }
      }
    });
    Array.prototype.forEach.call(document.querySelectorAll('.tabs button'), function (b) {
      b.addEventListener('click', function () { setTab(b.getAttribute('data-tab')); });
    });
    Array.prototype.forEach.call(document.querySelectorAll('.speed button'), function (b) {
      b.addEventListener('click', function () {
        speed = Number(b.getAttribute('data-speed'));
        Array.prototype.forEach.call(document.querySelectorAll('.speed button'), function (o) { o.setAttribute('aria-pressed', String(o === b)); });
      });
    });
    $('zoom').addEventListener('click', function () {
      zoomed = !zoomed;
      $('zoom').setAttribute('aria-pressed', String(zoomed));
      layoutDirty = true;
      // The kit sits at the bottom of the rack, so that is where a zoom should land.
      setTimeout(function () { var w = $('cage-wrap'); w.scrollTop = w.scrollHeight; }, 60);
    });
    $('dialog-ok').addEventListener('click', function () { closeDialog(true); });
    $('dialog-cancel').addEventListener('click', function () { closeDialog(false); });
    $('exit').addEventListener('click', leave);
    $('lights').addEventListener('click', function () { setPref('lights', !prefs.lights); });
    $('sound').addEventListener('click', function () { setPref('sound', !prefs.sound); });
    document.addEventListener('pointerdown', function () { sound.unlock(); pressing = true; }, true);
    // The pointer is "down" until its click has been handled: a pane rebuilt between pointerup and click would
    // take the button away and lose the click. A press that ends without a click (a drag) lets go a moment later.
    var release = function (delay) {
      setTimeout(function () { if (pressing) { pressing = false; if (state && !$('play').hidden) { refresh(); } } }, delay);
    };
    // Capture phase: by the time the click's own handler runs, panes may rebuild again, so its result shows at once.
    document.addEventListener('click', function () {
      if (!pressing) { return; }
      pressing = false;
      setTimeout(function () { if (state && !$('play').hidden) { refresh(); } }, 0);
    }, true);
    ['pointerup', 'pointercancel'].forEach(function (type) { document.addEventListener(type, function () { release(300); }, true); });
    document.addEventListener('keydown', function () { sound.unlock(); }, true);
    $('start-exit').addEventListener('click', function () { LanParty.exit(); });
    window.addEventListener('resize', function () { layoutDirty = true; });
    if (window.ResizeObserver) {
      // The cage's box also changes when the bay tabs wrap or the panel beside it grows, with no window resize.
      var boxW = 0, boxH = 0;
      new ResizeObserver(function () {
        var w = $('cage-wrap');
        if (w.clientWidth !== boxW || w.clientHeight !== boxH) { boxW = w.clientWidth; boxH = w.clientHeight; layoutDirty = true; }
      }).observe($('cage-wrap'));
    }
    document.addEventListener('visibilitychange', function () {
      if (!state) { return; }
      sound.quiet(document.hidden || state.over);
      if (document.hidden) { hiddenAt = Date.now(); save(); return; }
      var gone = hiddenAt ? Date.now() - hiddenAt : 0;
      hiddenAt = 0;
      lastFrame = 0;
      if (gone > 4000 && speed > 0 && !state.over && !$('play').hidden) {
        var report = Core.advance(state, Core.awayTicks(gone), { away: true });
        listen();
        changed(true);
        if (state.over) { gameOver(); return; }
        if (report.ticks >= 24) { awayCard(report); } else if (report.ticks) { toast('While you were away: ' + money(report.revenue - report.cost)); }
      }
    });
  }

  function leave() {
    $('exit').disabled = true;
    submitPeak().then(function () { return save(); }).then(function () { return savingDone; }).then(function () { return LanParty.exit(); })
      .catch(function () { $('exit').disabled = false; });
  }

  // ---- boot ---------------------------------------------------------------------------------------------------
  wire();
  lastScoreAt = Date.now();
  LanParty.ready().then(function (ready) {
    info = ready;
    lastScoreAt = Date.now();   // the board counts its 60 s from the run it has just issued, not from the page load
    return LanParty.load().catch(function () { return null; });
  }).then(function (value) {
    prefs = View.readPrefs(value);
    owed = View.readOwed(value);
    settleOwed();
    startScreen(View.readEnvelope(value, Date.now(), Core.restore));
  }).catch(function (e) {
    $('loading').firstElementChild.textContent = 'Rackrise could not start: ' + (e && e.message || 'unknown error');
  });
})();
