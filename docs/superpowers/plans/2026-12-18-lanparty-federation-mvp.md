# LanParty Federation MVP Implementation Plan

**Goal:** Prove that two independent LanParty hosts can share identity, saves, standings, invitations and rooms across a server-backed game and a direct WebRTC game while central services are offline.
**Mode:** hotspot
**Spec:** `docs/superpowers/specs/2026-12-18-lanparty-federation-mvp.md`
**Test suite:** `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" && node --test "Test/js/*.test.mjs"`
**Architecture:** Kanboard owns local accounts, permissions and storage. LanParty authenticates paired hosts, scopes each service to its own grants and owns admission. Game adapters confirm seats and own gameplay, signaling and result evidence.

## Execution

- **Repo:** `/home/carmelo/Projects/Kanboard/kanboard-plugins/LanParty` on `game/rackrise`, spec commit `1832bdc`. Start from a descendant carrying the spec and this plan. The branch includes local JSON-RPC and Rackrise work absent from the remote baseline. Keep both intact.
- **Baseline:** After `git fetch origin`, the suite above ran from a clean detached checkout of `origin/main` at `280c19b1d7a8d887295bfca92d11edd30cfdf892`. Exit 0, PHPUnit 381 tests and 2,230 assertions with 13 deprecations, Node 198 passed. These numbers describe the baseline only.
- **Runner:** `../testing/run-plugin-tests.sh` delegates to `../harness/testing/run-plugin-tests.sh`. Use the absolute wrapper below with the candidate checkout path. The filter fails on zero matches. Use a private KB_SRC for asset tests if Kanboard points at another checkout. PHP 8.4 and Node 22 are installed. Local tests use SQLite, controlled clocks and in-process peers. Real database checks require Docker. The final pilot needs two HTTPS hosts and separate browser networks.
- Work inline with factory:tdd. Start with one failing behavior, rule out setup failures, make it green and repeat. Commit each coherent milestone after its PASS check. Review shared boundaries at Tasks 2, 5, 8 and 10 before consumers, then review the integrated result. No agent dispatch is implied.
- The source decisions are Kanboard #8115 and its nine children. Tasks 1–4 establish trust. Tasks 5–8 deliver user features. Tasks 9–12 prove both transports. The Planet Beige relay evaluation below is a future decision outside the MVP gate.

## Global Constraints

- Keep direct Play usable with federation disabled or offline. Preserve local `entry` versus `launch`, the nine host bridge operations, sandbox, request nonce, reusable CSRF checks and read-only JSON-RPC methods. Never publish the internal catalog. Do not change production games to serve as fixtures.
- Use additive, replay-safe migrations in all three dialects. Schema version 3 is the starting point. Each task adding a migration advances VERSION together, extends the endpoint harness in order and tests upgrades from the preceding version. Never renumber a migration already released. Use isolated tests with two independent stores and real concurrent connections where noted.
- Keep service traffic separate from browser sessions. Use established authenticated transport, scoped credentials and framework authorization. No secrets, raw private saves, addresses or signaling in logs or evidence. No dependencies assumed. Run powerup:supply-chain before adding or updating any dependency.
- For each new operation update the explicit dispatch allowlist, sender, receiver, wire documentation and negative tests together. Keep the v1 operation names below stable. Do not reuse `LanPartyProcedure::METHODS` for federation. Test unavailable peers, mismatched scope and disabled games through the public interface. Use original install references when linking or unlinking accounts.

## Future decision for Planet Beige · Relay-only play

Before opening public multiplayer on planetbeige.com, evaluate **relay-only by default** for WebRTC titles. Keep this independent of the mandatory direct-play pilot and of ordinary static games. No TURN service, vendor purchase or deployment is authorized by this plan.

- Compare a managed TURN service and an operator-run instance in a separate staging trial. Budget regional hosting, egress, credential issuance, rotation, abuse controls, retention and incident response. The goal is hiding players' network addresses from other players. The relay operator still handles connection metadata.
- Configure both ends with [WebRTC relay transport policy](https://www.w3.org/TR/webrtc/#dom-rtcconfiguration-icetransportpolicy) before gathering. A TURN URL alone still allows direct candidates. Issue short-lived, room-scoped access after admission. Exclude network addresses from application messages and public diagnostics.
- On two independent networks inspect candidate **types** and selected path at both ends without recording IPs or SDP. Require relay-only selection through reconnect and ICE restart. Simulate expired credentials, blocked UDP and relay outage. Show an unavailable state, release the seat and observe zero direct fallback attempts. Changing to direct requires a new explicit unanimous decision under Kanboard #8123.
- Compare join success, p95 time to first playable action, reconnect success, relayed bytes per player-minute and projected cost per 1,000 player-hours against direct play. Document provider visibility and deletion terms. Use [TURN](https://www.rfc-editor.org/rfc/rfc8656) and [WebRTC IP privacy](https://www.rfc-editor.org/rfc/rfc8828) as references. Decide on a public default only after evidence and a budget review.

### Task 1: Establish peer storage and a two-host test harness

**Files:** `Schema/Sqlite.php`, `Schema/Mysql.php`, `Schema/Postgres.php`, `Test/SchemaV3Test.php`, `Test/EndpointHarness.php`, `Test/FederationHarness.php`, `Test/FederationSchemaTest.php`, `Model/PeerStore.php`

1. Upgrade a populated v3 fixture twice. Assert legacy scores, saves and run tokens survive, A and B store independent approvals, and duplicate (peer, operation ID) writes cannot both commit. Removing the composite unique key must fail the concurrent insertion assertion.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter FederationSchemaTest`
   Expected: FAIL (v3 lacks peer approvals and operation receipts)

2. Add v4 peer, game mapping, receipt and outbound delivery tables with peer generation, unique request nonce and operation constraints. Make partial migration restart safe. Replace the literal latest-version assertion in SchemaV3Test with a v3 shape check and assert current VERSION in FederationSchemaTest. Build two isolated stores, adjustable clock and a delivery queue supporting drops, retries, delay and reordering.
3. Roll back an interrupted write, retry after commit with delivery pending and verify a stale delivery from another peer cannot alter state. Include the existing local suites.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" && node --test "Test/js/*.test.mjs"`
   Expected: PASS

### Task 2: Authenticate peer requests and make retries safe (review: high)

**Files:** `Plugin.php`, `Controller/LanPartyPeerController.php`, `Model/PeerStore.php`, `Model/PeerTransport.php`, `Model/PeerDispatcher.php`, `Model/PeerOutbox.php`, `Test/FederationHarness.php`, `Test/PeerTransportTest.php`, `Test/RoutesTest.php`, `docs/federation-v1.md`

1. Present A's request to the wrong recipient and repeat a consumed nonce. Both must fail before dispatch. An authenticated retry with a fresh nonce and the same operation ID returns the prior result. Removing recipient binding or changing the operation body without rejecting the retry must break tests.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter PeerTransportTest`
   Expected: FAIL (peer route and authenticated dispatch are absent)

2. Register only POST `lanparty/federation/v1/exchange` for session-independent peer traffic. Scope public routing to the exact controller action. Require operator-configured mutual TLS with peer identity supplied by the trusted TLS terminator, stripped of client-supplied identity headers. Fail closed without verified binding. Document certificate exchange, rotation and revocation, HTTPS origin checks, no redirects, bounded timeouts and the local-only setup fallback. Limit the serialized envelope to 512 KiB, separately from the decoded save limit. Exercise an oversized envelope before dispatch, then a smaller envelope with a 65,537-byte save at Task 5.
3. Freeze `version`, `sender`, `recipient`, `generation`, `operation`, `operation_id`, `nonce`, `expires_at` and `payload`. Reject unknown operations and stale generations. Serialize mutation, receipt and outbox enqueue in one transaction. Retry delivery on a bounded drain triggered by active requests and an explicit admin retry action in Task 3. Check live grants before redisplaying results. Exercise crash before commit, response loss after commit, changed payload, replay and concurrent duplicate delivery. Revocation must leave a narrowly scoped terminal notification deliverable without reopening ordinary traffic.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter 'PeerTransportTest|RoutesTest'`
   Expected: PASS

### Task 3: Pair operators and exchange approved game capabilities

**Files:** `Plugin.php`, `Controller/LanPartyPeersController.php`, `Model/PeerStore.php`, `Model/PeerDispatcher.php`, `Model/PeerDirectory.php`, `Template/config/sidebar.php`, `Template/config/peers.php`, `Test/PeerDirectoryTest.php`, `Test/RoutesTest.php`, `docs/federation-v1.md`

1. With central services unreachable, approve A alone and expect no discovery. Approve B, match different slugs by one publisher HTTPS ID and hide disabled/private games. Replacing exact ID comparison with slug equality or accepting one approval must fail. Cover Kanboard #8116 and Kanboard #8118.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter PeerDirectoryTest`
   Expected: FAIL (no admin pairing flow or filtered projection)

2. Add admin-only settings and pending-delivery retry with CSRF-protected approval by address or invitation and operator verification of peer identity. Implement `peer.approve`, `peer.revoke` and `games.list`. Limit pending peers to approval. Pair by canonical HTTPS origin, expose only `game_id` and `protocols` from opted-in mappings to enabled GameRegistry entries. Resolve trusted local launch targets. On mismatch suppress network actions only.
3. Test a revoked peer, expired invitation and reapproval. Reject old grants through generation checks shared by downstream services. Document cold start and the absence of any required central directory.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter 'PeerDirectoryTest|RoutesTest'`
   Expected: PASS

### Task 4: Link home identities and support offline unlinking

**Files:** `Schema/Sqlite.php`, `Schema/Mysql.php`, `Schema/Postgres.php`, `Plugin.php`, `Controller/LanPartyIdentityController.php`, `Model/IdentityLink.php`, `Model/PeerDispatcher.php`, `Template/launcher/index.php`, `Template/launcher/identity.php`, `Test/EndpointHarness.php`, `Test/FederationSchemaTest.php`, `Test/IdentityLinkTest.php`, `docs/federation-v1.md`

1. Under Kanboard #8117, link accounts with distinct names after two sign-ins, then unlink B during an A outage. Relink and deliver the old cancellation. Removing the link-generation check must break the new association. Matching names without proof must never link.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter IdentityLinkTest`
   Expected: FAIL (local IDs have no cross-host association)

2. Add v5 home identities, local associations and revocable service grants. Implement `link.begin`, `link.confirm` and `link.revoke` using expiring single-use confirmation tied to the two authenticated sessions. Name both accounts before confirmation. Home origin plus stable player ID is the identity. Leave recovery at home. Preserve (install, local user) score records under Kanboard #7639.
3. Stop local access immediately on either unlink, queue cancellation and recheck authorization at use. Require two fresh sign-ins to relink. Exercise disabled users and concurrent confirmations.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter 'IdentityLinkTest|FederationSchemaTest'`
   Expected: PASS

### Task 5: Sync one private save and resolve offline conflicts (review: high)

**Files:** `Schema/Sqlite.php`, `Schema/Mysql.php`, `Schema/Postgres.php`, `Plugin.php`, `Model/PeerDispatcher.php`, `Model/SaveSync.php`, `Model/SaveModel.php`, `Controller/SaveController.php`, `Controller/LanPartySyncController.php`, `Template/launcher/game.php`, `Template/launcher/sync.php`, `Test/EndpointHarness.php`, `Test/FederationSchemaTest.php`, `Test/SaveSyncTest.php`, `Test/SaveControllerTest.php`, `docs/federation-v1.md`

1. For Kanboard #8119, deny ungranted reads, continue A's save on B, edit both while disconnected, cancel resolution and retain both copies. Change A again before choosing. Removing the compare-and-set on the final choice must lose that edit and fail.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter SaveSyncTest`
   Expected: FAIL (one local replacement cannot retain divergent revisions)

2. Add v6 home revisions and local drafts keyed by player and publisher game ID. Implement `save.read` and `save.write` with per-game consent, `format`, `base_revision` and raw JSON text. Keep existing SDK and local save/load shapes. Share a sync service between the controller and participating launch-out games. Preserve local writes if transport fails. Compare home revisions atomically, show source and time for both, and stop remote access after revocation.
3. Pass valid JSON strings of exactly 65,536 and 65,537 bytes including quotes directly to the service, below the transport envelope limit. Assert only the second fails with `too_large` before persistence. Changing > to >= must reject the first. Reject an incompatible format without replacing data. Test an interrupted draft write and two tabs resolving together.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter 'SaveSyncTest|SaveControllerTest|FederationSchemaTest'`
   Expected: PASS

### Task 6: Rank each reporting host separately and verify individual runs

**Files:** `Schema/Sqlite.php`, `Schema/Mysql.php`, `Schema/Postgres.php`, `Plugin.php`, `Model/SharedBoard.php`, `Model/PeerDispatcher.php`, `Model/ScoreService.php`, `Controller/ScoresController.php`, `Controller/LanPartyPeersController.php`, `Controller/LanPartyIdentityController.php`, `Template/config/peers.php`, `Template/launcher/identity.php`, `Template/launcher/scores.php`, `Test/EndpointHarness.php`, `Test/FederationSchemaTest.php`, `Test/SharedBoardTest.php`, `Test/ScoreServiceTest.php`, `docs/federation-v1.md`

1. For Kanboard #8120, link the player with A's 900 Verified and B's 1,000 server-reported points. Assert two ranked rows, B first, and a badge only on A. Removing reporting origin from the grouping or inheriting verification from the player must fail. Replay the same run and then alter its payload.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter SharedBoardTest`
   Expected: FAIL (the existing board groups by local user only)

2. Add v7 shared results, issuer policy, evidence references and moderation state. Wire `score.report` and `score.list` to a separate shared view. Enqueue eligible server results transactionally from ScoreService::record when the game declares scoring.shared, the operator enables it and the player permits it. Never export ScoreModel browser submissions. Deduplicate by reporting origin, publisher ID and run_ref. Preserve the original on conflicting retry.
3. Keep game, ruleset, mode and Humans/Bots partitions, high/low order and earliest ties. Accept Verified only from the board's check or an approved verifier for this game and ruleset. Test wrong scope, opt-out, issuer removal, abuse reporting, per-host rate limits and delisting. Keep local eventTop unchanged. Pin shared event windows to a ruleset and UTC [start,end). Test both boundaries. Preserve local service callers when federation is disabled.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter 'SharedBoardTest|ScoreServiceTest|FederationSchemaTest'`
   Expected: PASS

### Task 7: Deliver friends-only Now Playing and expiring invitations

**Files:** `Schema/Sqlite.php`, `Schema/Mysql.php`, `Schema/Postgres.php`, `Plugin.php`, `Model/PeerDispatcher.php`, `Model/Friendship.php`, `Model/ActivityInbox.php`, `Model/RoomAvailability.php`, `Controller/LanPartySocialController.php`, `Controller/LauncherController.php`, `Template/launcher/index.php`, `Template/launcher/game.php`, `Template/launcher/inbox.php`, `Assets/js/lanparty-social.js`, `Test/EndpointHarness.php`, `Test/FederationSchemaTest.php`, `Test/ActivityInboxTest.php`, `Test/js/social.test.mjs`, `docs/federation-v1.md`

1. Use a fake clock and availability provider for Kanboard #8121. A nonfriend on the same server must see nothing. Test reciprocal requests, default-off activity, Appear Offline, expiry at 60 seconds and invitations across disconnects. Omitting the friendship generation check must resurrect a delayed pre-block invite after re-friending and fail.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter ActivityInboxTest && node --test Test/js/social.test.mjs`
   Expected: FAIL (friendship, expiry and inbox actions are missing)

2. Add v8 friendship generations, blocks, activity and inbox records. Implement `friend.request`, `friend.accept`, `friend.remove`, `friend.block`, `presence.read`, `invite.send`, `invite.cancel` and `invite.answer`. Use signed-in, CSRF-checked local writes. Support explicit opt-in, the optional PresenceSettings::isHidden veto and a standalone hide control. Refresh every 20 seconds. Share only game, status and authorized room reference. Hide stale Join.
3. Queue room invites only while joinable and challenges until deadline. Use a closed-by-default RoomAvailability contract until Task 8. Validate game ID, ruleset, mode, level, seed and deterministic compatibility. Recheck at delivery and acceptance. Test block and unfriend separately, simultaneous invitations both ways, delayed cancellation, unreachable peers, retained finished results and hiding after expiry.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter 'ActivityInboxTest|FederationSchemaTest' && node --test Test/js/social.test.mjs`
   Expected: PASS

### Task 8: Reserve seats atomically and hand off to the game (review: high)

**Files:** `Schema/Sqlite.php`, `Schema/Mysql.php`, `Schema/Postgres.php`, `Plugin.php`, `Model/PeerDispatcher.php`, `Model/RoomAvailability.php`, `Model/RoomService.php`, `Model/GameAdapter.php`, `Model/ActivityInbox.php`, `Controller/LanPartyRoomController.php`, `Template/launcher/inbox.php`, `Template/launcher/game.php`, `Template/launcher/room.php`, `Assets/js/lanparty-room.js`, `Test/EndpointHarness.php`, `Test/FederationSchemaTest.php`, `Test/RoomServiceTest.php`, `Test/js/room.test.mjs`, `docs/federation-v1.md`

1. Race two eligible connections for the final seat under Kanboard #8122. Exactly one wins. Removing the atomic capacity condition or omitting outstanding reservations from occupancy must fail. Retry the winning attempt without allocating another seat. Confirm at 29 seconds, then test a separate reservation at 30 seconds.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter RoomServiceTest && node --test Test/js/room.test.mjs`
   Expected: FAIL (an invitation has no atomic admission or game confirmation)

2. Add v9 rooms, participants, roster revisions and expiring reservations. Register RoomService as the availability provider. The creating host owns `room.read`, `room.join`, `room.confirm`, `room.leave` and closure. Validate access, game, protocol, state and capacity together. Bind a single-use reservation to player, game, room and attempt. Never transfer credentials through URLs, status or logs.
3. Add a trusted local GameAdapter registration with confirm, release and finish callbacks. Release on failure, exit, decline, closure or expiry. Test stale confirms, wrong-game redemption, revocation, interruption before commit and losing a response. Close the room and remove pending invites. No adapter means local Play only.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter 'RoomServiceTest|ActivityInboxTest|FederationSchemaTest' && node --test Test/js/room.test.mjs`
   Expected: PASS

### Task 9: Provide an isolated server-backed pilot game

**Files:** `tools/pilot/LanPartyPilot/Plugin.php`, `tools/pilot/LanPartyPilot/Schema/Sqlite.php`, `tools/pilot/LanPartyPilot/Schema/Mysql.php`, `tools/pilot/LanPartyPilot/Schema/Postgres.php`, `tools/pilot/LanPartyPilot/plugin.json`, `tools/pilot/LanPartyPilot/Controller/PilotMatchController.php`, `tools/pilot/LanPartyPilot/Model/PilotMatch.php`, `tools/pilot/LanPartyPilot/Template/play.php`, `tools/pilot/LanPartyPilot/Games/turn-race/game.json`, `tools/pilot/LanPartyPilot/Games/turn-race/cover.svg`, `tools/pilot/LanPartyPilot/Assets/js/turn-race.js`, `Test/PilotMatchTest.php`, `Test/js/turn-race.test.mjs`, `docs/pilot.md`

1. Install the fixture into an isolated temporary plugins tree in tests. Require two accepted players, one legal turn, a resumable save and a server-computed finish with WebRTC unavailable. Changing the server to trust a submitted score or allowing a move before seat confirmation must fail.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter PilotMatchTest && node --test Test/js/turn-race.test.mjs`
   Expected: FAIL (no registered launch-out pilot or authoritative match)

2. Build a test-only companion plugin with a seeded, alternating two-player race to a target. Use the existing launch-out manifest and register a GameAdapter. Bind moves to the current member and expected turn. Use pilot schema v1 for match state, turns and expiring game messages, with atomic revision checks. Give the remote player a confirmed game session using a single-use handoff posted to the operator-approved game endpoint. Keep the handoff out of URLs. Serve match actions at the room host. Test that the session cannot enter another match. Use the same publisher ID at A and B despite different local URLs. Connect private saves, challenges, activity, invites and server results. Keep pilot registrations outside the default Games scan.
3. Test duplicate and out-of-order turns, reload and a second finish. Document setup, operator mapping, teardown and the supported protocol. Use the same game rules for an independently checked WebRTC fixture.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter 'PilotMatchTest|GameRegistryTest' && node --test Test/js/turn-race.test.mjs`
   Expected: PASS

### Task 10: Enforce unanimous consent before direct WebRTC (review: high)

**Files:** `tools/pilot/LanPartyPilot/Plugin.php`, `tools/pilot/LanPartyPilot/Controller/PilotMatchController.php`, `tools/pilot/LanPartyPilot/Model/PilotSignaling.php`, `tools/pilot/LanPartyPilot/Model/PilotMatch.php`, `tools/pilot/LanPartyPilot/Template/play.php`, `tools/pilot/LanPartyPilot/Games/direct-race/game.json`, `tools/pilot/LanPartyPilot/Games/direct-race/cover.svg`, `tools/pilot/LanPartyPilot/Assets/js/direct-race.js`, `Test/PilotSignalingTest.php`, `Test/js/turn-race.test.mjs`, `Test/js/direct-race.test.mjs`, `docs/pilot.md`

1. Under Kanboard #8123 instrument peer construction, candidate gathering, negotiation and signaling sends. With one refusal, timeout or withdrawal each count must be zero and the seat released. Moving connection creation before the unanimous roster check or retaining a vote across roster changes must fail.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter PilotSignalingTest && node --test Test/js/direct-race.test.mjs`
   Expected: FAIL (no transport-specific consent or signaling guard)

2. Register a distinct direct game with its own publisher ID, matching save and challenge support and versioned game protocol. Show IP exposure before explicit consent. Admit via the same RoomService. The game backend binds votes to the current attempt and roster revision, clears them on membership changes and authorizes signaling only after unanimity. Bind game-owned signaling to admitted participants. Keep SDP and ICE outside federation and logs. Let players decline and leave.
3. Connect only after authorization. Bound ordered turn messages, handle duplicate offers, failure and disconnect. Revalidate moves and results independently on the backend before shared reporting. Test that peer-only claims stay local, one valid game action completes and relay-only policy never silently downgrades to direct. No live TURN deployment in this task.

   Run: `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-plugin-tests.sh "$PWD" --filter 'PilotSignalingTest|PilotMatchTest' && node --test Test/js/direct-race.test.mjs Test/js/turn-race.test.mjs`
   Expected: PASS

### Task 11: Validate pilot evidence and reject incomplete runs

**Files:** `tools/pilot/check-evidence.mjs`, `Test/js/pilot-evidence.test.mjs`, `docs/pilot.md`

1. Feed synthetic records to the checker. Omit B as room host, drop the unanswered-prompt case and inject one pre-consent candidate event in separate tests. Each must fail. A validator checking only a final success flag would miss all three.

   Run: `node --test Test/js/pilot-evidence.test.mjs`
   Expected: FAIL (there is no two-game evidence validator)

2. Implement a read-only checker taking the evidence file and expected commit as positional arguments. Require run ID, candidate SHA, game and protocol versions, browser versions, role, ordered event counts and result for each case. Reject missing, duplicate, failed, stale or foreign records and unexpected fields. Accept only an allowlist of labels and numeric observation values. Never collect credentials, player names, raw saves, IPs or signaling.
3. Require both host directions for both games, central dependencies absent, the full common checklist and transport-specific observations from Task 12. Test a truncated file, mixed concurrent run IDs, repeated validation of identical input, an old SHA and a valid synthetic matrix. Keep synthetic fixtures distinct from actual pilot evidence.

   Run: `node --test Test/js/pilot-evidence.test.mjs`
   Expected: PASS

### Task 12: Prove both games across independent hosts with central services offline (orchestrator)

**Files:** `docs/pilot.md`, `docs/pilot-results.md`, `tools/pilot/check-evidence.mjs`

1. Use Kanboard #8124 as the acceptance gate. From a clean committed candidate set PILOT_EVIDENCE to a new private absolute path outside Git for this run. Provide a partial matrix with only server gameplay. Requiring both games makes this fail even with every server case green.

   Run: `node tools/pilot/check-evidence.mjs "$PILOT_EVIDENCE" "$(git rev-parse HEAD)"`
   Expected: FAIL (missing direct gameplay, refusal and timeout observations)

2. Run the full local suite and pinned database suites against the same commit. Record exit codes. Provision two independent HTTPS installations with separate stores and operators, two linked test players, a third contender and separate browser networks. Install the test-only companion on both. Keep hosted account services, Planet Beige, Kanworks and directories unavailable from cold start. Verify direct-capable connectivity without a paid relay.
3. For each game and each room host A/B, start with fresh peer state. Verify one-sided approval hides games, mutual approval reveals only approved IDs, mismatch hides Join, both sign-ins link, offline unlink and relink preserve history, offline save conflict survives cancel, then resolves. Record both host standings, duplicate retry, wrong-ruleset verifier and local-only client claims. Test nonfriend isolation, Appear Offline, stale presence, offline invitations, room close, challenge deadline, block and unfriend separately.
4. Race the last seat, retry, abandon, expire and reject late confirmation. Play and finish the server game without WebRTC. For direct play record refusal, no answer and withdrawal with zero connection attempts, then fresh unanimous success, a game action, finish and changed roster. Revoke peers in both directions and verify local play survives. A missing direction, an early connection or a failed observation blocks acceptance.
5. Capture a fresh complete evidence file for that SHA. Validate before writing the sanitized summary. Report the version, case counts, actual failures and any outstanding limitations in docs/pilot-results.md. Keep per-run files separate, never append to the partial input or replace unrelated results. Tear down test accounts and services after capture.

   Run: `node tools/pilot/check-evidence.mjs "$PILOT_EVIDENCE" "$(git rev-parse HEAD)"`
   Expected: PASS

**Orchestrator-run:** `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-realdb-tests.sh LanParty mariadb "$(git rev-parse HEAD)"` `/home/carmelo/Projects/Kanboard/kanboard-plugins/testing/run-realdb-tests.sh LanParty postgres "$(git rev-parse HEAD)"`

Commit the report after validating the tested SHA. A report-only commit must identify its tested parent. Record results on the plan ticket. A green synthetic checker suite alone cannot close this milestone.
