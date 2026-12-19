# LAN Party Federation v1 Contract & Operator Guide

> **Status** Transport, dispatcher, schema v4 peer tables, and the peer exchange route are implemented for [Kanboard #8159](https://work.beige.codes/task/8159). Domain operation handlers and peer admin UI screens are not yet registered, so every inbound exchange request fails closed right now. No live two-host pilot has run yet — see [docs/pilot.md](pilot.md).

## 1. Local-Only Safety & Boundaries

Local Play (iframe and launch-out games), local saves (`SaveModel`), local leaderboards (`ScoreModel`, `ScoreService`), local events (`EventModel`), and user-authenticated read-only JSON-RPC (`LanPartyProcedure::METHODS`) run independently of federation.

- **Fail-closed default** Leave `LANPARTY_ORIGIN`, `LANPARTY_CLIENT_CERT`, `LANPARTY_CLIENT_KEY`, `LANPARTY_TLS_VERIFY`, and `LANPARTY_TLS_PEER` unset for local-only installs. `LanPartyPeerController::exchange` returns HTTP `403`, `PeerTransport::exchange` returns `{"error":"unavailable"}` without opening any network connection, and the shutdown outbox hook exits immediately.
- **No JSON-RPC reuse** `LanPartyProcedure::METHODS` stay local, user-authenticated, and read-only. Peer traffic never uses Kanboard JSON-RPC, browser cookies, login redirects, or browser CSRF tokens.
- **No automatic execution** Pairing never grants game installation, arbitrary URL launches, transitive trust through a third host, or automatic Verified score badges.

## 2. Endpoint, Environment Variables, and mTLS Boundary

All host-to-host federation requests target one public POST route wired in [Plugin.php](../Plugin.php) and [Controller/LanPartyPeerController.php](../Controller/LanPartyPeerController.php).

- **Route** `POST lanparty/federation/v1/exchange` (`LanPartyPeerController::exchange`, `Role::APP_PUBLIC`)
- **Method guard** Non-POST requests receive HTTP `405` with `{"error":"method"}`

### Process Environment Variables

| Variable | Read By | Requirement |
|---|---|---|
| `LANPARTY_ORIGIN` | `Plugin.php` (`PeerTransport`, `PeerDispatcher`) | This host's canonical HTTPS origin. Invalid or missing values fail closed for both inbound and outbound traffic. |
| `LANPARTY_CLIENT_CERT` | `Model/PeerTransport.php` | Filesystem path to this host's PEM client certificate (`CURLOPT_SSLCERT`) for outbound mTLS. |
| `LANPARTY_CLIENT_KEY` | `Model/PeerTransport.php` | Filesystem path to this host's PEM client private key (`CURLOPT_SSLKEY`) for outbound mTLS. |

### Trusted TLS Terminator Server Variables

LAN Party does not terminate TLS in PHP. A reverse proxy / TLS terminator in front of Kanboard must verify the peer client certificate and pass two non-HTTP server / FastCGI variables to PHP.

| Server Variable | Required Value | Security Rule |
|---|---|---|
| `LANPARTY_TLS_VERIFY` | `SUCCESS` | Any missing or other value fails closed with HTTP `403`. |
| `LANPARTY_TLS_PEER` | Exact canonical HTTPS origin | Must be mapped by the trusted terminator **only** from the verified client certificate. Never derive or copy it from HTTP request headers (`HTTP_*`, `X-*`, or any client-supplied value). |

Keep PHP-FPM / the Kanboard upstream unreachable from external networks so remote callers cannot inject server variables directly.

## 3. Canonical Origins & Outbound Client Rules

`PeerTransport::validOrigin` in [Model/PeerTransport.php](../Model/PeerTransport.php) enforces strict HTTPS origin canonicalization for both `LANPARTY_ORIGIN` and peer origins.

- Length at most `255` bytes
- Lowercase hostname valid under `FILTER_VALIDATE_DOMAIN` with `FILTER_FLAG_HOSTNAME` and no trailing dot
- Scheme `https://` with optional non-default port (`443` and `0` rejected)
- Exact match against `https://<host>` or `https://<host>:<port>` with no userinfo, path, query string, or fragment

When delivering an outbox row, `PeerTransport::exchange` posts JSON to `<peer>/lanparty/federation/v1/exchange` with `Content-Type: application/json`, integer `version` `1`, a 48-character lowercase hex `nonce` (`bin2hex(random_bytes(24))`), and `expires_at` set to `time() + 60`. Outbound cURL enforces `CURLOPT_FOLLOWLOCATION` disabled, `2` second connect timeout, `5` second total timeout, strict peer and host TLS verification (`CURLOPT_SSL_VERIFYPEER=true`, `CURLOPT_SSL_VERIFYHOST=2`), client cert/key authentication, and a `524288` byte cap on both request and response bodies. A call returns the decoded reply array only on HTTP `200` with JSON `ok === true`, mapping `400` to `bad_request`, `413` to `too_large`, `409` to `conflict`, and other failures to `unavailable`.

## 4. Wire Envelope v1 & Dispatch Rules

`PeerDispatcher::receive` in [Model/PeerDispatcher.php](../Model/PeerDispatcher.php) caps request bodies at `PeerDispatcher::MAX_BYTES` (`524288` bytes / 512 KiB) and requires a UTF-8 JSON object with **exactly 9 top-level keys**.

| Field | Type | Validation Rule |
|---|---|---|
| `version` | integer | Strictly integer `1` (strings and other versions fail with `bad_request`). |
| `sender` | string | Canonical HTTPS origin matching verified `LANPARTY_TLS_PEER`. |
| `recipient` | string | Canonical HTTPS origin matching `LANPARTY_ORIGIN`. |
| `generation` | string | Opaque string, `1`–`64` chars matching `[a-zA-Z0-9_.-]`. Must match stored `lanparty_peers.generation`. |
| `operation` | string | `1`–`64` chars matching `[a-zA-Z0-9_.-]`. Must be registered on `PeerDispatcher`. |
| `operation_id` | string | Caller-chosen idempotency key, `1`–`64` chars matching `[a-zA-Z0-9_.-]`. |
| `nonce` | string | Single-use replay token, `1`–`64` chars matching `[a-zA-Z0-9_.-]`. |
| `expires_at` | integer | Unix timestamp in seconds, strictly greater than current time and at most `now + 120` (within `120` seconds). |
| `payload` | object | JSON object decoded as a PHP array and passed to the registered operation's authorize and apply callbacks. |

### HTTP Status Mapping

`LanPartyPeerController::exchange` maps dispatcher results to HTTP responses.

| HTTP Status | Error Key | Condition |
|---|---|---|
| `200` | none | Operation succeeded or matching idempotent receipt returned after live authorization |
| `400` | `bad_request` | Invalid JSON, key count not `9`, non-integer `version` or `expires_at`, non-object `payload`, or invalid token format |
| `403` | `forbidden` | Missing or invalid `LANPARTY_TLS_VERIFY` / `LANPARTY_TLS_PEER`, invalid or mismatched origins, expired or `> 120s` `expires_at`, unregistered operation, unknown/revoked/unapproved peer, generation mismatch, or handler authorization denial |
| `405` | `method` | HTTP verb other than `POST` |
| `409` | `replay` or `conflict` | Reused `(peer, generation, nonce)` or reused `(peer, generation, operation_id)` with a different `[operation, payload]` SHA-256 hash |
| `413` | `too_large` | Request body exceeds `524288` bytes |
| `503` | `unavailable` | Unhandled exception during dispatch |

## 5. Transactions, Replay Protection, Receipts, and Outbox

Schema v4 ([Schema/Federation.php](../Schema/Federation.php)) creates five peer tables (`lanparty_peers`, `lanparty_peer_games`, `lanparty_nonces`, `lanparty_receipts`, `lanparty_outbox`).

- **Single-transaction dispatch** `PeerDispatcher::receive` wraps peer lookup, authorization, nonce recording, receipt lookup, handler mutation, and receipt storage in `PeerStore::transaction` with `PeerStore::lockPeer` row locking.
- **Pending and revoked peers** Unapproved peers may only call `peer.approve` or `peer.revoke`. Revoked peers are denied on all inbound operations except `peer.revoke`.
- **Replay and idempotency** Expired nonces for the peer are pruned, every accepted `(peer, generation, nonce)` is stored, and retries must send a fresh `nonce` with the same `operation_id` and identical `[operation, payload]` SHA-256 hash (`JSON_PRESERVE_ZERO_FRACTION`). Live authorization always runs before returning a stored receipt. Conflicting payloads return `conflict` (`409`) without changing state.
- **Bounded outbox** `PeerOutbox::drain` claims due rows (`due_at >= 0` and `due_at <= now`) in batches of `1`–`10` (default `2`), advances `due_at` by `60` seconds before sending, drops rows for missing peers, stale generations, or revoked peers (except terminal `peer.revoke`), defers unapproved peer rows other than `peer.approve` / `peer.revoke`, deletes rows on `ok === true`, and halts permanent failures (`conflict`, `bad_request`, `too_large`) by setting `due_at` to `-1`. When `LANPARTY_ORIGIN` is configured, `Plugin.php` runs `PeerOutbox::onActivity` (limit `1`) on authenticated `LauncherController` shutdown after `fastcgi_finish_request` if available.

## 6. Current Scope & Operator Hygiene

- **Not yet wired** `Plugin.php` constructs `PeerDispatcher` with no registered operation handlers yet. Pairing UI, discovery, identity linking, save sync, shared boards, friends/presence/invites, and room admission handlers are follow-up work.
- **Privacy hygiene** Never log client private keys, session or reservation tokens, raw private saves, player IP addresses, or WebRTC SDP/ICE payloads.
- **Direct WebRTC consent** Any future direct peer-to-peer WebRTC game must disclose IP exposure and obtain unanimous consent for the current room roster before creating `RTCPeerConnection` instances, gathering ICE candidates, negotiating, or sending signaling messages.
