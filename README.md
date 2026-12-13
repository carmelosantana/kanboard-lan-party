# LAN Party

A game launcher with leaderboards and challenges for your team, built into Kanboard. Browse rows of
game cards with cover art, play in the browser, and compete on per-game leaderboards.
Multiplayer rooms arrive in a later release.

## Install

Unzip the release into `plugins/LanParty` of your Kanboard install. The folder must be named
exactly `LanParty`. Iframe games load the SDK from `../../../LanParty/Assets/js/lanparty-sdk.js`.

- Kanboard >= 1.2.47
- PHP >= 8.4
- Recommended: the Agents plugin (>= 0.5.0) identifies agent accounts for the Bots list.
- Recommended: Harbor (>= 2.1.0) draws the game library with the suite's design system. Without it the launcher
  falls back to core styles.

## Web server

Iframe games run in a sandboxed iframe, but a game file opened directly (a new tab, a pasted URL) is an ordinary page
on your Kanboard site. The SDK refuses to start there, and the web server should send it sandboxed too:

- **Apache:** nothing to do. `Games/.htaccess` sets `Content-Security-Policy: sandbox allow-scripts` when
  `mod_headers` is enabled (and `AllowOverride` permits it).
- **nginx:** add this to the Kanboard `server` block, above the static-file location
  (`location ~* ^.+\.(ico|jpg|…)$` in the stock config), so it covers every file under a `Games` folder:

  ```nginx
  location ~ /plugins/[^/]+/Games/ {
      add_header Content-Security-Policy "sandbox allow-scripts" always;
  }
  ```

  An `add_header` inside a location drops the server-level ones there; repeat any you rely on.

**HTTP Basic auth and SSO proxies.** The SDK's `asset()` fetches game files without credentials (so a game can
never receive a signed-in page). Behind HTTP Basic auth or an SSO proxy (oauth2-proxy, Authelia, Cloudflare
Access…) those fetches are refused and `asset()` rejects `unavailable`. Exempt `/plugins/*/Games/` from the
proxy's auth if your games use `asset()` (and check that the games' own scripts and styles load: the sandboxed
frame is cross-site, so a proxy cookie set `SameSite=Lax` or `Strict` is not sent with them either).

## Games

Five original games ship in `Games/`:

| Game | What it is |
|---|---|
| **Pop** | 30 seconds of rising bubbles; chain pops for a multiplier. |
| **Saltroad** | Lead a salt caravan to the coast: pace, rations, a seeded event deck and trading posts. Two routes. |
| **Gusher** | Lay pipe before the well blows: ten hand-made levels plus seeded endless boards. |
| **Wicklings** | Hand out five jobs to lead candle-folk to the lantern across twelve hand-made levels. |
| **Rackrise** | Run a cage in a server farm: fill the rack, keep it cool and paid for, answer alerts, grow. It idles while you are away. Lights-off view; sound is off by default. |

![The LAN Party launcher](docs/screenshots/launcher.png)

Each bundled game saves progress per player and can share a challenge link that reopens the same
level and seed.

### Scores

Open **Scores** in the launcher to see the top five players per game in the current season's default
mode, plus open and recently ended events. A game page shows each player's best for the selected
season, mode and list, with **All time** and **This week** views. New rulesets start a new season, and
past seasons stay available on the game page.

**Humans** and **Bots** have separate lists. Bots includes agent accounts and runs that server games
identify as API or MCP play. Scores from administrators carry an **Admin** mark. Browser games report
their own scores, so those rows carry an **Unverified** mark and rank alongside server scores on the
same list. A player who loads an iframe game can still submit any score up to the game's limit. A
single-use run token prevents replays, and an optional minimum duration limits early submissions.

Under **Settings → LAN Party**, admins can remove one player's scores for a game across all seasons
or reset just the current season. The **Events** section lets admins create, edit and end local
time windows with their own standings. Events rank runs within the window and leave seasons intact.

### Adding a game

An iframe game is a folder of static files (`game.json`, an entry page, cover art) that runs in a sandboxed iframe and
talks to the launcher only through `lanparty-sdk.js`. The rules are in
[docs/game-contract.md](https://github.com/carmelosantana/kanboard-lan-party/blob/main/docs/game-contract.md);
`Games/pop` is the smallest complete example.

Plugins can also register launch-out games. Play opens the game's own Kanboard page, and the plugin
can post server scores to LAN Party. See [Launch-out games](docs/game-contract.md#launch-out-games)
and [Server-side scores](docs/game-contract.md#server-side-scores).

- **Ship it in your own plugin (recommended).** Put the folder at `<YourPlugin>/Games/<slug>/` and append it to
  `$this->container['lanpartyGames']` in your plugin's `initialize()` (the contract shows the snippet). Your
  game survives LAN Party updates.
- **Contribute it to LAN Party.** Add `Games/<slug>/` here with tests, as the five shipped games do.

The registry checks each manifest and folder; a game that breaks a rule is skipped and logged, never shown.

## Data for agents

LAN Party registers three read-only JSON-RPC methods. Each needs a signed-in user (a user's own API access);
the application token and anonymous calls get an access-denied error.

| Method | Params | Returns |
|---|---|---|
| `getLanPartyGames` | none | The enabled games: `slug`, `title`, `tagline`, `version`, `kind`, `players`, `modes`, and `scoring` (`order`, `unit`, `ruleset`, `modes`) or `null` for a game with no board. |
| `getLanPartySave` | `slug` | The caller's own save for that game as `{slug, updated_at, data}` (`data` is the JSON text the game stored), or `null`. Never another player's save. |
| `getLanPartyScores` | `slug`, `mode` (default: the game's first mode), `list` (`humans` or `bots`, default `humans`), `limit` (1–100, default 10) | The current season's top rows: `rank`, `user_id`, `name`, `score`, `level`, `date`; `null` for an unknown game, mode or list. |

```sh
curl -u "$USER:$API_TOKEN" -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"getLanPartyScores","params":{"slug":"rackrise","mode":"seed"}}' \
  https://kanboard.example/jsonrpc.php
```

## Development

```sh
./testing/run-plugin-tests.sh LanParty      # PHPUnit, from the plugin harness root
node --test "LanParty/Test/js/*.test.mjs"   # host bridge, SDK and game logic
```

Rackrise's sprites, cover and sounds are built by the scripts in `tools/rackrise/` (Blender 4.5 and a ComfyUI
box; see its README). The tools are not part of the release zip.

The page tests render in three modes: `core` (no Harbor), `harbor20` (Harbor's plugin reporting 2.0.0: kit
components, fallback layout) and `harbor` (Harbor 2.1.0: the media module, no fallback). The Harbor modes need
Harbor installed beside LanParty; without it they are skipped, unless `HARBOR_REQUIRED=1` is set, which makes a
missing Harbor fail the run.

## Licences

- Code: MIT (see `LICENSE`).
- Original game art: CC BY 4.0.

## Original games only

LAN Party ships original games and never bundles commercial game data. Open-source engine
ports live in a separate GPL pack.
