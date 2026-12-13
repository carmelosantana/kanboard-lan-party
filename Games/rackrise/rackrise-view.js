// Rackrise: the cage view. Pure layout and hit-testing (tested under node:test), the save envelope check, and a
// canvas renderer that composites the Blender sprites and lights their LEDs. No rules live here.
(function (root, factory) {
  'use strict';
  var api = factory(
    typeof module === 'object' && module.exports ? require('./rackrise-catalog.js') : root.RackriseCatalog,
    typeof module === 'object' && module.exports ? require('./rackrise-sprites.js') : root.RackriseSprites
  );
  if (typeof module === 'object' && module.exports) { module.exports = api; } else { root.RackriseView = api; }
})(typeof self !== 'undefined' ? self : this, function (Catalog, Sprites) {
  'use strict';

  // Millimetres. The rack sprite is 600 x 2000; a 19 in panel starts 58.7 mm in.
  var RACK_W = 600, RACK_H = 2000, COOLER_W = 300, PANEL_W = 482.6, UNIT = 44.45;
  var OPEN_X = (RACK_W - PANEL_W) / 2, OPEN_BOTTOM = 60, RACK_U = 42;
  var TOP = 170, FLOOR = 130, SIDE = 90;

  function bayWidth(bay) { return bay && bay.kind === 'cooler' ? COOLER_W : RACK_W; }

  /**
   * Where everything sits, in CSS pixels. `opts.scale` is pixels per millimetre; `opts.only` shows one bay
   * (phones). Returns {scale, width, height, bays: [{index, kind, x, y, w, h}]}.
   */
  function layout(bays, opts) {
    var scale = opts.scale;
    var x = SIDE;
    var out = [];
    for (var i = 0; i < bays.length; i++) {
      if (opts.only != null && opts.only !== i) { continue; }
      var w = bayWidth(bays[i]);
      out.push({ index: i, kind: bays[i] ? bays[i].kind : 'empty', x: x * scale, y: TOP * scale, w: w * scale, h: RACK_H * scale });
      x += w;
    }
    return { scale: scale, width: (x + SIDE) * scale, height: (TOP + RACK_H + FLOOR) * scale, bays: out };
  }

  /** The scale that fits `count` rack-wide bays into a box, by height or by width. */
  function fitScale(boxW, boxH, bays, only) {
    var mmW = 2 * SIDE;
    for (var i = 0; i < bays.length; i++) { if (only == null || only === i) { mmW += bayWidth(bays[i]); } }
    var byH = boxH / (TOP + RACK_H + FLOOR);
    var byW = boxW / mmW;
    return { byHeight: byH, byWidth: byW };
  }

  /** The rectangle of `size` rack units starting at unit `u` of a rack bay rect. */
  function unitRect(bayRect, scale, u, size) {
    return {
      x: bayRect.x + OPEN_X * scale,
      y: bayRect.y + (RACK_H - OPEN_BOTTOM - (u - 1 + size) * UNIT) * scale,
      w: PANEL_W * scale,
      h: size * UNIT * scale
    };
  }

  /** What is under a point: {bay, kind, u} with u = 0 outside the rack's unit space. */
  function hitTest(lay, px, py) {
    for (var i = 0; i < lay.bays.length; i++) {
      var b = lay.bays[i];
      if (px < b.x || px >= b.x + b.w || py < b.y || py >= b.y + b.h) { continue; }
      var u = 0;
      if (b.kind === 'rack') {
        var mmX = (px - b.x) / lay.scale;
        var mmUp = (b.y + b.h - py) / lay.scale - OPEN_BOTTOM;
        if (mmX >= OPEN_X && mmX < OPEN_X + PANEL_W && mmUp >= 0 && mmUp < RACK_U * UNIT) {
          u = Math.floor(mmUp / UNIT) + 1;
        }
      }
      return { bay: b.index, kind: b.kind, u: u };
    }
    return null;
  }

  /** The unit of a rack that covers rack unit `u`, or null. */
  function unitAt(rack, u) {
    if (!rack || rack.kind !== 'rack') { return null; }
    for (var i = 0; i < rack.units.length; i++) {
      var unit = rack.units[i];
      var size = Catalog.PARTS[unit.part].u;
      if (u >= unit.u && u < unit.u + size) { return unit; }
    }
    return null;
  }

  /**
   * The page's save is an envelope {v: 1, savedAt, sent, state}. Returns {state, savedAt, sent} for a usable one,
   * or null: not an object, another version, no usable savedAt, or a state the core refuses. A savedAt in the
   * future (a clock that was wound back) counts as now: the cage is kept and earns no away time.
   */
  function readEnvelope(value, now, restore) {
    if (!value || typeof value !== 'object' || Array.isArray(value) || value.v !== 1) { return null; }
    var savedAt = value.savedAt;
    if (typeof savedAt !== 'number' || !isFinite(savedAt) || savedAt <= 0) { return null; }
    var state = restore(value.state);
    if (!state) { return null; }
    var sent = typeof value.sent === 'number' && isFinite(value.sent) && value.sent >= 0 ? Math.floor(value.sent) : 0;
    return { state: state, savedAt: Math.min(savedAt, now), sent: sent };
  }

  /** The saved switches: lights on and sound off unless the save holds a boolean that says otherwise. */
  function readPrefs(value) {
    var p = value && typeof value === 'object' && !Array.isArray(value) && value.prefs;
    p = p && typeof p === 'object' && !Array.isArray(p) ? p : {};
    return { lights: p.lights !== false, sound: p.sound === true };
  }

  /**
   * A finished cage's best day that the board has not had yet, or null: {score, mode, level, seed}, each checked
   * against the catalog, since the save is the player's to edit.
   */
  function readOwed(value) {
    var o = value && typeof value === 'object' && !Array.isArray(value) && value.owed;
    if (!o || typeof o !== 'object' || Array.isArray(o)) { return null; }
    var own = Object.prototype.hasOwnProperty;
    if (!Number.isInteger(o.score) || o.score < 1 || o.score > Catalog.RULES.scoreMax) { return null; }
    if (typeof o.mode !== 'string' || !own.call(Catalog.BUDGETS, o.mode)) { return null; }
    if (typeof o.level !== 'string' || !own.call(Catalog.SITES, o.level)) { return null; }
    if (typeof o.seed !== 'string' || !/^[A-Za-z0-9._-]{1,16}$/.test(o.seed)) { return null; }
    return { score: o.score, mode: o.mode, level: o.level, seed: o.seed };
  }

  /** "$1,234" from dollars; cents are dropped (floor toward zero keeps a small loss visible as -$0 never). */
  function money(dollars) {
    var n = Math.round(dollars);
    var s = String(Math.abs(n)).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return (n < 0 ? '-$' : '$') + s;
  }

  // ---- renderer ----------------------------------------------------------------------------------

  var LED_COLOURS = {
    power: [70, 255, 120], status: [70, 255, 120], act: [120, 255, 110], link: [150, 255, 90],
    bay: [70, 170, 255], fault: [255, 170, 40], screen: [70, 230, 210]
  };

  // A cheap, stable hash for LED flicker: the same unit and LED blink the same way each run.
  function flick(a, b, c) {
    var h = (a * 374761393 + b * 668265263 + c * 2147483647) | 0;
    h = (h ^ (h >>> 13)) * 1274126177 | 0;
    return ((h ^ (h >>> 16)) >>> 0) / 4294967296;
  }

  function Renderer(base, overlay, onReady) {
    this.base = base;
    this.overlay = overlay;
    this.images = {};
    this.lay = null;
    this.dpr = 1;
    var self = this;
    var ids = Object.keys(Sprites.parts);
    var left = ids.length;
    ids.forEach(function (id) {
      var img = new Image();
      img.onload = img.onerror = function () { if (--left === 0 && onReady) { onReady(); } };
      img.src = Sprites.parts[id].file + '?v=' + (Sprites.version || '1');
      self.images[id] = img;
    });
  }

  Renderer.prototype.resize = function (lay, dpr) {
    this.lay = lay;
    this.dpr = dpr;
    [this.base, this.overlay].forEach(function (c) {
      c.width = Math.max(1, Math.round(lay.width * dpr));
      c.height = Math.max(1, Math.round(lay.height * dpr));
      c.style.width = lay.width + 'px';
      c.style.height = lay.height + 'px';
    });
  };

  Renderer.prototype.sprite = function (ctx, id, x, y, w, h) {
    var img = this.images[id];
    if (img && img.complete && img.naturalWidth) { ctx.drawImage(img, x, y, w, h); return true; }
    ctx.fillStyle = '#23272d';
    ctx.fillRect(x, y, w, h);
    return false;
  };

  /** The room, the racks and every unit. Called when the cage changes, not every frame. */
  Renderer.prototype.drawBase = function (state, opts) {
    var lay = this.lay, ctx = this.base.getContext('2d'), s = lay.scale;
    ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    var W = lay.width, H = lay.height, floorY = (TOP + RACK_H) * s;

    var wall = ctx.createLinearGradient(0, 0, 0, floorY);
    wall.addColorStop(0, '#0c1016');
    wall.addColorStop(1, '#161c25');
    ctx.fillStyle = wall;
    ctx.fillRect(0, 0, W, floorY);
    // cage mesh on the wall behind
    ctx.strokeStyle = 'rgba(120,150,190,0.07)';
    ctx.lineWidth = 1;
    var step = Math.max(8, 60 * s);
    ctx.beginPath();
    for (var gx = -H; gx < W + H; gx += step) {
      ctx.moveTo(gx, 0); ctx.lineTo(gx + floorY, floorY);
      ctx.moveTo(gx, 0); ctx.lineTo(gx - floorY, floorY);
    }
    ctx.stroke();
    // overhead cable tray
    var trayY = 46 * s, trayH = 44 * s;
    ctx.fillStyle = '#2a3038';
    ctx.fillRect(0, trayY, W, trayH);
    ctx.fillStyle = '#0a0d11';
    var rung = Math.max(6, 50 * s);
    for (var rx = rung / 2; rx < W; rx += rung) { ctx.fillRect(rx, trayY + trayH * 0.28, rung * 0.55, trayH * 0.44); }
    ctx.fillStyle = '#3a424d';
    ctx.fillRect(0, trayY, W, Math.max(1, 3 * s));
    ctx.fillRect(0, trayY + trayH - Math.max(1, 3 * s), W, Math.max(1, 3 * s));
    // raised floor
    var floor = ctx.createLinearGradient(0, floorY, 0, H);
    floor.addColorStop(0, '#39414c');
    floor.addColorStop(1, '#1b2028');
    ctx.fillStyle = floor;
    ctx.fillRect(0, floorY, W, H - floorY);
    ctx.fillStyle = 'rgba(0,0,0,0.35)';
    var tile = 600 * s;
    for (var tx = SIDE * s % tile; tx < W; tx += tile) { ctx.fillRect(tx - 1, floorY, Math.max(1, 2 * s), H - floorY); }
    ctx.fillRect(0, floorY, W, Math.max(1, 4 * s));

    for (var i = 0; i < lay.bays.length; i++) {
      var b = lay.bays[i], bay = state.bays[b.index];
      // contact shadow
      ctx.fillStyle = 'rgba(0,0,0,0.45)';
      ctx.fillRect(b.x + b.w * 0.03, floorY, b.w * 0.94, Math.max(2, 14 * s));
      if (!bay) {
        ctx.setLineDash([Math.max(4, 30 * s), Math.max(3, 22 * s)]);
        ctx.strokeStyle = 'rgba(140,170,210,0.35)';
        ctx.lineWidth = Math.max(1, 5 * s);
        ctx.strokeRect(b.x + 20 * s, b.y + 20 * s, b.w - 40 * s, b.h - 22 * s);
        ctx.setLineDash([]);
        ctx.fillStyle = 'rgba(140,170,210,0.45)';
        var cx = b.x + b.w / 2, cy = b.y + b.h / 2, arm = 60 * s, thick = Math.max(2, 14 * s);
        ctx.fillRect(cx - arm, cy - thick / 2, 2 * arm, thick);
        ctx.fillRect(cx - thick / 2, cy - arm, thick, 2 * arm);
        continue;
      }
      if (bay.kind === 'cooler') { this.sprite(ctx, 'cooler', b.x, b.y, b.w, b.h); continue; }
      this.sprite(ctx, 'rack', b.x, b.y, b.w, b.h);
      for (var k = 0; k < bay.units.length; k++) {
        var unit = bay.units[k];
        var r = unitRect(b, s, unit.u, Catalog.PARTS[unit.part].u);
        this.sprite(ctx, unit.part, r.x, r.y, r.w, r.h);
      }
    }
    if (opts && opts.dark) {
      // Lights off: the room stays as a faint outline, so the eye can still place what glows.
      ctx.fillStyle = 'rgba(2,4,8,0.9)';
      ctx.fillRect(0, 0, W, H);
    }
  };

  function ledsOf(ctx, entry, r, on, glow) {
    // `on(led, index)` returns [r, g, b, alpha] or null for dark.
    var kx = r.w / entry.w, ky = r.h / entry.h;
    for (var i = 0; i < entry.leds.length; i++) {
      var led = entry.leds[i];
      var c = on(led, i);
      if (!c) { continue; }
      var w = Math.max(1.2, led.w * kx), h = Math.max(1.2, led.h * ky);
      var x = r.x + led.x * kx - w / 2, y = r.y + led.y * ky - h / 2;
      if (led.role === 'screen') {
        if (glow) { glow[0] += c[0] * c[3] * 6; glow[1] += c[1] * c[3] * 6; glow[2] += c[2] * c[3] * 6; glow[3] += c[3] * 6; }
        ctx.fillStyle = 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + (0.30 * c[3]) + ')';
        ctx.fillRect(x, y, w, h);
        ctx.fillStyle = 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + (0.55 * c[3]) + ')';
        ctx.fillRect(x + w * 0.1, y + h * 0.22, w * 0.5, Math.max(1, h * 0.12));
        ctx.fillRect(x + w * 0.1, y + h * 0.5, w * 0.72, Math.max(1, h * 0.12));
        continue;
      }
      if (glow) {
        // In the dark each light bleeds further and adds to its rack's glow.
        ctx.fillStyle = 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + (0.07 * c[3]) + ')';
        ctx.fillRect(x - w * 3.2, y - h * 3.2, w * 7.4, h * 7.4);
        glow[0] += c[0] * c[3]; glow[1] += c[1] * c[3]; glow[2] += c[2] * c[3]; glow[3] += c[3];
      }
      ctx.fillStyle = 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + (0.22 * c[3]) + ')';
      ctx.fillRect(x - w * 0.9, y - h * 0.9, w * 2.8, h * 2.8);
      ctx.fillStyle = 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + c[3] + ')';
      ctx.fillRect(x, y, w, h);
    }
  }

  /**
   * Lights off: a rack's lit LEDs (summed in `glow` as [r, g, b, weight]) wash its face and pool on the floor in
   * front of it. Drawn with the 'lighter' blend already set. More lights make a brighter pool, up to a cap.
   */
  function spill(ctx, b, glow, floorY, height) {
    if (!glow || glow[3] <= 0) { return; }
    var r = Math.round(glow[0] / glow[3]), g = Math.round(glow[1] / glow[3]), bl = Math.round(glow[2] / glow[3]);
    var strength = Math.min(1, glow[3] / 90);
    var rgb = 'rgba(' + r + ',' + g + ',' + bl + ',';
    // a faint wash on the rack's own face, strongest where the lights are thickest: low down
    var face = ctx.createLinearGradient(0, b.y, 0, b.y + b.h);
    face.addColorStop(0, rgb + '0)');
    face.addColorStop(1, rgb + (0.02 + 0.05 * strength) + ')');
    ctx.fillStyle = face;
    ctx.fillRect(b.x, b.y, b.w, b.h);
    // a soft pool on the floor in front, wider than the rack and fading out in every direction
    var cx = b.x + b.w / 2, rx = b.w * 0.95, ry = Math.max(8, (height - floorY) * 1.5);
    ctx.save();
    ctx.beginPath();
    ctx.rect(0, floorY, ctx.canvas.width, height - floorY);
    ctx.clip();
    ctx.translate(cx, floorY);
    ctx.scale(1, ry / rx);
    var pool = ctx.createRadialGradient(0, 0, 0, 0, 0, rx);
    pool.addColorStop(0, rgb + (0.10 + 0.30 * strength) + ')');
    pool.addColorStop(1, rgb + '0)');
    ctx.fillStyle = pool;
    ctx.fillRect(-rx, 0, 2 * rx, rx);
    ctx.restore();
  }

  /**
   * Everything that moves: LEDs, heat tint, dark units, incident rings, the selection and the placing ghost.
   * `ui`: {now (ms), selectedBay, selectedUnit, ghost: {bay, u, part, ok}, incidentUnits: {id: stage},
   * coolerIncident: {id: true}, outage, dark}. With `dark` (lights off) the LEDs bleed, every rack washes its
   * face and the floor in the colour of its lit LEDs, and nothing is dimmed: the dark is already there.
   */
  Renderer.prototype.drawOverlay = function (state, metrics, ui) {
    var lay = this.lay, ctx = this.overlay.getContext('2d'), s = lay.scale;
    ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
    ctx.clearRect(0, 0, lay.width, lay.height);
    var beat = Math.floor(ui.now / 130), slow = Math.floor(ui.now / 520), pulse = 0.5 + 0.5 * Math.sin(ui.now / 260);
    var byBay = {};
    metrics.racks.forEach(function (r) { byBay[r.bay] = r; });
    var coolers = {};
    (metrics.coolers || []).forEach(function (c) { coolers[c.bay] = c; });
    var dark = !!ui.dark, floorY = (TOP + RACK_H) * s;

    for (var i = 0; i < lay.bays.length; i++) {
      var b = lay.bays[i], bay = state.bays[b.index];
      var glow = dark ? [0, 0, 0, 0] : null;
      if (ui.selectedBay === b.index) {
        ctx.strokeStyle = dark ? 'rgba(25,195,177,0.3)' : 'rgba(25,195,177,0.9)';
        ctx.lineWidth = 2;
        ctx.strokeRect(b.x + 1, b.y + 1, b.w - 2, b.h - 2);
      }
      if (!bay) { continue; }
      if (bay.kind === 'cooler') {
        var cool = coolers[b.index], down = cool && cool.status !== 'ok';
        ctx.globalCompositeOperation = 'lighter';
        ledsOf(ctx, Sprites.parts.cooler, b, function (led) {
          if (led.role === 'fault') { return down && slow % 2 ? [255, 70, 40, 1] : null; }
          return down ? null : LED_COLOURS[led.role].concat(1);
        }, glow);
        spill(ctx, b, glow, floorY, lay.height);
        ctx.globalCompositeOperation = 'source-over';
        if (down) {
          ctx.strokeStyle = 'rgba(255,90,50,' + (0.45 + 0.5 * pulse) + ')';
          ctx.lineWidth = 2;
          ctx.strokeRect(b.x + 2, b.y + 2, b.w - 4, b.h - 4);
        }
        continue;
      }
      var rm = byBay[b.index];
      var temps = {};
      if (rm) { rm.units.forEach(function (u) { temps[u.id] = u; }); }
      for (var k = 0; k < bay.units.length; k++) {
        var unit = bay.units[k], part = Catalog.PARTS[unit.part];
        var r = unitRect(b, s, unit.u, part.u), m = temps[unit.id] || { temp: 20, status: 'ok', why: '' };
        var off = m.status === 'off', hot = m.status === 'throttled';
        var passive = part.kind === 'blank' || part.kind === 'tidy' || part.kind === 'patch';
        if (off && !passive && !dark) {
          ctx.fillStyle = 'rgba(0,0,0,0.5)';
          ctx.fillRect(r.x, r.y, r.w, r.h);
        }
        var heat = Math.max(0, Math.min(1, (m.temp - 27) / 15));
        if (heat > 0 && !passive) {
          ctx.fillStyle = 'rgba(255,60,20,' + ((dark ? 0.22 : 0.32) * heat) + ')';
          ctx.fillRect(r.x, r.y, r.w, r.h);
          if (glow) { glow[0] += 255 * heat * 14; glow[1] += 60 * heat * 14; glow[2] += 20 * heat * 14; glow[3] += heat * 14; }
        }
        var entry = Sprites.parts[unit.part];
        var incident = ui.incidentUnits && ui.incidentUnits[unit.id];
        if (entry && entry.leds.length) {
          ctx.globalCompositeOperation = 'lighter';
          var uid = unit.id;
          ledsOf(ctx, entry, r, function (led, idx) {
            if (off) { return led.role === 'fault' && m.why !== 'power' && slow % 2 ? [255, 60, 40, 1] : null; }
            if (led.role === 'fault') { return hot || incident ? [255, 170, 40, hot ? 1 : pulse] : null; }
            if (led.role === 'act' || led.role === 'link') {
              var busy = part.kind === 'server' ? 0.55 : 0.7;
              if (flick(uid, idx, slow >> 2) > 0.86) { return null; }             // an idle port or bay
              return flick(uid, idx, beat) < busy ? LED_COLOURS[led.role].concat(1) : LED_COLOURS[led.role].concat(0.25);
            }
            return LED_COLOURS[led.role].concat(1);
          }, glow);
          ctx.globalCompositeOperation = 'source-over';
        }
        if (incident) {
          ctx.strokeStyle = (incident === 2 || off ? 'rgba(255,80,50,' : 'rgba(255,180,40,') + (0.4 + 0.6 * pulse) + ')';
          ctx.lineWidth = 2;
          ctx.strokeRect(r.x + 1, r.y + 1, r.w - 2, r.h - 2);
        }
        if (ui.selectedUnit === unit.id) {
          ctx.strokeStyle = dark ? 'rgba(255,255,255,0.28)' : '#ffffff';
          ctx.lineWidth = 2;
          ctx.strokeRect(r.x + 1, r.y + 1, r.w - 2, r.h - 2);
        }
      }
      if (glow) {
        ctx.globalCompositeOperation = 'lighter';
        spill(ctx, b, glow, floorY, lay.height);
        ctx.globalCompositeOperation = 'source-over';
      }
      if (rm && rm.carried === false && ui.outage && !dark) {
        ctx.fillStyle = 'rgba(0,0,0,0.35)';
        ctx.fillRect(b.x, b.y, b.w, b.h);
      }
      // the rack's readout above it
      if (rm) {
        var label = rm.inlet.toFixed(1) + '°C  ' + rm.nameplateKw.toFixed(1) + '/' + rm.capKw + ' kW';
        var size = Math.max(10, Math.min(15, 46 * s));
        ctx.font = '600 ' + size + 'px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'bottom';
        ctx.fillStyle = rm.inlet >= 30 ? '#ffb347' : (dark ? '#52606f' : '#9fb3c8');
        ctx.fillText(label, b.x + b.w / 2, b.y - Math.max(3, 10 * s), b.w - 4);
      }
    }
    var g = ui.ghost;
    if (g && g.part && g.u > 0) {
      for (var j = 0; j < lay.bays.length; j++) {
        if (lay.bays[j].index !== g.bay || lay.bays[j].kind !== 'rack') { continue; }
        var gr = unitRect(lay.bays[j], s, g.u, Catalog.PARTS[g.part].u);
        ctx.globalAlpha = 0.72;
        this.sprite(ctx, g.part, gr.x, gr.y, gr.w, gr.h);
        ctx.globalAlpha = 1;
        ctx.fillStyle = g.ok ? 'rgba(25,195,177,0.22)' : 'rgba(255,70,40,0.35)';
        ctx.fillRect(gr.x, gr.y, gr.w, gr.h);
        ctx.strokeStyle = g.ok ? '#19c3b1' : '#ff5a36';
        ctx.lineWidth = 2;
        ctx.strokeRect(gr.x + 1, gr.y + 1, gr.w - 2, gr.h - 2);
      }
    }
  };

  return {
    RACK_W: RACK_W, RACK_H: RACK_H, COOLER_W: COOLER_W, PANEL_W: PANEL_W, UNIT: UNIT, OPEN_X: OPEN_X,
    OPEN_BOTTOM: OPEN_BOTTOM, RACK_U: RACK_U, TOP: TOP, FLOOR: FLOOR, SIDE: SIDE,
    layout: layout, fitScale: fitScale, unitRect: unitRect, hitTest: hitTest, unitAt: unitAt,
    readEnvelope: readEnvelope, readPrefs: readPrefs, readOwed: readOwed, money: money, Renderer: Renderer
  };
});
