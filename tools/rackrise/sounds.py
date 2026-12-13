#!/usr/bin/env python3
# SPDX-License-Identifier: MIT
"""Renders Rackrise's sound effects on a ComfyUI box and encodes them for the game.

    COMFY_URL=http://<host>:8188 tools/rackrise/sounds.py [--only id,id] [--keep-raw DIR]

Each sound is one MOSS-SoundEffect v2.0 take (Apache-2.0) from the prompt and seed in SOUNDS, rendered through
the box's Sound Effects node, then trimmed, levelled and encoded to mono MP3 with ffmpeg. The box is shared:
the script refuses to start while its queue is busy, runs one job at a time and frees the model when done.
Writes Games/rackrise/sounds/<id>.mp3 and tools/rackrise/sounds.json (what made each file). Standard library
only; needs ffmpeg on PATH.
"""
import hashlib
import json
import os
import subprocess
import sys
import tempfile
import time
import urllib.parse
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.normpath(os.path.join(HERE, "..", "..", "Games", "rackrise", "sounds"))
RECORD = os.path.join(HERE, "sounds.json")
MODEL = "MOSS-SoundEffect v2.0"
ENGINE = {"model": "local:MOSS-SoundEffect-v2.0", "device": "auto", "dtype": "auto", "inference_steps": 100,
          "cfg_scale": 4.0, "sigma_shift": 5.0, "negative_prompt": "music, melody, speech, voice, singing"}
DRY = " Single event, close-mic, dry, no reverb, no music, no voices."

# id: (prompt, seconds rendered, first seed tried, seconds kept, loudness LUFS, loop)
SOUNDS = {
    "hum": ("Steady server room ambience: rows of small cooling fans whirring and a low air-conditioning hum, "
            "constant and even, no events, no music, no voices.", 10.0, 4101, 8.0, -30, True),
    "install": ("A heavy metal server chassis sliding into an equipment rack on steel rails and latching with a "
                "firm click." + DRY, 2.0, 4102, 1.4, -20, False),
    "sell": ("A metal server chassis unlatched and pulled out of an equipment rack on steel rails, a short "
             "sliding scrape." + DRY, 2.0, 4103, 1.4, -20, False),
    "alert": ("Two short urgent electronic warning beeps from a small equipment alarm buzzer." + DRY,
              1.5, 4104, 1.0, -20, False),
    "fixed": ("One short soft electronic confirmation beep, a clean rising tone from a small device." + DRY,
              1.0, 4105, 0.7, -22, False),
    "rise": ("A bright small bell chime, three quick ascending notes, clean and short." + DRY,
             2.5, 4106, 2.0, -20, False),
    "switch": ("A wall light switch flipped once, a single crisp plastic click." + DRY, 1.0, 4107, 0.5, -20, False),
    "powerdown": ("Electrical power cutting out in a machine room: a relay clunk, then many fans spinning down "
                  "to silence. No music, no voices.", 4.0, 4108, 3.2, -20, False),
    "fan": ("A single small high-speed cooling fan spinning up to full speed, a rising whirr." + DRY,
            2.5, 4109, 2.0, -22, False),
}


def call(base, path, body=None):
    req = urllib.request.Request(base + path, data=None if body is None else json.dumps(body).encode(),
                                 headers={"Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=60) as res:
        raw = res.read()
    return json.loads(raw) if raw.strip() else {}


def idle(base):
    queue = call(base, "/queue")
    return not queue.get("queue_running") and not queue.get("queue_pending")


def render(base, sound_id, prompt, seconds, seed):
    """Queues one take and returns its FLAC bytes."""
    graph = {
        "1": {"class_type": "MossSoundEffectV2EngineNode", "inputs": dict(ENGINE)},
        "2": {"class_type": "UnifiedSoundEffectsNode", "inputs": {
            "TTS_engine": ["1", 0], "description": prompt, "duration_seconds": seconds, "seed": seed,
            "crossfade_seconds": 0.0, "enable_audio_cache": False}},
        "3": {"class_type": "SaveAudio", "inputs": {"audio": ["2", 0], "filename_prefix": "rackrise/" + sound_id}},
    }
    prompt_id = call(base, "/prompt", {"prompt": graph})["prompt_id"]
    deadline = time.time() + 1800          # the first take compiles the model and can take minutes
    while time.time() < deadline:
        time.sleep(3)
        entry = call(base, "/history/" + prompt_id).get(prompt_id)
        if not entry:
            continue
        status = entry.get("status", {})
        if status.get("status_str") == "error":
            raise SystemExit("sounds.py: %s failed on the box: %s" % (sound_id, json.dumps(status)[:600]))
        for node in entry.get("outputs", {}).values():
            for item in node.get("audio", []):
                query = urllib.parse.urlencode({"filename": item["filename"], "subfolder": item.get("subfolder", ""),
                                                "type": item.get("type", "output")})
                with urllib.request.urlopen(base + "/view?" + query, timeout=120) as res:
                    return res.read()
        if status.get("completed"):
            raise SystemExit("sounds.py: %s finished with no audio" % sound_id)
    raise SystemExit("sounds.py: %s timed out" % sound_id)


def ffmpeg(*args):
    subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-nostdin", "-y", *args], check=True)


def peak_db(path):
    """The loudest sample of a file in dBFS, from ffmpeg's volumedetect."""
    out = subprocess.run(["ffmpeg", "-hide_banner", "-nostdin", "-i", path, "-af", "volumedetect", "-f", "null", "-"],
                         capture_output=True, text=True).stderr
    for line in out.splitlines():
        if "max_volume:" in line:
            return float(line.split("max_volume:")[1].split()[0])
    return -120.0


def encode(raw, target, keep, lufs, loop):
    """Mono, leading silence cut, trimmed to `keep` seconds, levelled, MP3. A loop gets its tail folded into
    its head so the two ends meet."""
    with tempfile.TemporaryDirectory() as tmp:
        a = os.path.join(tmp, "a.wav")
        if loop:
            fold = 1.5
            ffmpeg("-i", raw, "-ac", "1", "-ar", "44100", "-af", "atrim=start=0.5:end=%.3f,asetpts=N/SR/TB" % (0.5 + keep + fold), a)
            b = os.path.join(tmp, "b.wav")
            # body = [fold, keep+fold); its first `fold` seconds fade in over the fading-out copy of the tail.
            ffmpeg("-i", a, "-filter_complex",
                   "[0]atrim=start=%(f).3f:end=%(e).3f,asetpts=N/SR/TB,afade=t=in:d=%(f).3f:curve=qsin[body];"
                   "[0]atrim=start=0:end=%(f).3f,asetpts=N/SR/TB,afade=t=out:d=%(f).3f:curve=qsin,adelay=%(d)d[tail];"
                   "[body][tail]amix=inputs=2:normalize=0,atrim=start=%(f).3f,asetpts=N/SR/TB[out]"
                   % {"f": fold, "e": keep + fold, "d": int(keep * 1000)}, "-map", "[out]", b)
            a = b
            level = "loudnorm=I=%d:TP=-3:LRA=7" % lufs
        else:
            ffmpeg("-i", raw, "-ac", "1", "-ar", "44100", "-af",
                   "silenceremove=start_periods=1:start_threshold=-45dB:start_silence=0.02,"
                   "atrim=end=%.3f,asetpts=N/SR/TB,afade=t=in:d=0.004,afade=t=out:st=%.3f:d=0.12"
                   % (keep, max(0.0, keep - 0.12)), a)
            level = "loudnorm=I=%d:TP=-2:LRA=11" % lufs
        ffmpeg("-i", a, "-af", level, "-ar", "44100", "-ac", "1", "-c:a", "libmp3lame", "-b:a", "64k",
               "-map_metadata", "-1", "-fflags", "+bitexact", "-flags:a", "+bitexact", "-write_xing", "0", target)


def main():
    base = os.environ.get("COMFY_URL", "").rstrip("/")
    if not base:
        raise SystemExit("sounds.py: set COMFY_URL to the ComfyUI box, e.g. http://host:8188")
    args = sys.argv[1:]
    only = args[args.index("--only") + 1].split(",") if "--only" in args else list(SOUNDS)
    raw_dir = args[args.index("--keep-raw") + 1] if "--keep-raw" in args else None
    unknown = [s for s in only if s not in SOUNDS]
    if unknown:
        raise SystemExit("sounds.py: unknown sound " + ", ".join(unknown))
    if not idle(base):
        raise SystemExit("sounds.py: the box is busy; try again when its queue is empty")
    os.makedirs(OUT, exist_ok=True)
    record = json.load(open(RECORD)) if os.path.exists(RECORD) else {}
    try:
        for sound_id in only:
            prompt, seconds, seed, keep, lufs, loop = SOUNDS[sound_id]
            # The model now and then returns silence. A silent take is thrown away and the next seed tried.
            for attempt in range(4):
                flac = render(base, sound_id, prompt, seconds, seed)
                with tempfile.NamedTemporaryFile(suffix=".flac") as probe:
                    probe.write(flac)
                    probe.flush()
                    loud = peak_db(probe.name)
                if loud > -30.0:
                    break
                print("sounds.py: %s seed %d was silent (%.1f dBFS peak), trying the next seed" % (sound_id, seed, loud),
                      file=sys.stderr, flush=True)
                seed += 1000
            else:
                raise SystemExit("sounds.py: %s was silent on four seeds" % sound_id)
            with tempfile.NamedTemporaryFile(suffix=".flac") as raw:
                raw.write(flac)
                raw.flush()
                if raw_dir:
                    os.makedirs(raw_dir, exist_ok=True)
                    open(os.path.join(raw_dir, sound_id + ".flac"), "wb").write(flac)
                target = os.path.join(OUT, sound_id + ".mp3")
                encode(raw.name, target, keep, lufs, loop)
            record[sound_id] = {
                "file": "sounds/%s.mp3" % sound_id, "model": MODEL, "licence": "Apache-2.0", "ai_generated": True,
                "prompt": prompt, "negative_prompt": ENGINE["negative_prompt"], "seed": seed,
                "steps": ENGINE["inference_steps"], "cfg_scale": ENGINE["cfg_scale"], "sigma_shift": ENGINE["sigma_shift"],
                "rendered_seconds": seconds, "kept_seconds": keep, "lufs": lufs, "loop": loop,
                "source_sha256": hashlib.sha256(flac).hexdigest(),
                "sha256": hashlib.sha256(open(target, "rb").read()).hexdigest(),
            }
            print("RESULT %s %d bytes" % (sound_id, os.path.getsize(target)), flush=True)
    finally:
        try:
            call(base, "/free", {"unload_models": True, "free_memory": True})
        except Exception as error:                                      # the takes are already on disk
            print("sounds.py: could not free the box: %s" % error, file=sys.stderr)
        with open(RECORD, "w") as out:
            json.dump({k: record[k] for k in sorted(record)}, out, indent=2)
            out.write("\n")


if __name__ == "__main__":
    main()
