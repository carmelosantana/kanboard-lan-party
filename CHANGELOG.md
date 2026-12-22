# Changelog

## 0.8.0 — 2026-12-22

- A game shared with a paired host now has a **Shared** view on its page. It reads the paired host's board live
  and shows which host reported each run and whether that board verified it. Local standings stay the default and
  keep working when the other host is out of reach. However many people look, the other host gets one request at a
  time.
- Games can declare `scoring.display` so boards print a readable score, such as `61.1 WPM` instead of `611`.

## 0.7.0 — 2026-12-20

- New game: **Rackrise**. Run one cage in a server farm: pick a site and a budget, fill the rack, keep it
  cool, keep the power and the money in line, answer what goes wrong, and grow from a closet to a campus. It
  keeps running while you are away. The score is your best day of server revenue, with a board per budget.
- Every part in Rackrise is modelled to rack-standard sizes and rendered from Blender scripts in
  `tools/rackrise/`; the page lights each LED from the game's state.
- Rackrise has a **Lights off** view (the room goes dark and the racks glow) and sound effects, which are off
  until you turn them on.
- Agents and scripts can read LAN Party over JSON-RPC: `getLanPartyGames`, `getLanPartySave` (the caller's own
  save) and `getLanPartyScores`. All three need a signed-in user; the application token is refused.

- Add opt-in federation between approved Kanboard hosts, with peer management, linked identities,
  and cross-host rooms and event exchange. Remote peers require mutual TLS. Local games, saves and
  leaderboards remain available with federation disabled.

## 0.6.1 — 2026-12-19

- Replaying an upgrade now keeps the names, roles and lists recorded with existing scores.

## 0.6.0 — 2026-12-11

- List LAN Party in Harbor's app launcher.
- The scores page has a back link and quieter empty text.

## 0.5.0 — 2026-12-01

- The launcher and the game page use Harbor's media kit when Harbor 2.1.0 or later is installed, and follow your
  theme (light, dark or auto, and Compact density); only the hero stays dark. The game library rows, cards and hero
  follow Harbor's media markup contract, and the challenge, empty states and player badges are kit components.
- Without Harbor (or with Harbor 2.0), a small colour-free fallback stylesheet lays out the rows and caps the art
  so pages fit a phone; core's theme styles the rest, and callouts carry core's alert classes.
- The play overlay is a kit stage with a floating bar and core buttons; `lanparty.css` keeps only its geometry.
  Left and Right still move between the cards of a row.
- Leaderboard filters use the kit's segmented controls.
- `plugin.json` recommends Harbor 2.3.0. The bundled games keep `lanparty-sdk.js?v=0.4.0`, and
  third-party games can continue using the same SDK and game endpoints.
- The moderation page uses the Harbor settings kit for event management and score removal. Score removal
  shows the target and score count before confirmation. Resetting the current season requires typing
  `reset`.

## 0.4.0 — 2026-12-01

- LAN Party hosts local scores for iframe and launch-out games, with separate Humans and Bots
  lists per game, mode and season. Existing scores migrate into season `1`.
- Game pages show season, mode and list choices, plus Unverified marks for browser-reported scores
  and Admin marks for administrators. The Scores hub shows current-season leaders and events.
- Admins can create, edit and end events. Reset clears only the current season, and removing a
  player's scores for a game covers all seasons.
- Game contract v1.2 adds scoring declarations for launch-out games, the `lanpartyScores` PHP service,
  and optional `mode` in `submitScore()`.

## 0.3.0 — 2026-11-29

- Game contract v1.1 adds launch-out games. A plugin can list a game in LAN Party and link Play to its
  own Kanboard page. Existing v1 iframe games keep working unchanged.

## 0.2.0 — 2026-11-25
- Security: a score is accepted only with a single-use run token issued by the game page, bound to the player
  and game; each accepted score returns the next token. Scores stay client-reported.
- Security: a player holds at most one unused run token per game; loading the game page again replaces it, so
  reloads no longer add rows to `lanparty_runs`.
- Docs: README and the game contract state that a player who loads the game page can still post any score up
  to `scoring.max`; the run token stops replays and blind scripted posts, and admins moderate the boards.
- Manifest: optional `scoring.min_seconds` rejects scores sent sooner than that after the run began.
- Settings → LAN Party: admins remove a player's scores for a game, or reset a game's board.

## 0.1.0 — 2026-11-20

- Game launcher page with rows of game cards, a hero banner and per-game pages.
- Game registry: games are static folders registered through `lanpartyGames`, checked against the v1 manifest
  and folder rules; invalid games are skipped and logged, duplicates keep the first registration.
- Sandboxed play overlay (`<iframe sandbox="allow-scripts">`) with a postMessage bridge and the
  `lanparty-sdk.js` game SDK: ready, asset, file, submitScore, leaderboard, save, load, share, exit.
- Scores with all-time and weekly leaderboards (best per player), bounds checks and a 5-second rate limit;
  agent users stay off the boards when the Agents plugin is installed.
- Per-player game saves (up to 64 KB of JSON).
- Challenge links: a shared level and seed reopen the game on the same run.
- Game files opened outside the launcher stay sandboxed: the SDK stops the page, and `Games/.htaccess` (Apache)
  or the README's nginx snippet serve them with `Content-Security-Policy: sandbox allow-scripts`.
- Sample game `Pop`, and the game contract for authors in `docs/game-contract.md`.
- Original game `Saltroad`: lead a salt caravan across a short or long route; seeded event deck for
  challenges, trading posts, saved journeys.
- Game `Gusher`: an oil pipe-flow puzzle with ten hand-made levels and seeded endless boards; the seeded piece
  queue gives challengers the same pieces.
- Original game `Wicklings`: lead candle-folk to the lantern with five jobs across twelve hand-made levels;
  a deterministic fixed-step simulation, scores in wicks (max 7000), saved level progress.
