# LAN Party Federation Two-Host Interoperability Pilot

> **Status** A live two-host pilot ran on `2026-12-19` UTC against clean archived candidate `2b1f6aae93f07d0637dabf0f819d5c42bd8cd974` ([Kanboard #8159](https://work.beige.codes/task/8159) / #8124) and passed all 68 validated cases in [docs/pilot-results.md](pilot-results.md). The federation core (Tasks 3–8, schemas v4–v9, documented in [docs/federation-v1.md](federation-v1.md)), the isolated test-only pilot companion ([tools/pilot/LanPartyPilot/Plugin.php](../tools/pilot/LanPartyPilot/Plugin.php), Tasks 9–10), and the read-only evidence validator ([tools/pilot/check-evidence.mjs](../tools/pilot/check-evidence.mjs)) with its 67-test synthetic suite ([Test/js/pilot-evidence.test.mjs](../Test/js/pilot-evidence.test.mjs)) are implemented in the working tree.

A passing synthetic test run never closes the pilot milestone. Acceptance requires a live run on a clean, committed candidate SHA across two independent HTTPS hosts (`A` and `B`) and two separate browser networks, with all central services offline, verified through raw case observations, validated by [tools/pilot/check-evidence.mjs](../tools/pilot/check-evidence.mjs), and summarized in [docs/pilot-results.md](pilot-results.md).

## 1. Pilot Companion Installation & Two-Host Prerequisites (Tasks 8–10)

The pilot games (`turn-race` and `direct-race`) live in a **test-only companion plugin** under [tools/pilot/LanPartyPilot/](../tools/pilot/LanPartyPilot/Plugin.php), outside `LanParty/Games/`. Because [Plugin.php](../Plugin.php) scans only `LanParty/Games/*`, default LAN Party installations never load or advertise pilot fixtures.

Provision two independent HTTPS Kanboard installs (`A` and `B`, Kanboard `>= 1.2.47`, PHP `>= 8.4`) with separate databases, separate administration, two linked test player accounts per host plus a third contender identity for seat-race testing, and two separate browser networks. Keep all test accounts, saves, and scores isolated from production data, and keep Planet Beige, Kanworks, hosted account services, and hosted directories offline throughout.

1. **Install `LanParty` and copy `LanPartyPilot` separately under Kanboard's `plugins/` directory**
   - Install `LanParty` (`>= 0.7.0`, schema v9) at `<PLUGINS_DIR>/LanParty` on both `A` and `B`.
   - **Copy** `tools/pilot/LanPartyPilot` separately to `<PLUGINS_DIR>/LanPartyPilot` on both `A` and `B` as a **sibling directory** next to `<PLUGINS_DIR>/LanParty` (do not symlink inside `LanParty/` or nest it under `LanParty/Games/`). [tools/pilot/LanPartyPilot/plugin.json](../tools/pilot/LanPartyPilot/plugin.json) requires `LanParty >= 0.7.0`, and [PilotMatchController.php](../tools/pilot/LanPartyPilot/Controller/PilotMatchController.php) reads `LanParty`'s copy catalog from `$container['lanpartyCopy']` registered in [Plugin.php](../Plugin.php).
   - On load, Kanboard executes pilot schema v1 ([tools/pilot/LanPartyPilot/Schema/Pilot.php](../tools/pilot/LanPartyPilot/Schema/Pilot.php) via `Sqlite.php` / `Mysql.php` / `Postgres.php`), creating the seven pilot tables (`lanparty_pilot_rounds`, `lanparty_pilot_challenges`, `lanparty_pilot_matches`, `lanparty_pilot_proposals`, `lanparty_pilot_turns`, `lanparty_pilot_consent`, `lanparty_pilot_messages`), and [tools/pilot/LanPartyPilot/Plugin.php](../tools/pilot/LanPartyPilot/Plugin.php) registers both games in `$container['lanpartyGames']` and both [Model/GameAdapter.php](../Model/GameAdapter.php) instances in `$container['lanpartyAdapters']`.
2. **Enable root URL rewriting on both hosts**
   - Set `define('ENABLE_URL_REWRITE', true);` in Kanboard's `config.php` on both `A` and `B` and route each host at the **root** of its canonical HTTPS origin (for example `https://a.example` and `https://b.example`, with no subpath prefix) through `index.php`.
   - Both the federation exchange route (`POST /lanparty/federation/v1/exchange`, `Role::APP_PUBLIC`) and the pilot companion routes (`GET/POST /lanparty/pilot/turn`, `GET/POST /lanparty/pilot/turn/enter`, `GET/POST /lanparty/pilot/direct`, `GET/POST /lanparty/pilot/direct/enter`, `POST /lanparty/pilot/action`, where the `enter` and `action` endpoints are `Role::APP_PUBLIC`) require root URL rewriting. [Model/RoomService.php](../Model/RoomService.php) constructs the browser handoff POST target directly as `$peer . $game->handoffPath` (`/lanparty/pilot/turn/enter` or `/lanparty/pilot/direct/enter`), so disabled rewriting or subpath hosting breaks both peer exchange and seat confirmation.
3. **Configure peer mTLS and environment variables**
   - Follow [docs/federation-v1.md](federation-v1.md) Sections 2–3 on both hosts: generate dedicated per-origin client keypairs, exchange public PEM certificates and SHA-256 fingerprints out of band, configure each reverse proxy / TLS terminator on `/lanparty/federation/v1/exchange` to require client certificates and pass non-HTTP `LANPARTY_TLS_VERIFY=SUCCESS` and `LANPARTY_TLS_PEER=<exact verified peer HTTPS origin>` (stripping any client-supplied `LANPARTY_TLS_*` headers), and set `LANPARTY_ORIGIN`, `LANPARTY_CLIENT_CERT`, and `LANPARTY_CLIENT_KEY` in PHP's environment.
   - Leave `LANPARTY_PILOT_POLICY` unset (or set `LANPARTY_PILOT_POLICY=direct`) for standard direct-play trials. See Section 4 for the fail-closed `LANPARTY_PILOT_POLICY=relay-only` check and unrecognized-policy handling.
   - Optionally set `LANPARTY_PILOT_STUN` on the room host to one simple `stun:hostname:port` URI (for example `stun:stun.example.org:3478`, with no credentials, path, or query string) pointing at an independently operated STUN server that works with all central services offline. There is no third-party default. Leaving `LANPARTY_PILOT_STUN` unset uses host candidates only, and an invalid value fails closed by disabling `direct-race`. See Section 4 for details.

## 2. Host Mapping Examples & Pilot Game Setup

Both pilot manifests ([tools/pilot/LanPartyPilot/Games/turn-race/game.json](../tools/pilot/LanPartyPilot/Games/turn-race/game.json) and [tools/pilot/LanPartyPilot/Games/direct-race/game.json](../tools/pilot/LanPartyPilot/Games/direct-race/game.json)) declare `version: "1.0.0"`, `players: {min: 2, max: 2}`, and `scoring: {order: "high", unit: "points", max: 1000, shared: true, deterministic: true, ruleset: "1", modes: [{id: "race", label: "Race"}]}`.

After mutual operator approval under **Settings -> Federated peers** (`GET /lanparty/peers`) starting from empty peer state (`cold-start`), map both enabled pilot games on both hosts `A` and `B` using matching canonical publisher HTTPS game IDs (even when host origins or local URLs differ):

| Local Slug | Example Publisher HTTPS `game_id` (Identical on A & B) | Supported Protocols (Comma-Separated) | Purpose of Each Protocol Token |
|---|---|---|---|
| `turn-race` | `https://games.example/turn-race` | `turn-race/1, save/1, score/1` | `turn-race/1`: room adapter, joinable presence, challenges · `save/1`: private save sync · `score/1`: shared standings |
| `direct-race` | `https://games.example/direct-race` | `direct-race/1, save/1, score/1` | `direct-race/1`: room adapter, joinable presence, challenges · `save/1`: private save sync · `score/1`: shared standings |

- **Protocol mismatch check (`mismatchedJoin=0`)** Temporarily changing one host's game protocol (for example to `turn-race/2`) causes `RoomService::compatible` and `PeerDirectory::resolve` to fail closed, disabling remote room join and joinable presence while local Play stays intact.
- **Challenge protocol filter** `ActivityInbox::challengeProtocols` excludes `save/*` and `score/*` tokens from deterministic challenges and restricts games with a registered `GameAdapter` to their gameplay protocol (`turn-race/1` or `direct-race/1`).
- **Additional per-feature opt-ins during the pilot**
  - **Home identity & shared scores** (`GET /lanparty/identity`): link accounts across `A` and `B` with fresh password or OAuth sign-ins on both hosts, and enable shared score reporting per mapped game (`score.allow`).
  - **Private save sync** (`GET /lanparty/sync/turn-race` and `GET /lanparty/sync/direct-race`): enable the per-game `save` grant on **both** hosts after verifying reads fail before opt-in.
  - **Approved score verifier** (`GET /lanparty/peers`): authorize host `A` as a verifier only for `(peer, game_id, ruleset="1")` on the board being checked. Verify wrong-ruleset attestations receive no `Verified` badge.
  - **Friends & Now Playing** (`GET /lanparty/social`): create home player IDs, complete reciprocal friend requests, and opt into Now Playing (`enabled=1`, `hidden=0`).

## 3. Game Launch, Seat Confirmation, Abandon, Expiry, Votes & Consent

### Room Launch, Seat Handoff, Confirmation & Abandon

1. **Owner creates room & launches**
   - On the room host, the owner opens **Multiplayer room** (`GET /lanparty/room?slug=turn-race` or `slug=direct-race` via [Controller/LanPartyRoomController.php](../Controller/LanPartyRoomController.php) and [Template/launcher/room.php](../Template/launcher/room.php)), creates a room (`command=create`, `capacity=2`, `mode=race`, `autoStart=true`, owner occupies seat `0` as `owner:<user_id>`), optionally sends a room invite to a mutual friend (`command=invite`, which immediately calls `PeerOutbox::onActivity` for that invite's `operation_id`), and clicks **Play** (`GET /lanparty/pilot/turn?room=<id>` or `/lanparty/pilot/direct?room=<id>`). Opening `/lanparty/pilot/turn` or `/lanparty/pilot/direct` without an owned open room redirects back to `/lanparty/room?slug=<slug>`. Closing a room (`command=close`) cancels pending outgoing room invitations and immediately calls `PeerOutbox::onActivity` to drain up to `1` due outbox delivery.
   - **Deterministic challenge launch** `ActivityInbox::challengeProtocols` filters out `save/*` and `score/*` protocols and narrows adapted games to their gameplay protocol (`turn-race/1` or `direct-race/1`) in both `/lanparty/social` and `ActivityInbox::validOffer`. Accepting a challenge on `/lanparty/social` links to `GET /lanparty/game/<slug>?invite=<64-hex>` -> `GET /lanparty/pilot/<turn|direct>?invite=<64-hex>`. [PilotMatchController.php](../tools/pilot/LanPartyPilot/Controller/PilotMatchController.php) verifies `$offer['protocol'] === $slug.'/1'`, renders [Template/challenge.php](../tools/pilot/LanPartyPilot/Template/challenge.php), and on CSRF-checked `POST` creates the room and stores `(room_id, seed, deadline)` in `lanparty_pilot_challenges`. `PilotMatch::admit` refuses admission once `deadline <= time()`.
2. **Remote player reserves, confirms seat & follows session-checked GET redirect**
   - On the visiting host, the friend opens `/lanparty/room?slug=<slug>&peer=<room-host>&room=<id>` (from Now Playing or an accepted room invite) and submits **Request seat** (`command=join`). `LanPartyRoomController` stores a 30-second session retry tuple (`lp_room_<sha256>` with `{attempt, proof, expires}`) and calls `RoomService::reserve` (`room.join` carrying `proof_hash = SHA-256(proof)`). Retrying reuses the same `(attempt, proof)` without taking a second seat. A second contender racing for seat `1` receives `conflict` (`409`).
   - Clicking **Continue to game** submits the hidden-field `POST` form (`room`, `attempt`, `proof` — never placed in URLs, presence, or logs) to `https://<room-host>/lanparty/pilot/<turn|direct>/enter`. [Assets/js/lanparty-room.js](../Assets/js/lanparty-room.js) enforces single submission and counts down the `<= 30`-second hold from `navigation[0].responseStart`, disabling submit once expired.
   - On the room host, `POST /lanparty/pilot/<turn|direct>/enter` in `PilotMatchController::enter` sets `Cache-Control: no-store` and calls `RoomService::redeem($room, $slug, $attempt, $proof)`. Confirmation succeeds at `29` seconds and fails at `30` seconds (reaped automatically by `RoomService::seats`). Inside `SAVEPOINT lanparty_game`, `PilotMatch::admit` creates the `lanparty_pilot_matches` row (seeded target `10 + ord(sha256(seed)[0]) % 5` in `10..14`, roster `['owner:<owner_id>', '<attempt>']`) and `lanparty_pilot_rounds` row. Because `autoStart = true` and `capacity = 2`, confirmation atomically sets `lanparty_rooms.started = 1`, sealing the room while both seats stay occupied.
   - After redemption succeeds, `PilotSession::admit` ([Model/PilotSession.php](../tools/pilot/LanPartyPilot/Model/PilotSession.php)) stores a 1-hour room-scoped session entry (`lp_pilot_<room>`) on the room host, and `PilotMatchController::enter` redirects (`302`) to `GET /lanparty/pilot/<turn|direct>/enter?room=<id>` with no `attempt` or `proof` in the URL.
   - `GET /lanparty/pilot/<turn|direct>/enter?room=<id>` sets `Cache-Control: no-store`, loads `$roster = $this->lanpartyRooms->roster($room) ?? $this->pilotMatch->completed($room)`, and requires matching `$roster['game'] === $slug` and valid `PilotSession::member($room, $roster, 0)` before rendering the seat `1` match page. Admitted guests can reload safely without resubmitting the consumed `proof`, and a room ID alone without a matching session receives HTTP `403`.
3. **Abandon, decline, leave, replacement guests & expiry timers**
   - **Pre-confirm abandon or decline** On `/lanparty/room`, clicking **Leave room** (`command=leave` -> `room.leave`) releases the held seat immediately. Waiting `>= 30` seconds expires the hold automatically so the next contender can be admitted and late handoff returns HTTP `403`.
   - **In-game leave, decline & replacement guest** All in-game commands target `POST /lanparty/pilot/action` with reusable CSRF, `Cache-Control: no-store`, and `<meta name="referrer" content="no-referrer">` ([Template/play.php](../tools/pilot/LanPartyPilot/Template/play.php)). Clicking **Leave room** (`command=leave`), declining direct consent, withdrawing consent, or losing seat eligibility clears `PilotSession` (on leave) and invokes `RoomService::exit($room, $member)` or seat reaping. Releasing seat `1` while the owner stays in the open room (`closed = 0`) sets `lanparty_rooms.started = 0`, increments `revision`, and runs `PilotMatch::release` (deleting `lanparty_pilot_messages`, `lanparty_pilot_consent`, and unfinished `lanparty_pilot_rounds`). The open pilot room can then accept a replacement guest with a fresh seat reservation and `attempt`, a fresh match row, and fresh direct-consent votes. When the owner exits or a match finishes (`RoomService::finish` / `RoomService::close`), `closed` becomes `1`, and finished or closed rooms are never reopened.
   - **Key expiry timers in the working tree**:
     - `30` s — `RoomService` seat reservation hold (`lanparty_room_members.expires_at` and `lanparty-room.js` countdown).
     - `60` s — `PilotSignaling` unanimous consent window (`lanparty_pilot_consent.expires_at`).
     - `60` s — `PilotSignaling` non-trickle SDP message TTL (`lanparty_pilot_messages.expires_at`).
     - `10` s — `direct-race.js` ICE gathering completion timeout (`iceGatheringState === 'complete'`).
     - `30` s — `play.js` post-authorization WebRTC data-channel connection timeout (`connectionTimer`).
     - `1500` ms — `play.js` status polling interval (`AbortSignal.timeout(10000)` per request, and owner status polls also refresh Now Playing).
     - `3600` s (1 hour) — `PilotSession` admitted remote-player session TTL (`lp_pilot_<room>`).
     - Challenge `deadline` — `PilotMatch::admit` rejects rooms whose challenge deadline has passed.

### Server-Backed Play (`turn-race`) vs Direct Consent, Votes & Signaling (`direct-race`)

- **`turn-race` (server-backed)** [Template/play.php](../tools/pilot/LanPartyPilot/Template/play.php) loads only [turn-race.js](../tools/pilot/LanPartyPilot/Assets/js/turn-race.js) and [play.js](../tools/pilot/LanPartyPilot/Assets/js/play.js) — never `direct-race.js` and never `RTCPeerConnection`. Players alternate turns advancing `1`, `2`, or `3` spaces (`command=move` -> `PilotMatch::move`) against `lanparty_pilot_matches` with atomic `revision` compare-and-set and idempotent turn replay via `lanparty_pilot_turns`.
- **`direct-race` (direct WebRTC with mandatory unanimous consent)**
  - **Disclosure before connection** [Template/play.php](../tools/pilot/LanPartyPilot/Template/play.php) renders `webrtc.consent.title`, `webrtc.consent.disclosure` (disclosing IP exposure without a relay and noting that room admission and friendship never imply consent), optional `webrtc.consent.stun` formatted with the validated `LANPARTY_PILOT_STUN` URI when configured (disclosing that the operator STUN server can learn the player's network and IP address after every player agrees and that STUN is not a relay), and `webrtc.scores.peer_only_local`, with **I understand and consent to direct connection** (`accept`), **Decline direct connection and leave** (`decline`), and (after accepting) **Withdraw consent and leave** (`withdraw`).
  - **Roster-bound votes (`PilotSignaling`)** [Model/PilotSignaling.php](../tools/pilot/LanPartyPilot/Model/PilotSignaling.php) binds each consent attempt to `roster_hash = SHA-256(json_encode([roster.revision, roster.members]))`, generates a 32-hex `attempt`, and sets `expires_at = now + 60`. Each `accept` sets bit `1 << seat`, and unanimity requires `votes === 3` and `closed === ''`. Until `authorized === true`, `PilotSignaling::send`, `PilotSignaling::receive`, and `PilotMatchController` (`send`, `receive`, `move`) fail closed (`{"error": "forbidden"}`, and non-member calls to `action` return HTTP `403`), and [direct-race.js](../tools/pilot/LanPartyPilot/Assets/js/direct-race.js) constructs zero `RTCPeerConnection` instances, gathers zero ICE candidates, performs zero negotiations, and sends zero signaling messages.
  - **Decline, withdrawal & timeout**
    - `decline` or `withdraw`: marks `closed`, clears `votes` and `lanparty_pilot_messages`, and releases the acting member's seat via `RoomService::exit` (clearing `started = 0` and incrementing room `revision` when the guest leaves while the owner stays, so the open room can accept a replacement guest on a fresh attempt and fresh votes). Closing or navigating away (`pagehide`) while voting or connecting fires a `keepalive` `withdraw`.
    - `timeout` (`now >= expires_at` before `votes === 3`): marks `closed = 'timeout'`, clears `votes` and messages, and releases **both** roster members (closing the room because the owner is released).
    - All three outcomes finish with zero WebRTC construction, candidate gathering, negotiation, or signaling sends.
  - **Roster change** Any change to `roster.revision` or `roster.members` invalidates `roster_hash`. Requests for the prior `attempt` return `{"error": "forbidden"}`, `open` deletes old consent and messages and issues a new `attempt` with `votes = 0`, and `play.js` halts with `webrtc.consent.roster_changed`. Prior consents are never reused.
  - **Authorized signaling & dual-reported backend turns** Only once `authorized === true && votes === 2 && !closed && policy === 'direct'` does seat `0` construct `new RTCPeerConnection({ iceServers })` (`[]` when `LANPARTY_PILOT_STUN` is unset, or `[{ urls: config.stun }]` when a valid operator STUN URI is configured), open ordered DataChannel `race/1`, wait for non-trickle `iceGatheringState === 'complete'` (up to `10` s), re-check `ready`, and post `{type: 'offer', sdp}` (`<= 32,768` bytes, 60-second TTL in `lanparty_pilot_messages`, never in federation metadata or logs). Seat `1` receives the offer and posts `{type: 'answer', sdp}`. Moves travel over the DataChannel (`{turn, step}`, `<= 128` bytes) **and** both players report `(turn, step)` to `POST /lanparty/pilot/action` (`command=move` -> `PilotMatch::direct`). `lanparty_pilot_proposals` tracks a `votes` bitmask per `(match_id, turn_no, step_size)` and advances official match state only when **both** players agree (`votes === 3`). Peer-only claims never advance backend state or export to shared boards.

### Completion Reporting Behavior (`PilotMatch::publish`)

> **Important working-tree behavior** **Only room-owner completion currently reports via local `ScoreService` and pilot save.**

When a match finishes (`state.winner !== null`), `PilotMatchController` calls `RoomService::finish` and then `PilotMatch::publish` ([Model/PilotMatch.php](../tools/pilot/LanPartyPilot/Model/PilotMatch.php)). `PilotMatch::publish` runs idempotently once per round (`lanparty_pilot_rounds.reported = 1`) for **`owner_id` (seat `0`) only**:

- Calls `$container['lanpartyScores']->record($slug, $owner, $score, ...)` with `score = 1000` (owner win) or `900` (owner loss), `mode = 'race'`, `season = '1'`, `run_ref = SHA-256(match_id + '|0')`, `finished_at`, and `attestation = {game_id, ruleset: '1', evidence_ref: run_ref}`. When `score/1` is mapped and the owner opted into shared scores on `/lanparty/identity`, `ScoreService::record` enqueues `score.report` transactionally.
- Calls `SaveModel::save($owner, $slug, ...)` with JSON `{"run": "<run_ref>", "finished_at": <int>, "seed": "<seed>", "score": <900|1000>, "races": <count>}`.
- The remote visiting player (seat `1`) is authenticated on the room host solely by `PilotSession` (not a local Kanboard account on the room host) and does **not** trigger a score record or save write on either host.
- **Pilot execution impact** To exercise `rankings` (`verifiedA=900`, `serverReportedB=1000`, `linkedPlayerRows=2`) and `saves` (`continuedOnB`, `offlineEditB`, `changedA`, `conflict`), run matches with the linked player acting as **room owner on host `A`** (recording `A`'s run/save — e.g., losing `900` on `A` for the verified `900` row) and as **room owner on host `B`** (recording `B`'s run/save — e.g., winning `1000` on `B` for the server-reported `1000` row).

## 4. Browser Policy, Optional STUN, Relay-Only Non-Implementation, and Planet Beige Relay Evaluation

### Browser Policy & Optional `LANPARTY_PILOT_STUN`

- Run `browserA` and `browserB` on two separate browser networks using supported browser families (`chrome`, `chromium`, `edge`, `firefox`, `safari` with `major > 0`).
- **`turn-race` (`server-play`)** Disable WebRTC in the browser (or block `RTCPeerConnection` via browser policy or extension) and confirm `webRtcEnabled=0`, zero peer connections, zero candidate gatherings, zero negotiations, and zero signaling sends while completing the match. `turn-race` ignores `LANPARTY_PILOT_STUN` and never discloses or uses a STUN server.
- **`direct-race` (`direct-play`, refusal, unanswered, withdrawal, roster-change)** Enable direct WebRTC on two separate browser networks.
  - **Default (unset `LANPARTY_PILOT_STUN`)** There is no built-in or third-party STUN default. Leaving `LANPARTY_PILOT_STUN` unset or empty passes `iceServers: []` to [direct-race.js](../tools/pilot/LanPartyPilot/Assets/js/direct-race.js), using non-trickle host candidates only.
  - **Optional operator STUN (`LANPARTY_PILOT_STUN`)** When separate NATed networks need server-reflexive candidates, set `LANPARTY_PILOT_STUN` on the room host to **one** simple `stun:hostname:port` URI (for example `stun:stun.example.org:3478`). Credentials (`user@`), paths, query strings, `turn:` URIs, ports outside `1..65535`, and lists are rejected by `PilotSignaling::stun`. Use an independently operated STUN server that keeps working with Planet Beige, Kanworks, hosted account services, and hosted directories offline.
  - **Consent disclosure & post-consent use** When valid `LANPARTY_PILOT_STUN` is set, [Template/play.php](../tools/pilot/LanPartyPilot/Template/play.php) displays `webrtc.consent.stun` with the exact STUN URI before the consent buttons, disclosing that the server can learn the player's network and IP address after every player agrees and that STUN is not a relay. [play.js](../tools/pilot/LanPartyPilot/Assets/js/play.js) passes `iceServers: [{ urls: config.stun }]` only after unanimous consent is active.
  - **Invalid configuration fails closed** An invalid `LANPARTY_PILOT_STUN` value (or an unrecognized `LANPARTY_PILOT_POLICY` value outside empty, `direct`, and `relay-only`) sets the resolved direct policy to `disabled`. `PilotMatchController::play` releases the seat via `RoomService::exit` and returns `{"error": "forbidden"}`, and `play.js` leaves immediately with `rooms.state.unavailable`, zero `RTCPeerConnection` construction, and no automatic TURN fallback.

### Relay-Only Mode Is Not Implemented (No Silent Downgrade)

Relay-only WebRTC (TURN) is **not implemented** in this working tree, and there is no automatic TURN fallback. Setting `LANPARTY_PILOT_POLICY=relay-only` on the room host verifies fail-closed refusal with **zero downgrade to direct play**:

- **Server (`PilotMatchController::play`)** Any `direct-race` action when `LANPARTY_PILOT_POLICY` resolves outside `direct` (including `relay-only` and `disabled`) immediately calls `RoomService::exit($room, $member)` (releasing the seat) and returns `{"error": "forbidden"}`.
- **Client (`play.js` & `direct-race.js`)** When `data-policy === 'relay-only'`, `play.js` immediately calls `leave('webrtc.relay_only.unavailable')`, showing *"Relay-only play is currently unavailable. Your seat has been released, and no direct connection was attempted."* without creating an `RTCPeerConnection` or sending signaling. Any other non-`direct` policy (such as `disabled` from invalid `LANPARTY_PILOT_STUN` or `LANPARTY_PILOT_POLICY`) leaves immediately with `rooms.state.unavailable` and zero WebRTC activity.

### Per-Game Optional Relay Evaluation for Planet Beige (Future Decision)

Before opening public multiplayer on `planetbeige.com`, evaluate **relay-only by default** per game for WebRTC titles as a separate future staging decision outside this MVP gate (and separate from ordinary static/iframe games). **No TURN service, vendor purchase, or deployment is implemented or authorized here.** When that evaluation runs:

- Compare a managed TURN service against an operator-run TURN instance in an isolated staging trial, budgeting regional hosting, egress, short-lived room-scoped credential issuance/rotation, abuse controls, retention, and incident response (hiding players' IP addresses from each other while documenting relay-operator metadata visibility and deletion terms).
- Enforce WebRTC [`iceTransportPolicy: "relay"`](https://www.w3.org/TR/webrtc/#dom-rtcconfiguration-icetransportpolicy) on both ends **before** gathering (a TURN URL alone still allows direct candidates), issue room-scoped credentials only after admission, and exclude IP addresses from application messages and diagnostics.
- On two independent networks, inspect candidate **types** and selected paths at both ends without recording IPs or SDP through reconnect and ICE restart, and test expired credentials, blocked UDP, and relay outage: the client must show an unavailable state, release the seat, and attempt **zero direct fallback** (switching to direct play requires a new explicit unanimous consent decision under Kanboard #8123).
- Measure join success, p95 time to first playable action, reconnect success, relayed bytes per player-minute, and projected cost per 1,000 player-hours against direct play, referencing [RFC 8656 (TURN)](https://www.rfc-editor.org/rfc/rfc8656) and [RFC 8828 (WebRTC IP privacy)](https://www.rfc-editor.org/rfc/rfc8828), before choosing a public default.

## 5. Automated Checks & Validator CLI

Run the existing local suites and the read-only validator against the exact candidate commit SHA.

```sh
/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD"
node --test "Test/js/*.test.mjs"
node --test Test/js/pilot-evidence.test.mjs
```

Validate a live capture file stored outside Git at a private absolute path (`$PILOT_EVIDENCE`).

```sh
node tools/pilot/check-evidence.mjs "$PILOT_EVIDENCE" "$(git rev-parse HEAD)"
```

- **Success** Prints `PASS 68 cases` to stdout and exits `0` without modifying the file.
- **Failure** Prints `FAIL invalid pilot evidence` to stderr and exits `1` without echoing parser input or filesystem paths.
- **Capture rules** Use a fresh file outside Git for each live run. Never commit raw evidence files, append to partial captures, or mix synthetic test fixtures with live evidence.

## 6. Exact 68-Record Matrix

`tools/pilot/check-evidence.mjs` requires a JSON array containing every unique `(game, host, case)` combination exactly once — **68 records total**.

| Group | Games | Hosts | Cases | Records |
|---|---|---|---:|---:|
| Common cases | `turn-race`, `direct-race` | `A`, `B` | 14 | 56 |
| Server-backed play | `turn-race` | `A`, `B` | 1 | 2 |
| Direct WebRTC play & consent | `direct-race` | `A`, `B` | 5 | 10 |
| **Total** | **2** (`turn-race` = 30, `direct-race` = 38) | **2** (`A`, `B`) | **20 keys** | **68** |

## 7. Exact Record Schema

Every record must be a JSON object with **exactly 12 top-level keys**. No extra or missing keys are permitted.

| Field | Type & Validation |
|---|---|
| `run_id` | 32-character lowercase hex (`/^[0-9a-f]{32}$/`), identical across all 68 records |
| `sha` | 40-character lowercase hex matching the CLI commit SHA argument on all 68 records |
| `game` | Exact string `turn-race` or `direct-race` |
| `gameVersion` | Semver string matching `/^\d+\.\d+\.\d+$/`, consistent across all records for the same `game` |
| `protocolVersion` | Positive safe integer (`> 0`), consistent across all records for the same `game` |
| `browserA` | Array `[family, major, ...]` of length `2`–`5`, family in `chrome`, `chromium`, `edge`, `firefox`, `safari`, `major > 0`, all version parts non-negative safe integers, identical across all 68 records |
| `browserB` | Same tuple rules and run-wide consistency as `browserA` |
| `host` | Exact string `A` or `B` |
| `case` | Exact case key from Section 8 |
| `central` | Exact 4-key object with `hostedAccounts`, `planetBeige`, `kanworks`, and `directories` all equal to `0` |
| `events` | Exact ordered array of `[label, count]` pairs matching Section 8 (counts must be safe integers, never strings or booleans) |
| `result` | Exact string `pass` |

Each valid record contains `16` JSON keys (`12` top-level keys plus `4` keys in `central`) and zero colons inside allowed string values. The checker verifies that the raw JSON text contains exactly `records.length * 16` (`1088`) colons so duplicate JSON keys cannot hide a failed result or central dependency.

## 8. Required Case Keys & Ordered Event Checkpoints

Every case requires the exact ordered `[label, count]` pairs below. In `direct-play`, `>0` denotes any safe integer greater than zero (`positive`).

### Common Cases (14 keys, 4 records each = 56 records)

| Case Key | Events | Ordered `[label, count]` Checkpoints |
|---|---:|---|
| `cold-start` | 11 | `independentHttpsHosts=2`, `separateNetworks=2`, `pairedPeers=0`, `approvals=1`, `gamesVisible=0`, `mutualApproval=1`, `differentLaunchUrls=1`, `approvedGameVisible=1`, `privateGamesVisible=0`, `mismatchedJoin=0`, `localPlay=1` |
| `identity` | 10 | `signIns=2`, `linked=1`, `peerOffline=1`, `unlinked=1`, `localAccess=0`, `reconnected=1`, `revocationDelivered=1`, `freshSignIns=2`, `relinked=1`, `historyPreserved=1` |
| `saves` | 9 | `readsBeforeOptIn=0`, `optedIn=1`, `continuedOnB=1`, `offlineEditB=1`, `changedA=1`, `conflict=1`, `cancelled=1`, `draftsRetained=2`, `chosenCopyApplied=1` |
| `rankings` | 6 | `verifiedA=900`, `serverReportedB=1000`, `linkedPlayerRows=2`, `retryAddedRows=0`, `browserExports=0`, `wrongRulesetBadges=0` |
| `friends` | 9 | `sameHostNonfriendViews=0`, `mutualFriends=1`, `optedIn=1`, `activityVisible=1`, `refreshStopped=1`, `expiredWithin60s=1`, `staleJoin=0`, `appearOffline=1`, `offlineViews=0` |
| `offline-invite` | 2 | `queuedOffline=1`, `deliveredWhileValid=1` |
| `room-close` | 3 | `pendingInvite=1`, `roomClosed=1`, `remainingInvites=0` |
| `challenge-deadline` | 3 | `pendingChallenge=1`, `deadlineReached=1`, `remainingChallenges=0` |
| `block` | 10 | `invitedAB=1`, `invitedBA=1`, `blocked=1`, `activityVisible=0`, `pendingAB=0`, `pendingBA=0`, `newInvites=0`, `refriended=1`, `revivedInvites=0`, `completedResultsPreserved=1` |
| `unfriend` | 10 | `invitedAB=1`, `invitedBA=1`, `unfriended=1`, `activityVisible=0`, `pendingAB=0`, `pendingBA=0`, `newInvites=0`, `refriended=1`, `revivedInvites=0`, `completedResultsPreserved=1` |
| `seats` | 9 | `lastSeatContenders=2`, `admitted=1`, `retryExtraSeats=0`, `abandoned=1`, `seatReleased=1`, `reservedAgain=1`, `expired=1`, `lateConfirmationsAccepted=0`, `nextPlayerAdmitted=1` |
| `seat-decline` | 3 | `reserved=1`, `declined=1`, `seatReleased=1` |
| `revoke-a` | 4 | `revokedByA=1`, `remoteRequestsAllowed=0`, `localPlay=1`, `historyPreserved=1` |
| `revoke-b` | 4 | `revokedByB=1`, `remoteRequestsAllowed=0`, `localPlay=1`, `historyPreserved=1` |

### `turn-race` Cases (1 key, 2 records)

| Case Key | Events | Ordered `[label, count]` Checkpoints |
|---|---:|---|
| `server-play` | 9 | `webRtcEnabled=0`, `joined=1`, `confirmed=1`, `backendTurn=1`, `finished=1`, `peerConnections=0`, `candidateGatherings=0`, `negotiations=0`, `signalingSends=0` |

### `direct-race` Cases (5 keys, 10 records)

| Case Key | Events | Ordered `[label, count]` Checkpoints |
|---|---:|---|
| `refusal` | 11 | `freshAttempt=1`, `admitted=2`, `disclosures=2`, `accepted=1`, `declined=1`, `peerConnections=0`, `candidateGatherings=0`, `negotiations=0`, `signalingSends=0`, `left=1`, `seatReleased=1` |
| `unanswered` | 11 | `freshAttempt=1`, `admitted=2`, `disclosures=2`, `accepted=1`, `timedOut=1`, `peerConnections=0`, `candidateGatherings=0`, `negotiations=0`, `signalingSends=0`, `left=1`, `seatReleased=1` |
| `withdrawal` | 11 | `freshAttempt=1`, `admitted=2`, `disclosures=2`, `accepted=1`, `withdrawn=1`, `peerConnections=0`, `candidateGatherings=0`, `negotiations=0`, `signalingSends=0`, `left=1`, `seatReleased=1` |
| `direct-play` | 19 | `freshAttempt=1`, `admitted=2`, `disclosures=2`, `accepted=1`, `peerConnections=0`, `candidateGatherings=0`, `negotiations=0`, `signalingSends=0`, `secondAccepted=1`, `authorized=1`, `peerConnectionsAfter>0`, `candidateGatheringsAfter>0`, `negotiationsAfter>0`, `signalingSendsAfter>0`, `directConnected=1`, `gameAction=1`, `finished=1`, `peerOnlyExports=0`, `backendVerified=1` |
| `roster-change` | 8 | `priorConsents=2`, `rosterChanged=1`, `reusedConsents=0`, `peerConnections=0`, `candidateGatherings=0`, `negotiations=0`, `signalingSends=0`, `freshPrompts=2` |

## 9. Raw Observations, Teardown, Limitations & What Remains Unverified

### Why Raw Case Observations Remain Required

[tools/pilot/check-evidence.mjs](../tools/pilot/check-evidence.mjs) is a **read-only structural validator**. It checks record completeness, key counts, metadata consistency, and ordered `[label, count]` expectations in `$PILOT_EVIDENCE`, and it does **not** drive browsers, inspect live TLS terminators, or verify that counts came from real hosts. Operators running the pilot **must directly observe every case** across both host roles (`A` hosting and `B` hosting) and both games (`turn-race` and `direct-race`), confirming each state transition from live UI, browser DevTools / WebRTC internals (without saving IPs or SDP), and server logs or tables before recording authentic counts:

- **Cold start & discovery**: one-sided approval exposes zero games. Mutual approval enables discovery across different launch URLs. Private and unmapped games stay hidden. Protocol mismatch hides remote Join while local Play works.
- **Identity & offline unlink**: both password or OAuth sign-ins link accounts. Unlinking while the peer is offline immediately halts local access. Reconnect delivers `link.revoke`. Relinking requires two fresh sign-ins and preserves pre-link local score history.
- **Saves**: reads fail before both-ends opt-in. Home save continues on `B`. Offline edit on `B` while `A` changes triggers the conflict prompt. Cancelling retains both drafts. Choosing a copy applies it cleanly.
- **Rankings**: linked player keeps host `A`'s `900` `Verified` row and host `B`'s `1000` `Server-reported` row separately on the same shared board (exercised with the player owning a completed match on each host). Identical retry adds no row. Client and browser scores stay local. Wrong-ruleset attestations earn no badge.
- **Friends, presence & invitations**: non-friend on the same host sees zero presence. Mutual friends see opted-in activity. Stopping refresh expires status and hides Join within `60` s. Appear Offline hides activity immediately. Offline invites deliver while valid. Closing a room and passing a challenge deadline remove pending invites. Blocking and unfriending (tested separately with pending invites both ways) cancel all pending invites, survive re-friending without revival, and keep completed results.
- **Seats & handoff**: two eligible contenders racing for seat `1` admit exactly one. Retrying the winning attempt allocates zero extra seats. Abandoning or declining releases the seat. Waiting `30` s expires the reservation, rejects late handoff, and admits the next contender.
- **Server-backed & direct WebRTC play**: `turn-race` finishes end-to-end with WebRTC disabled and zero WebRTC activity. `direct-race` shows zero `RTCPeerConnection`, candidate gathering, negotiation, or signaling sends before unanimity and across `refusal`, `unanswered`, `withdrawal`, and `roster-change`. Only after both accept on a fresh attempt does WebRTC connect, exchange a turn over DataChannel, verify on the backend, and finish with zero peer-only leaderboard exports.
- **Revocation**: revoking from `A` and separately from `B` blocks remote requests immediately while local Play and local history remain intact.

### Teardown Checklist

After capturing and validating `$PILOT_EVIDENCE`:

1. Complete the `revoke-a` and `revoke-b` peer revocations in **Settings -> Federated peers**, remove peer client certificates from both TLS terminators, and securely delete temporary pilot client private keys.
2. Remove `<PLUGINS_DIR>/LanPartyPilot` from both Kanboard installations (and destroy the disposable pilot hosts/databases, or drop the seven `lanparty_pilot_*` tables plus test accounts, scores, and saves if returning test hosts to clean state).
3. Unset `LANPARTY_ORIGIN`, `LANPARTY_CLIENT_CERT`, `LANPARTY_CLIENT_KEY`, `LANPARTY_TLS_VERIFY`, `LANPARTY_TLS_PEER`, `LANPARTY_PILOT_POLICY`, and `LANPARTY_PILOT_STUN` if keeping any host in local-only mode.
4. Keep raw `$PILOT_EVIDENCE` strictly outside Git and delete temporary raw captures once sanitized reporting is complete.

### Current Limitations & What Remains Unverified

- **Owner-only score and save reporting**: `PilotMatch::publish` records local `ScoreService` results and pilot `SaveModel` saves for the room owner (`seat 0`) only.
- **Host candidates by default and optional operator STUN**: leaving `LANPARTY_PILOT_STUN` unset uses `iceServers: []` (host candidates only, `10` s non-trickle ICE gathering timeout). Separate NATed networks can supply one independently operated `stun:hostname:port` server via `LANPARTY_PILOT_STUN` (disclosed before consent, contacted only after unanimity, fail-closed on invalid config, no third-party default, and no automatic TURN fallback).
- **Relay-only not implemented**: `LANPARTY_PILOT_POLICY=relay-only` fails closed by design without TURN transport or direct fallback. Planet Beige's per-game relay evaluation remains a separate future staging trial.
- **Live run scope** A live two-host HTTPS pilot ran on `2026-12-19` UTC against candidate `2b1f6aae93f07d0637dabf0f819d5c42bd8cd974` over Tailscale with private operator STUN and Chrome/Chromium `152` clients, summarized in [docs/pilot-results.md](pilot-results.md) alongside passing PHP, JavaScript, MariaDB, and PostgreSQL suite results. Public internet NAT traversal outside the mesh, TURN relay, other browser families, and UI-only execution of every host service control remain outside that run.

### Privacy & Reporting Rules

- **Forbidden data** Never place credentials, tokens (`proof`, `attempt`, CSRF), cookies, player names, emails, raw private saves, IP addresses, or WebRTC SDP/ICE payloads in evidence files, logs, or `docs/pilot-results.md`.
- **Sanitized report** Write `docs/pilot-results.md` only after a fresh live run with raw case observations passes `tools/pilot/check-evidence.mjs` for the exact candidate SHA, recording the tested SHA, game and protocol versions, browser versions, automated and real-database suite exit codes, observed outcomes, and any remaining limitations.
