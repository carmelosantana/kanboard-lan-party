// Rackrise's sound player, driven with fake Audio elements.
import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { existsSync, statSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const require = createRequire(import.meta.url);
const Sound = require('../../Games/rackrise/rackrise-sound.js');
const View = require('../../Games/rackrise/rackrise-view.js');
const dir = path.join(path.dirname(fileURLToPath(import.meta.url)), '../../Games/rackrise');

function rig({ refuse = false } = {}) {
  const made = [];
  const clock = { t: 1000 };
  const state = { refuse };
  const make = (name) => {
    const audio = {
      name, plays: 0, pauses: 0, currentTime: 5, volume: 1, duration: 8, listeners: {},
      play() { this.plays += 1; return state.refuse ? Promise.reject(new Error('NotAllowedError')) : Promise.resolve(); },
      pause() { this.pauses += 1; },
      addEventListener(type, fn) { this.listeners[type] = fn; },
    };
    made.push(audio);
    return audio;
  };
  return { player: new Sound.Player(make, () => clock.t), made, clock, state };
}
const plays = (made, name) => made.filter((a) => a.name === name).reduce((n, a) => n + a.plays, 0);

test('a new player is off and plays nothing', () => {
  // Kills: sound defaulting on, or a muted player still making Audio elements.
  const { player, made } = rig();
  assert.equal(player.on, false);
  assert.equal(player.play('install'), false);
  assert.equal(made.length, 0);
});

test('turning it on starts the hum and one-shots play from the start', () => {
  const { player, made } = rig();
  player.set(true);
  assert.equal(plays(made, 'hum'), 1);
  assert.equal(player.play('install'), true);
  const shot = made.find((a) => a.name === 'install');
  assert.equal(shot.plays, 1);
  assert.equal(shot.currentTime, 0);
  assert.equal(shot.volume, Sound.SOUNDS.install[1]);
});

test('a one-shot is not repeated inside its gap, and is after it', () => {
  // Kills: twenty alerts in one away-time catch-up playing twenty alarms at once.
  const { player, made, clock } = rig();
  player.set(true);
  assert.equal(player.play('alert'), true);
  clock.t += Sound.SOUNDS.alert[0] - 1;
  assert.equal(player.play('alert'), false);
  clock.t += 1;
  assert.equal(player.play('alert'), true);
  assert.equal(plays(made, 'alert'), 2);
  assert.equal(made.filter((a) => a.name === 'alert').length, 1, 'one element per sound, reused');
});

test('unknown names and the hum are not one-shots', () => {
  const { player } = rig();
  player.set(true);
  assert.equal(player.play('nope'), false);
  assert.equal(player.play('hum'), false);
  assert.equal(player.play('constructor'), false);
});

test('turning it off stops the hum and anything playing, and nothing plays after', () => {
  const { player, made } = rig();
  player.set(true);
  player.play('rise');
  player.set(false);
  for (const audio of made) { assert.ok(audio.pauses >= 1, audio.name + ' was not paused'); }
  const before = made.reduce((n, a) => n + a.plays, 0);
  assert.equal(player.play('rise'), false);
  assert.equal(made.reduce((n, a) => n + a.plays, 0), before);
});

test('the hum hands over to its second element before the end, and only once per pass', () => {
  // Kills: a loop that waits for `ended` and leaves the MP3's gap in the room tone.
  const { player, made } = rig();
  player.set(true);
  const [a, b] = made.filter((x) => x.name === 'hum');
  a.currentTime = 4; a.listeners.timeupdate();
  assert.equal(b.plays, 0);
  a.currentTime = 7.8; a.listeners.timeupdate();
  assert.equal(b.plays, 1);
  a.listeners.timeupdate(); a.listeners.ended();
  assert.equal(b.plays, 1, 'the first element handed over twice');
  b.currentTime = 7.9; b.listeners.timeupdate();
  assert.equal(a.plays, 2);
});

test('quiet stops the hum and brings it back only while sound is on', () => {
  const { player, made } = rig();
  player.quiet(false);
  assert.equal(made.length, 0, 'the hum started while sound was off');
  player.set(true);
  player.quiet(true);
  const hum = made.filter((x) => x.name === 'hum');
  assert.ok(hum.every((x) => x.pauses === 1));
  hum[0].currentTime = 7.9; hum[0].listeners.timeupdate();
  assert.equal(hum[1].plays, 0, 'a paused hum handed over');
  player.quiet(false);
  assert.equal(hum[0].plays, 2);
});

test('a refused play is retried once on the next unlock', async () => {
  // Kills: sound saved as on, then silent for the whole next visit because the first play came before a click.
  const { player, made, state } = rig({ refuse: true });
  player.set(true);
  await new Promise((r) => setTimeout(r, 0));
  assert.equal(player.blocked, true);
  state.refuse = false;
  player.unlock();
  assert.equal(plays(made, 'hum'), 2);
  player.unlock();
  assert.equal(plays(made, 'hum'), 2, 'unlock replayed with nothing blocked');
});

test('every sound the player names is a file of at most 80 KB', () => {
  // Kills: a sound added to the player without its take, or a take too big for the game folder.
  for (const name of Object.keys(Sound.SOUNDS)) {
    const file = path.join(dir, 'sounds', name + '.mp3');
    assert.ok(existsSync(file), name + '.mp3 is missing');
    assert.ok(statSync(file).size <= 80 * 1024, name + '.mp3 is over 80 KB');
    assert.ok(statSync(file).size > 1000, name + '.mp3 is empty');
  }
});

test('readPrefs: lights on and sound off unless the save says otherwise with a boolean', () => {
  // Kills: sound on by default, or a truthy non-boolean ("no", 1) turning it on.
  const off = { lights: true, sound: false };
  for (const bad of [undefined, null, 7, 'x', [], {}, { prefs: null }, { prefs: [] }, { prefs: { sound: 1, lights: 0 } }, { prefs: { sound: 'true', lights: 'false' } }]) {
    assert.deepEqual(View.readPrefs(bad), off, JSON.stringify(bad));
  }
  assert.deepEqual(View.readPrefs({ prefs: { lights: false, sound: true } }), { lights: false, sound: true });
  assert.deepEqual(View.readPrefs({ prefs: { lights: false } }), { lights: false, sound: false });
});
