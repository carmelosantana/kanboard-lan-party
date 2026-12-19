# LAN Party Federation Live Pilot Results

Sanitized live report for [Kanboard #8159](https://work.beige.codes/task/8159), following the protocol and privacy rules in [docs/pilot.md](pilot.md) and [docs/federation-v1.md](federation-v1.md).

## Run Summary

| Item | Value |
|---|---|
| Run date | `2026-12-19` UTC |
| Candidate SHA | `2b1f6aae93f07d0637dabf0f819d5c42bd8cd974` (clean archived checkout) |
| External observer | Commit `8ee6c84`, injected before page scripts at an isolated test proxy |
| Hosts | Two independent HTTPS Kanboard `v1.2.58` hosts (`A` and `B`) with distinct SQLite stores |
| Transport and approvals | Dedicated mutual TLS over Tailscale, operator approvals via live PHP services |
| Central services | Zero hosted directory, hosted account, Planet Beige, or Kanworks dependency |
| Browser clients | Two Chrome/Chromium `152` clients on separate networks including a hotspot, Tailscale kept on |
| Network separation | All 12 visitor IPv4 egress comparisons distinct across `15:53:33–15:56:32 UTC`, local baseline stable |
| Player driver | Automated synthetic test players driving the actual game pages |
| ICE configuration | Private operator STUN configured, zero TURN relay |
| Pilot games | `turn-race` `1.0.0` (protocol `1`) and `direct-race` `1.0.0` (protocol `1`) |
| Evidence validation | `PASS 68 cases` (exit `0`), 15 `turn-race` and 19 `direct-race` cases per host |

An earlier attempt lost network separation. This report uses only observations from the fresh run.

## Evidence Validation

```sh
node tools/pilot/check-evidence.mjs "$PILOT_EVIDENCE" 2b1f6aae93f07d0637dabf0f819d5c42bd8cd974
```

The operator assembled the records from browser counters, live service responses and database checks. Host-wide observations such as pairing and revocation applied to both games. The validator checked the structure and ordered counts of those records. It returned `PASS 68 cases` with exit code `0`. Separate incomplete inputs exited `1` as designed.

## Observed Outcomes

### Common Cases

- All 14 common cases defined in [docs/pilot.md](pilot.md) passed on both games and both hosts, including `revoke-a` and `revoke-b`.
- Host service checks ran through live PHP services and mTLS. Not every control was exercised through the UI.
- One Turn Race presence check initially returned no activity before the player selected Appear Offline. On retry, both hosts showed the activity before the change and hid it immediately afterward. The cause of the first missing view remains unknown.
- Both shared boards showed one linked player across two origins with `900` (`Verified`) and `1000` (`Server-reported`), zero retry rows, zero browser exports, and zero wrong-ruleset badges.

### Server-Backed Play (`turn-race`)

- Matches finished in 10 turns on host `A` and 9 turns on host `B`.
- Browser WebRTC stayed disabled with zero peer connections, candidate gatherings, negotiations, or signaling sends.

### Direct WebRTC Play and Consent (`direct-race`)

- Direct matches completed 10/10 jointly acknowledged backend turns on host `A` and 9/9 jointly acknowledged backend turns on host `B`, with zero peer-only exports.
- Before both players consented, every WebRTC counter stayed at zero. After both consented, each client created one peer connection, gathered candidates once, negotiated once and sent one signaling message.
- Refusal, withdrawal and timeout each released the seat with zero WebRTC activity. Replacing a guest in the same room cleared both approvals and prompted both players again. Neither client started a connection.

## Candidate Test Suites

All automated and real-database suites ran against candidate `2b1f6aae93f07d0637dabf0f819d5c42bd8cd974` and exited `0`.

| Command | Result | Exit |
|---|---|---:|
| `../testing/run-plugin-tests.sh <archive>/LanParty` | 510 tests, 4103 assertions, 13 PHPUnit deprecations | `0` |
| `node --test "Test/js/*.test.mjs"` | 566 passed | `0` |
| `../testing/run-realdb-tests.sh LanParty mariadb 2b1f6aae93f07d0637dabf0f819d5c42bd8cd974` | 510 tests, 3386 assertions, 79 skipped, 13 PHPUnit deprecations | `0` |
| `../testing/run-realdb-tests.sh LanParty postgres 2b1f6aae93f07d0637dabf0f819d5c42bd8cd974` | 510 tests, 3384 assertions, 79 skipped, 13 PHPUnit deprecations | `0` |

## Limitations

- **No TURN relay** No TURN server was configured or tested. Relay-only mode (`LANPARTY_PILOT_POLICY=relay-only`) remains unimplemented and fails closed.
- **No public internet NAT traversal or public readiness claim** The run used private operator STUN with Tailscale kept on across both clients. Public internet NAT traversal outside the mesh and public deployment readiness remain unproven.
- **UI and driver coverage** Automated synthetic test players drove the game pages, and host service checks ran through live PHP services and mTLS. Not every admin or player control was exercised manually through the browser UI.
- **Browser family coverage** This run tested Chrome/Chromium `152` clients only. Other browser families were not exercised.
- **Owner-only match publishing** `PilotMatch::publish` records local score and pilot save entries for the room owner (`seat 0`) only.
