# LanParty federation MVP

Design agreed on [Kanboard #8115](https://work.beige.codes/task/8115) · 2026-12-18
Status: specified. Implementation and pilot execution are pending.

## Why

Two clubs should be able to meet for the first time, recognize returning players
and play together even if Planet Beige and Kanworks are down. A player can take
a private save to a friend's server and still have a distinct competitive record
on each server. A room invitation should work the same way whether the game runs
on a server or connects browsers directly.

Planet Beige keeps its catalog internal. Do-Re-Metro launches directly at
<https://play.planetbeige.com/do-re-metro>. Its launch needs no federation
service, login or catalog fetch. The pilot uses independently available games.

## Decisions

| Source | Agreed behavior |
|---|---|
| Kanboard #8116 | Pair directly from a cold start. Hosted directories and accounts are optional. |
| Kanboard #8117 | A player chooses a home host. It assigns a stable ID and handles recovery. Link after both sign-ins. Either side may unlink locally. |
| Kanboard #8118 | Both operators approve a peer by HTTPS address or invitation. Either may revoke it. Exchange opted-in publisher HTTPS game IDs and supported protocol versions. |
| Kanboard #8119 | Sync one private save per game through the home host on player opt-in. Preserve offline changes and let the player resolve conflicts. |
| Kanboard #8120 | Keep one standing per player per reporting host. Only the board or its approved verifier for that game and ruleset can award Verified. |
| Kanboard #8121 | Only mutual friends can view opt-in activity and invite. Cancel pending invitations both ways on a block or unfriend. Preserve completed results. |
| Kanboard #8122 | The creating host controls admission and temporary seats. The game confirms the seat and controls play and transport. |
| Kanboard #8123 | Direct WebRTC may operate without a relay. Disclose IP exposure and require every participant's explicit consent before connecting. |
| Kanboard #8124 | Require both a server-backed game and a direct WebRTC game in the full two-host pilot, including a player declining direct play. |

## Changes

The following contracts extend the [installed game contract](../../game-contract.md).
They supersede conflicting suggestions in the [research note](../../research/decentralized-game-network-mvp.md).
The timing and size defaults below are pilot design choices. The ticket decisions
above define the product behavior.

### Peer and game discovery

A host is identified by its canonical HTTPS origin. Operators exchange addresses
or invitations, verify the intended peer and approve independently. A suggestion
from a directory confers no authority. Before mutual approval, expose no game
list or player information. Bind authenticated requests to the approved peer,
recipient and operation. Reject expired and replayed requests. Give retried
writes stable operation IDs so a fresh request can return the original result.

After pairing, each peer advertises only opted-in game IDs and supported protocol
versions. A publisher ID such as `https://studio.example/games/rally` is stable
across launch URL changes. Each operator maps it to a trusted local game.
Match IDs exactly and require a common protocol for the requested operation.
Never execute a peer-supplied URL or infer compatibility from a slug. On mismatch
disable the affected network action and keep local Play available.

Revoking a peer immediately disables local exchanges and outstanding grants for
that peer. Inform the other side when reachable. Reconnection requires both
approvals again. A peer cannot introduce another trusted peer, authorize a save
or grant a verification badge by pairing.

### Player identity and private saves

Use the pair (home origin, stable player ID). Keep each (install, local user)
association so pre-link scores retain their source under Kanboard #7639.
Never infer a link from profile names or email addresses. Require sign-in on
both sides and a player confirmation naming the accounts. A local sign-in on
either side suffices to unlink. Stop access there immediately, queue notification
if the peer is unreachable and require fresh sign-ins on both sides to relink.
Bind notifications to the link they describe so delayed delivery cannot break
a newer link. Preserve local history.

The home host owns one private JSON save per player and publisher game ID.
Use the existing 65,536-byte payload limit for the pilot. A player grants a
compatible linked game access separately from score sharing. Include a format
version and home revision. Reject incompatible formats without replacing data.
Keep a local draft when offline. On reconnect compare its base revision against
the home copy. If both changed, retain both, show source and save time, and ask
the player which to keep. Recheck the revision when applying that choice.
Cancelling leaves both copies intact. Revocation stops further sync.

### Shared rankings and challenges

Apply Kanboard #7533. The game declares shared scoring, the operator enables it
and the player can opt out. Browser-reported scores stay local, even if a peer
signs them. Reject duplicate or inconsistent submissions by reporting host,
game ID and run reference. An identical retry returns the prior result.

- Partition boards by game ID, ruleset, mode and Humans/Bots. Rank only eligible
  results, using the game's order and earliest achievement for ties.
- Within a board, take the best run for each (linked player, reporting host).
  Before linking, use the original local identity. Show the host on each row.
  Keep verification on the individual run. A shared board ranks verified and
  other server-reported runs together.
- The board verifies directly or accepts an attestation from an operator-approved
  verifier scoped to that game and ruleset. A peer connection, encrypted channel
  or agreement between players is insufficient. Preserve issuer and evidence
  references for moderation. Respect reporting, rate limits and delisting.
- A challenge carries the publisher game ID, ruleset, mode, level, seed and
  deadline. Require compatible rules and deterministic seed handling before
  accepting. Pin competitive events to one ruleset and a UTC start-inclusive,
  end-exclusive window. A challenge never overrides score eligibility.

### Friends, activity and inbox

Require mutual friendship across hosts. Server membership grants no visibility.
Now Playing defaults off. Appear Offline suppresses publication. Send only the
game, status and an authorized room reference when joinable. Refresh every
20 seconds during activity and expire stale status within 60 seconds. Hide
Join when status expires. These timers do not extend invitation lifetimes.

Keep room invites in the recipient's inbox only while the room is joinable.
Challenges expire at their deadline. Recheck friendship, blocks, expiry and
room availability on delivery and acceptance. Fail closed when eligibility
cannot be confirmed. Blocking or unfriending hides activity, stops new invites
and cancels pending ones in both directions. Propagate cancellations when a
peer reconnects. Re-friending cannot resurrect them. Preserve finished results.

### Admission and gameplay

The host that created the room owns its ID, game ID, protocol, mode, visibility,
capacity, occupancy and lifecycle. An invitation grants a chance to request a
seat. It never reserves one. The room host checks access, game compatibility,
room state and capacity in one admission operation. Count reservations against
capacity. Retry the same join without taking a second seat.

A successful request returns a single-use reservation bound to player, game,
room and attempt. For the pilot allow 30 seconds for the game to confirm.
Release immediately on decline, leave or failed handoff, and automatically on
timeout. Reject expired or reused reservations. Keep credentials out of URLs,
presence and logs. Closing the room invalidates outstanding invitations and
reservations. The game owns simulation, transport and any signaling service.

For direct WebRTC, disclose that other players may learn the player's IP
address. Collect an explicit answer from **every participant for the current
roster** before starting direct negotiation, gathering candidates or sending
peer connection details. Room admission and friendship never imply consent.
A decline, timeout or withdrawal before connection prevents direct play.
Allow exit and release the seat. A changed roster requires fresh consent before
connecting new peers. Keep signaling authenticated and scoped to the admitted
room and attempt. Never publish session descriptions or network candidates as
federation metadata. Relay service is optional. Never silently fall back from
relay-only to direct play.

## Non-goals

No public Planet Beige catalog, mandatory central account, generic Kanboard
data replication, global points balance, shared gameplay engine, mandatory TURN
service or automatic game installation. Existing iframe sandboxes and local
JSON-RPC permissions stay intact. This document defines acceptance criteria.
It does not claim a deployed service, a completed browser trial or relay costs.

## Sequencing

### Operator setup and cost

1. Two operators each provision one independent HTTPS LanParty host, A and B,
   with separate administration and storage. Use two player accounts per host
   for linking tests, two browser clients on separate networks and a third
   session or test identity to contest a seat. No Planet Beige account is needed.
2. Install or enable both pilot games on each host. Map their two publisher IDs
   to local launch targets. Provide a server game backend and game-owned WebRTC
   signaling reachable independently of central services. Use a direct-capable
   network for the success case. No paid relay is required.
3. Configure game protocols, private save formats and score reporting. Select a
   board operator and authorize a verifier for one game and ruleset. Keep test
   accounts and synthetic scores separate from production records.
4. Start with empty peer state and central services unavailable. Operators
   complete both approvals. Players perform their own sign-ins, friend requests
   and per-game choices. Ongoing work includes host uptime, backups, recovery,
   peer revocation, moderation and verifier review. Game operators maintain
   their signaling and any optional relay capacity.

### Pilot acceptance

Run the common checks for **both games**, once with server gameplay and WebRTC
disabled, then with direct WebRTC. Keep Planet Beige, Kanworks and hosted
directories unavailable throughout. Exercise A and B as room hosts. For the
WebRTC game, use an independent server-side result check for shared test runs.
Peer-only scores must remain local. Neither game alone passes the pilot.

| Check | Required observation |
|---|---|
| Cold start | One approval is insufficient. Both approvals enable discovery despite different launch URLs. Private games stay hidden. Incompatible protocol versions prevent Join. |
| Identity | Link after both sign-ins. Unlink with one host offline. Local access ends immediately. Reconnect delivers revocation. Relinking requires both sign-ins and retains history. |
| Saves | Before opt-in, no remote read succeeds. After opt-in continue on B, edit offline while A changes, cancel conflict resolution, then choose a copy. Neither draft disappears before selection. |
| Rankings | The linked player keeps A's 900 Verified and B's 1,000 server-reported as separate rows on the same board. Retry adds no row. Browser-only runs stay local. Wrong-ruleset attestations earn no badge. |
| Friends | A nonfriend sharing a host sees nothing. Mutual friends see opted-in status. Stop refresh and observe expiry. Appear Offline hides activity. |
| Invitations | Deliver offline invites while valid. Close a room and pass a challenge deadline. Both disappear. Test block and unfriend separately with pending invites each way. No pending invite survives or revives. Completed results remain. |
| Seats | Race two eligible joins for the last seat. Exactly one succeeds. Retry, abandon and expire it. Reject stale confirmation, then admit another player. |
| Server game | With WebRTC disabled, join, confirm, play a turn and finish through the backend. |
| Direct game, refusal | One player accepts and one declines. Observe zero direct negotiation, candidate gathering or peer connection attempts. The declining player can leave and the seat becomes available. Repeat with one unanswered prompt. |
| Direct game, success | Start fresh. Only after all players consent, connect directly, exchange a game action and finish. Changing participants cannot reuse old consent. |
| Peer removal | Revoke from either side. New remote requests fail. Local play and local history remain available. |

Record game and protocol versions, host roles, browser versions, observed
state transitions and pass/fail per case. For refusal, capture event counts
and ordering without retaining addresses, credentials or raw signaling.
Any failed required observation blocks acceptance. Measure connection latency,
reconnect behavior and optional relay costs separately from correctness.
