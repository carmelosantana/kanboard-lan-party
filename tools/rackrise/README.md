# Rackrise art tools

Every picture in `Games/rackrise` is built here from Python: no `.blend` files, no downloaded models, no
textures. A part is a list of boxes, cylinders and cut plates laid out in millimetres to rack-standard sizes
(19-inch panel 482.6 mm, 1U = 44.45 mm).

These tools are for building the art. They are not part of the plugin's release zip.

## Files

| File | What it does |
|---|---|
| `kit.py` | the modelling kit: `Part` with boxes, cylinders, cut plates, vents, ports, drive bays, handles, LEDs; the material palette |
| `parts.py` | one function per part, the rack and the cooler; `PARTS` lists them with their size and scale |
| `build.py` | renders each part head-on to `parts/<id>.webp` and writes `rackrise-sprites.js` (sizes and LED positions) |
| `art.py` | the cover and hero scenes, built from the same parts |
| `sounds.py` | renders the sound effects on a ComfyUI box and encodes them; `sounds.json` records what made each file |
| `build.sh` | runs Blender headless under a memory cap; `--check` builds twice and compares the bytes |

## Running it

Needs Blender 4.5.x (set `BLENDER` if it is not at `~/Apps/blender-4.5.9-linux-x64/blender`).

```bash
tools/rackrise/build.sh                 # every sprite and rackrise-sprites.js (about a minute)
tools/rackrise/build.sh --only node1u   # one part while you work on it
tools/rackrise/build.sh --art           # sprites, then cover.jpg and hero.jpg (about three more minutes)
tools/rackrise/build.sh --check         # two full builds into scratch folders, compared by sha256
node --test "Test/js/rackrise-sprites.test.mjs"
```

Renders are Cycles on the CPU with a fixed seed. `--check` on 2026-12-13 (Blender 4.5.9, one machine): the 15
sprites and `rackrise-sprites.js` came out byte for byte the same in both builds; `cover.jpg` and `hero.jpg`
did not (the same picture, different bytes), so `--check` exits 1 until that is found. The committed art is the
record: re-render the cover and hero only when their scene changes.

## Sounds

`sounds.py` makes `Games/rackrise/sounds/*.mp3`. Each is one take of MOSS-SoundEffect v2.0 (Apache-2.0) from a
prompt and a seed in the script, rendered through the box's Sound Effects node (TTS-Audio-Suite), then cut,
levelled and encoded to mono 64 kbit/s MP3 with ffmpeg. `sounds.json` keeps the model, prompt, seed, steps and
both file hashes for every sound.

```bash
COMFY_URL=http://<host>:8188 tools/rackrise/sounds.py              # all of them, about 20 s each
COMFY_URL=http://<host>:8188 tools/rackrise/sounds.py --only alert --keep-raw /tmp/raw
node --test "Test/js/rackrise-sound.test.mjs"
```

The box is shared: the script refuses to start while its queue is busy, runs one job at a time and frees the
model when it is done. A take that comes back silent is thrown away and the next seed is tried. Nobody has checked
that a render repeats byte for byte, so the committed files are the record: re-render one sound, not all nine,
when one needs changing. Use only a model whose licence puts no limit on what is made with it.

To add a sound: a row in `SOUNDS` here, a row in `SOUNDS` in `rackrise-sound.js`, and the call that plays it
in `rackrise.js`. The sound test fails for a name with no file.

## Adding a part

1. Add it to `rackrise-catalog.js` (and the spec's parts table).
2. Write its function in `parts.py` and list it in `PARTS` with its height in rack units.
3. Mark each light with `part.led(...)` and a role (`power`, `status`, `act`, `link`, `bay`, `fault`, `screen`): the page
   lights them from the game's state, so the render leaves them dark.
4. `build.sh --only <id>`, look at the sprite, then run the sprites test: it fails for a catalog part with no art.

## Rules

- Sprites are drawn head-on at 2 px per mm (the rack and the cooler at 1 px per mm), at most 150 KB each.
- No vendor names, logos or recognisable product designs. Generic shapes at standard sizes only.
- Written fresh for this plugin under MIT. The method (seeded `bpy` scripts, headless, capped) is the same one
  other projects here use; none of their code is in this folder.
