// SPDX-License-Identifier: MIT
// Rackrise's sound player. Off until the player turns it on. The frame the game runs in cannot fetch, so every
// sound is a plain Audio element: no Web Audio graph. The Audio factory is passed in, so this runs under node:test.
(function (root, factory) {
  if (typeof module === 'object' && module.exports) { module.exports = factory(); }
  else { root.RackriseSound = factory(); }
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  /** name: [least ms between two plays, volume]. `hum` is the loop. */
  var SOUNDS = {
    hum: [0, 0.5],
    install: [120, 0.8],
    sell: [120, 0.8],
    alert: [1500, 0.7],
    fixed: [200, 0.6],
    rise: [800, 0.8],
    'switch': [80, 0.9],
    powerdown: [4000, 0.8],
    fan: [2500, 0.5]
  };
  var OVERLAP = 0.12;   // seconds the next pass of the hum starts before this one ends: an MP3 has a gap at each end

  /**
   * `make(name)` returns a new Audio-like object for that sound ({play(), pause(), currentTime, volume, duration,
   * addEventListener}); `now()` returns milliseconds.
   */
  function Player(make, now) {
    this.make = make;
    this.now = now || Date.now;
    this.on = false;
    this.last = {};
    this.shots = {};
    this.hum = [];
    this.turn = 0;
    this.humming = false;
    this.blocked = false;
  }

  Player.prototype.attempt = function (audio) {
    var self = this, result;
    try { result = audio.play(); } catch (e) { self.blocked = true; return; }
    if (result && typeof result.then === 'function') {
      result.then(null, function () { self.blocked = true; });   // no click yet in this visit
    }
  };

  /** Plays a one-shot. Silent while off, for an unknown name, or inside the sound's gap. True when it played. */
  Player.prototype.play = function (name) {
    if (!this.on || name === 'hum' || !Object.prototype.hasOwnProperty.call(SOUNDS, name)) { return false; }
    var t = this.now(), spec = SOUNDS[name];
    if (this.last[name] !== undefined && t - this.last[name] < spec[0]) { return false; }
    this.last[name] = t;
    var audio = this.shots[name] || (this.shots[name] = this.make(name));
    audio.volume = spec[1];
    try { audio.currentTime = 0; } catch (e) { /* not loaded yet: it starts at zero anyway */ }
    this.attempt(audio);
    return true;
  };

  Player.prototype.startHum = function () {
    if (this.humming) { return; }
    this.humming = true;
    var self = this;
    if (!this.hum.length) {
      [0, 1].forEach(function (i) {
        var audio = self.make('hum');
        audio.volume = SOUNDS.hum[1];
        audio.addEventListener('timeupdate', function () {
          // Hand over to the other element just before this pass ends, so the loop has no hole in it.
          if (!self.humming || self.turn !== i || !(audio.duration > 0)) { return; }
          if (audio.currentTime >= audio.duration - OVERLAP - 0.25) { self.pass(1 - i); }
        });
        audio.addEventListener('ended', function () { if (self.humming && self.turn === i) { self.pass(1 - i); } });
        self.hum.push(audio);
      });
    }
    this.pass(0);
  };

  Player.prototype.pass = function (i) {
    this.turn = i;
    var audio = this.hum[i];
    try { audio.currentTime = 0; } catch (e) { /* not loaded yet */ }
    this.attempt(audio);
  };

  Player.prototype.stopHum = function () {
    this.humming = false;
    this.hum.forEach(function (audio) { audio.pause(); });
  };

  /** Turns sound on or off. On starts the hum; off stops everything that is playing. */
  Player.prototype.set = function (on) {
    this.on = !!on;
    if (this.on) { this.startHum(); return; }
    this.stopHum();
    var shots = this.shots;
    Object.keys(shots).forEach(function (name) { shots[name].pause(); });
  };

  /** The hum stops while the page is hidden or the game is over, and comes back with `quiet(false)`. */
  Player.prototype.quiet = function (quiet) {
    if (quiet) { this.stopHum(); } else if (this.on) { this.startHum(); }
  };

  /** Call from a click: a browser that refused to play before any click will play now. */
  Player.prototype.unlock = function () {
    if (!this.blocked) { return; }
    this.blocked = false;
    if (this.on && this.humming) { this.pass(this.turn); }
  };

  return { SOUNDS: SOUNDS, Player: Player };
});
