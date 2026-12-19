# LAN Party Federation Two-Host Interoperability Pilot

> **Status** No live two-host pilot has run yet ([Kanboard #8159](https://work.beige.codes/task/8159) / #8124). The read-only evidence validator (`tools/pilot/check-evidence.mjs`) and its 67-test synthetic suite (`Test/js/pilot-evidence.test.mjs`) are implemented, while `docs/pilot-results.md` does not yet exist.

A passing synthetic test run never closes the pilot milestone. Acceptance requires a live run on a clean, committed candidate SHA across two independent HTTPS hosts (`A` and `B`) and two separate browser networks, with all central services offline, validated by `tools/pilot/check-evidence.mjs`, and summarized in `docs/pilot-results.md`.

## 1. Automated Checks & Validator CLI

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

## 2. Exact 68-Record Matrix

`tools/pilot/check-evidence.mjs` requires a JSON array containing every unique `(game, host, case)` combination exactly once — **68 records total**.

| Group | Games | Hosts | Cases | Records |
|---|---|---|---:|---:|
| Common cases | `turn-race`, `direct-race` | `A`, `B` | 14 | 56 |
| Server-backed play | `turn-race` | `A`, `B` | 1 | 2 |
| Direct WebRTC play & consent | `direct-race` | `A`, `B` | 5 | 10 |
| **Total** | **2** (`turn-race` = 30, `direct-race` = 38) | **2** (`A`, `B`) | **20 keys** | **68** |

## 3. Exact Record Schema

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
| `case` | Exact case key from Section 4 |
| `central` | Exact 4-key object with `hostedAccounts`, `planetBeige`, `kanworks`, and `directories` all equal to `0` |
| `events` | Exact ordered array of `[label, count]` pairs matching Section 4 (counts must be safe integers, never strings or booleans) |
| `result` | Exact string `pass` |

Each valid record contains `16` JSON keys (`12` top-level keys plus `4` keys in `central`) and zero colons inside allowed string values. The checker verifies that the raw JSON text contains exactly `records.length * 16` (`1088`) colons so duplicate JSON keys cannot hide a failed result or central dependency.

## 4. Required Case Keys & Ordered Event Checkpoints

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

## 5. Privacy & Reporting Rules

- **Forbidden data** Never place credentials, tokens, cookies, player names, emails, raw private saves, IP addresses, or WebRTC SDP/ICE payloads in evidence files, logs, or `docs/pilot-results.md`.
- **Live pilot prerequisite** Two-host execution requires the remaining federation domain handlers and test-only `turn-race` and `direct-race` pilot fixtures to be implemented first.
- **Sanitized report** Write `docs/pilot-results.md` only after a fresh live run passes `tools/pilot/check-evidence.mjs` for the exact candidate SHA, recording the tested SHA, game and protocol versions, browser versions, automated suite exit codes, and observed outcomes.
