#!/usr/bin/env bash
# SPDX-License-Identifier: MIT
# Builds Rackrise's art with headless Blender under a memory cap.
#   tools/rackrise/build.sh [--only id,id] [--art] [--samples N]   render into Games/rackrise
#   tools/rackrise/build.sh --check                                build twice into scratch folders and compare
# BLENDER overrides the binary (default ~/Apps/blender-4.5.9-linux-x64/blender). See README.md.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
OUT="$(cd "$HERE/../../Games/rackrise" && pwd)"
BLENDER="${BLENDER:-$HOME/Apps/blender-4.5.9-linux-x64/blender}"
[[ -x "$BLENDER" ]] || { echo "build.sh: no Blender at $BLENDER (set BLENDER)" >&2; exit 1; }
"$BLENDER" --version | head -1 | grep -q '^Blender 4\.5\.' || { echo "build.sh: needs Blender 4.5.x" >&2; exit 1; }

run() {  # run <out dir> [build.py args…]
  local out="$1"; shift
  local cap=(); command -v systemd-run >/dev/null && cap=(systemd-run --user --scope -q -p MemoryMax=8G -p MemorySwapMax=0 --)
  "${cap[@]}" "$BLENDER" -b --factory-startup -noaudio --python-exit-code 1 -P "$HERE/build.py" -- --out "$out" "$@" \
    | grep -E '^RESULT|Error|Traceback' || true
}

if [[ "${1:-}" == --check ]]; then
  a="$(mktemp -d)"; b="$(mktemp -d)"; trap 'rm -rf "$a" "$b"' EXIT
  run "$a" --art; run "$b" --art
  (cd "$a" && find . -type f | sort | xargs sha256sum) > "$a.sums"
  (cd "$b" && find . -type f | sort | xargs sha256sum) > "$b.sums"
  if diff -q "$a.sums" "$b.sums" >/dev/null; then echo "CHECK same bytes ($(wc -l < "$a.sums") files)"; rm -f "$a.sums" "$b.sums"
  else echo "CHECK differs:"; diff "$a.sums" "$b.sums" || true; rm -f "$a.sums" "$b.sums"; exit 1; fi
  exit 0
fi
run "$OUT" "$@"
