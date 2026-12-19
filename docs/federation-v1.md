# LAN Party Federation v1 Contract & Operator Guide

> **Status** Transport, dispatcher, schema v4 peer tables, and the peer exchange route are implemented for [Kanboard #8159](https://work.beige.codes/task/8159). Domain operation handlers (including Task 3 pairing/discovery below) and peer admin UI screens are not yet registered, so every inbound exchange request fails closed right now. No live two-host pilot has run yet — see [docs/pilot.md](pilot.md).

## 1. Local-Only Safety & Boundaries

Local Play (iframe and launch-out games), local saves (`SaveModel`), local leaderboards (`ScoreModel`, `ScoreService`), local events (`EventModel`), and user-authenticated read-only JSON-RPC (`LanPartyProcedure::METHODS`) run independently of federation.

- **Fail-closed default** Leave `LANPARTY_ORIGIN`, `LANPARTY_CLIENT_CERT`, `LANPARTY_CLIENT_KEY`, `LANPARTY_TLS_VERIFY`, and `LANPARTY_TLS_PEER` unset for local-only installs. `LanPartyPeerController::exchange` returns HTTP `403`, `PeerTransport::exchange` returns `{"error":"unavailable"}` without opening any network connection, and the shutdown outbox hook exits immediately.
- **No JSON-RPC reuse** `LanPartyProcedure::METHODS` stay local, user-authenticated, and read-only. Peer traffic never uses Kanboard JSON-RPC, browser cookies, login redirects, or browser CSRF tokens.
- **No automatic execution** Pairing never grants game installation, arbitrary URL launches, transitive trust through a third host, or automatic Verified score badges.

## 2. Endpoint, URL Rewriting, Environment Variables, and mTLS Boundary

All host-to-host federation requests target one public POST route wired in [Plugin.php](../Plugin.php) and [Controller/LanPartyPeerController.php](../Controller/LanPartyPeerController.php).

- **Route** `POST /lanparty/federation/v1/exchange` (registered as `lanparty/federation/v1/exchange` -> `LanPartyPeerController::exchange`, `Role::APP_PUBLIC`)
- **Method guard** Non-POST requests receive HTTP `405` with `{"error":"method"}`
- **Early size check** `LanPartyPeerController::exchange` rejects declared `CONTENT_LENGTH > 524288` with HTTP `413` (`{"error":"too_large"}`) before reading `php://input`, and bounds the stream read to `PeerDispatcher::MAX_BYTES + 1` bytes.

### Kanboard URL Rewriting & Root Routing Requirement

Operators enabling federation **must**:

1. Set `define('ENABLE_URL_REWRITE', true);` in Kanboard's `config.php`.
2. Route `POST /lanparty/federation/v1/exchange` at the **root** of the host's canonical HTTPS origin through Kanboard's front controller (`index.php`). Because `PeerTransport::validOrigin` rejects origins containing path prefixes and `PeerTransport::exchange` posts directly to `<peer>/lanparty/federation/v1/exchange`, a federated host cannot expose this endpoint only under a subpath or query-string controller URL.

**What to expect with `ENABLE_URL_REWRITE` off**
When `ENABLE_URL_REWRITE` is `false`, Kanboard ignores custom routes added via `$this->route->addRoute(...)` and falls back to its default authenticated route, responding to `POST /lanparty/federation/v1/exchange` with **HTTP `302` redirecting to the Kanboard login page** instead of invoking `LanPartyPeerController::exchange`. Because `PeerTransport::exchange` disables redirects (`CURLOPT_FOLLOWLOCATION = false`) and maps any non-`200` status outside `400`/`409`/`413` to `unavailable`, remote peers fail with `{"error":"unavailable"}` and retry until routing is fixed. If the web server does not forward `/lanparty/federation/v1/exchange` to `index.php`, it returns `404`, which also maps to `unavailable`.

### Process Environment Variables

| Variable | Read By | Requirement |
|---|---|---|
| `LANPARTY_ORIGIN` | `Plugin.php` (`PeerTransport`, `PeerDispatcher`) | This host's canonical HTTPS origin. Invalid or missing values fail closed for both inbound and outbound traffic. |
| `LANPARTY_CLIENT_CERT` | `Model/PeerTransport.php` | Filesystem path to this host's PEM client certificate (`CURLOPT_SSLCERT`) for outbound mTLS. |
| `LANPARTY_CLIENT_KEY` | `Model/PeerTransport.php` | Filesystem path to this host's PEM client private key (`CURLOPT_SSLKEY`) for outbound mTLS. |

### Trusted TLS Terminator Binding

LAN Party does not terminate TLS in PHP. A reverse proxy / TLS terminator in front of Kanboard must require and verify the peer's client certificate on `/lanparty/federation/v1/exchange`, bind that verified certificate to the peer's exact canonical HTTPS origin, and pass two non-HTTP server / FastCGI variables to PHP.

| Server Variable | Required Value | Security Rule |
|---|---|---|
| `LANPARTY_TLS_VERIFY` | `SUCCESS` | Set by the terminator only after client certificate verification succeeds. Any missing or other value fails closed with HTTP `403`. |
| `LANPARTY_TLS_PEER` | Exact canonical HTTPS origin | Must be mapped by the trusted terminator **only** from the verified client certificate (for example, an explicit fingerprint or CA+subject mapping table). Never derive or copy it from HTTP request headers (`HTTP_*`, `X-*`, or any client-supplied value). |

`LanPartyPeerController::exchange` reads non-HTTP server parameters (`LANPARTY_TLS_PEER`, `LANPARTY_TLS_VERIFY`), not `HTTP_LANPARTY_TLS_*` headers. Strip any client-supplied `LANPARTY_TLS_*` headers at the proxy and keep PHP-FPM / the Kanboard upstream unreachable from external networks so remote callers cannot inject server variables directly.

## 3. Certificate Custody, Exchange, Rotation, and Revocation

### Private Key Custody

- Generate a dedicated client keypair per canonical Kanboard origin; never reuse web server keys or share one private key across hosts.
- Store `LANPARTY_CLIENT_KEY` outside the webroot, outside Git, and outside Kanboard's database or plugin directory, owned by the PHP runtime user with mode `0600` (readable only by the PHP/Kanboard service).
- Keep key backups only in encrypted operator secret storage. Never transmit private keys over chat, email, or peer channels, and never log private key material.

### Certificate Exchange

1. Operators exchange canonical HTTPS origins, public client certificates (PEM), and SHA-256 certificate fingerprints (for example `openssl x509 -in client.pem -noout -fingerprint -sha256`) out of band.
2. Each operator independently verifies the received PEM certificate matches the out-of-band SHA-256 fingerprint before trusting it.
3. Each operator adds the peer's verified certificate to its TLS terminator trust store and binds **only that certificate** to the peer's exact canonical HTTPS origin in `LANPARTY_TLS_PEER` (with `LANPARTY_TLS_VERIFY=SUCCESS` on verification success).
4. Each operator sets `LANPARTY_ORIGIN`, `LANPARTY_CLIENT_CERT`, and `LANPARTY_CLIENT_KEY` in the PHP environment, reloads both the TLS terminator and PHP workers, and verifies that requests without a trusted client certificate fail at the TLS terminator or return HTTP `403`.

### Certificate Rotation, Validation, and Rollback

Rotate client certificates with a dual-accept window so paired hosts stay connected without re-pairing:

1. **Generate & exchange** Create a new private key and certificate on the rotating host while leaving the current cert/key files intact on disk (`0600`). Share the new public certificate and SHA-256 fingerprint out of band with each paired peer.
2. **Peer dual-trust window** Each peer verifies the new fingerprint, adds the new certificate to its TLS terminator mapped to the **same** canonical `LANPARTY_TLS_PEER` origin **alongside** the existing certificate, tests the terminator config, and reloads without removing the old certificate yet.
3. **Cutover** On the rotating host, point `LANPARTY_CLIENT_CERT` and `LANPARTY_CLIENT_KEY` to the new files and reload PHP-FPM / app workers. Keep the previous cert/key staged on disk until validation passes.
4. **Validation** Confirm the rotating host can complete an authenticated mTLS `POST https://<peer>/lanparty/federation/v1/exchange` (checking terminator logs for `LANPARTY_TLS_VERIFY=SUCCESS` and the expected `LANPARTY_TLS_PEER`, and confirming PHP returns an application JSON response rather than a TLS error, `302` login redirect, or `404`), and verify queued outbox deliveries succeed without `403` or `unavailable` failures.
5. **Rollback** If validation fails (TLS handshake error, wrong `LANPARTY_TLS_PEER`, or `403`), immediately revert `LANPARTY_CLIENT_CERT` and `LANPARTY_CLIENT_KEY` to the staged previous paths and reload PHP-FPM. Because peers still accept the previous certificate during the dual-trust window, traffic resumes without changing the pairing generation.
6. **Cleanup** Only after every paired peer confirms live traffic on the new certificate, remove the old certificate from each peer's terminator mapping, reload, and securely delete the retired private key on the rotating host.

### Certificate & Peer Revocation, Validation, and Rollback

- **Application and transport layers** Revoking a peer in LanParty (`lanparty_peers.revoked = 1`) immediately blocks ordinary inbound and outbound traffic while still permitting a terminal `peer.revoke` outbox delivery. To complete revocation at the transport layer — or immediately on suspected private-key compromise — remove the peer's client certificate from the TLS terminator trust store / origin mapping (or revoke it via the terminator's CRL/deny list) and reload.
- **Compromised own key** If a host's own `LANPARTY_CLIENT_KEY` is suspected compromised, notify paired peers out of band immediately so they remove the compromised certificate from their terminators before issuing and exchanging a freshly generated keypair.
- **Validation** Verify that presenting the revoked certificate is rejected at the TLS terminator (handshake failure) or with HTTP `403`, and confirm local Play and local score/save history continue working normally.
- **Rollback** Revocation is intentionally not silently reversible. Recovering from an accidental revocation or key compromise requires out-of-band certificate verification (with a new keypair if compromised), restoring terminator trust, and completing a **fresh pairing generation** approved by both operators.

## 4. Canonical Origins & Outbound Client Rules

`PeerTransport::validOrigin` in [Model/PeerTransport.php](../Model/PeerTransport.php) enforces strict HTTPS origin canonicalization for both `LANPARTY_ORIGIN` and peer origins.

- Length at most `255` bytes
- Lowercase hostname valid under `FILTER_VALIDATE_DOMAIN` with `FILTER_FLAG_HOSTNAME` and no trailing dot
- Scheme `https://` with optional non-default port (`443` and `0` rejected)
- Exact match against `https://<host>` or `https://<host>:<port>` with no userinfo, path, query string, or fragment

When delivering an outbox row or direct request, `PeerTransport::exchange` posts JSON to `<peer>/lanparty/federation/v1/exchange` with `Content-Type: application/json`, integer `version` `1`, a 48-character lowercase hex `nonce` (`bin2hex(random_bytes(24))`), and `expires_at` set to `time() + 60`. Outbound cURL enforces `CURLOPT_FOLLOWLOCATION` disabled, `2` second connect timeout, `5` second total timeout, strict peer and host TLS verification (`CURLOPT_SSL_VERIFYPEER=true`, `CURLOPT_SSL_VERIFYHOST=2`), client cert/key authentication, and a `524288` byte cap on both request and response bodies. A call returns the decoded reply array only on HTTP `200` with JSON `ok === true`, mapping `400` to `bad_request`, `413` to `too_large`, `409` to `conflict`, and other failures (including `302` login redirects, `403`, `404`, `503`, timeouts, or TLS errors) to `unavailable`.

## 5. Wire Envelope v1 & Dispatch Rules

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
| `413` | `too_large` | Declared `CONTENT_LENGTH` or request body exceeds `524288` bytes |
| `503` | `unavailable` | Unhandled exception thrown during dispatch (rolls back the transaction so the sender can retry) |

## 6. Transactions, Handler Contract, Replay Protection, Receipts, and Outbox

Schema v4 ([Schema/Federation.php](../Schema/Federation.php)) creates five peer tables (`lanparty_peers`, `lanparty_peer_games`, `lanparty_nonces`, `lanparty_receipts`, `lanparty_outbox`).

- **Single-transaction dispatch** `PeerDispatcher::receive` wraps peer lookup, authorization, nonce recording, receipt lookup, handler mutation, and receipt storage in one `PeerStore::transaction` call ([Model/PeerStore.php](../Model/PeerStore.php)) with `PeerStore::lockPeer` row locking.
- **Incoming `apply` handler contract** Registered `apply` handlers run inside the dispatcher-owned transaction and **must join it using `PeerStore::query` only**. Handlers must never open a nested `PeerStore::transaction` / `beginTransaction()` / `commit()` / `rollBack()` or write through a separate database connection.
- **Temporary failures throw to roll back** If an incoming `apply` handler encounters a temporary failure (such as a lock conflict or transient storage error), it must **throw an exception** so `PeerStore::transaction` rolls back the handler's writes, the nonce insert, and the receipt write, and `LanPartyPeerController::exchange` responds with HTTP `503` (`{"error":"unavailable"}`) for safe retry. Returning an array from `apply` commits the nonce and permanently persists that return value in `lanparty_receipts` for `(peer, generation, operation_id)`.
- **Pending and revoked peers** Unapproved peers may only call `peer.approve` or `peer.revoke`. Revoked peers are denied on all inbound operations except `peer.revoke`.
- **Replay and idempotency** Expired nonces for the peer are pruned, every accepted `(peer, generation, nonce)` is stored, and retries must send a fresh `nonce` with the same `operation_id` and identical `[operation, payload]` SHA-256 hash (`JSON_PRESERVE_ZERO_FRACTION`). Live authorization always runs before returning a stored receipt. Conflicting payloads return `conflict` (`409`) without changing state.
- **Bounded outbox** `PeerOutbox::drain` ([Model/PeerOutbox.php](../Model/PeerOutbox.php)) claims due rows (`due_at >= 0` and `due_at <= now`) in batches of `1`–`10` (default `2`), advances `due_at` by `60` seconds before sending, drops rows for missing peers, stale generations, or revoked peers (except terminal `peer.revoke`), defers unapproved peer rows other than `peer.approve` / `peer.revoke`, deletes rows on `ok === true`, and halts permanent failures (`conflict`, `bad_request`, `too_large`) by setting `due_at` to `-1`. When `LANPARTY_ORIGIN` is configured, `Plugin.php` runs `PeerOutbox::onActivity` (limit `1`) on authenticated `LauncherController` shutdown after `fastcgi_finish_request` if available.

## 7. Planned Cold Start & Pairing Lifecycle (Task 3)

> **Planned** The admin pairing flow and `peer.approve`, `peer.revoke`, and `games.list` handlers are planned for Task 3 and are not yet registered in `Plugin.php`.

Cold start requires no central directory, hosted account service, Planet Beige, or Kanworks. Hosts `A` and `B` begin with empty peer state:

1. **Out-of-band certificate verification** Operators `A` and `B` exchange canonical HTTPS origins and public client certificates out of band, verify SHA-256 fingerprints, and configure their TLS terminators (Section 3).
2. **Initiation on Host `A`** In the CSRF-protected admin UI, operator `A` enters `B`'s canonical HTTPS origin and submits explicit confirmation that `B`'s certificate was verified out of band. `A` enrolls `B` in a pending state with a freshly generated `generation`, queues `peer.approve` in `A`'s authenticated outbox, and generates an expiring invitation JSON object:
   ```json
   {
     "origin": "https://a.example",
     "recipient": "https://b.example",
     "generation": "<generation>",
     "expires_at": 1735689600
   }
   ```
3. **Verification & acceptance on Host `B`** Operator `A` sends that exact invitation JSON to operator `B` out of band. Operator `B` verifies that `origin` matches `A`'s verified origin, `recipient` matches `B`'s own `LANPARTY_ORIGIN`, and `expires_at` has not passed, then pastes that exact invitation JSON into `B`'s admin UI before expiry. `B` enrolls `A` with the matching `generation` and queues `peer.approve` in `B`'s authenticated outbox. Expired, malformed, or recipient-mismatched invitations are rejected.
4. **Mutual `peer.approve` via authenticated outbox** Both `A` and `B` must deliver `peer.approve` through their authenticated outboxes (`lanparty_outbox` -> `POST /lanparty/federation/v1/exchange`, drained on activity or via the admin retry action). One-sided approval never exposes games or player data; ordinary operations stay deferred until both sides have approved.
5. **Direct `games.list` discovery** After mutual approval, game discovery uses `games.list` as a **direct** authenticated `PeerTransport::exchange` request/response (not queued through the outbox). Each host advertises only opted-in mappings (`game_id` publisher HTTPS ID and supported `protocols`) backed by enabled local `GameRegistry` entries, keeping disabled and private games hidden. Compatibility requires an exact publisher HTTPS `game_id` match and a common protocol version (never local slug matching or peer-supplied launch URLs); mismatches disable only the affected network action while keeping local Play intact.
6. **Revocation & fresh generation** Either operator may revoke the peer at any time. Revocation sets `revoked = 1`, immediately stops remote exchanges and grants, **purges local peer game mappings** (`lanparty_peer_games`) for that peer, drops non-terminal queued outbox items, and queues a terminal `peer.revoke` notification while leaving local Play and local history unaffected. Re-pairing later cannot reuse the revoked generation and requires a **fresh `generation`** with new mutual approval from both operators.

## 8. Current Scope & Operator Hygiene

- **Not yet wired** `Plugin.php` constructs `PeerDispatcher` with no registered operation handlers yet. Task 3 pairing UI and `peer.approve` / `peer.revoke` / `games.list`, followed by identity linking, save sync, shared boards, friends/presence/invites, and room admission handlers, are follow-up work.
- **Privacy hygiene** Never log client private keys, session or reservation tokens, raw private saves, player IP addresses, or WebRTC SDP/ICE payloads.
- **Direct WebRTC consent** Any future direct peer-to-peer WebRTC game must disclose IP exposure and obtain unanimous consent for the current room roster before creating `RTCPeerConnection` instances, gathering ICE candidates, negotiating, or sending signaling messages.
