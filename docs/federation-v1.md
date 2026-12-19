# LAN Party Federation v1 Contract & Operator Guide

> **Status** Transport, dispatcher, schema v4 peer tables, the peer exchange route, and Task 3 peer pairing, revocation, game mapping, and live discovery (`peer.approve`, `peer.revoke`, `games.list`, and the admin peers UI under Settings) are implemented and wired in [Plugin.php](../Plugin.php) for [Kanboard #8159](https://work.beige.codes/task/8159). All other domain operations remain unregistered and fail closed. No live two-host pilot has run yet — see [docs/pilot.md](pilot.md).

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
| `LANPARTY_ORIGIN` | `Plugin.php` (`PeerTransport`, `PeerDispatcher`, `PeerDirectory`) | This host's canonical HTTPS origin. Invalid or missing values fail closed for both inbound and outbound traffic. |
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
| `payload` | object | JSON object decoded as a PHP array and passed to the registered operation's authorize (`($identity, $payload, $now)`) and apply/read (`($identity, $payload)`) callbacks. |

### HTTP Status Mapping

`LanPartyPeerController::exchange` maps dispatcher results to HTTP responses.

| HTTP Status | Error Key | Condition |
|---|---|---|
| `200` | none | Operation succeeded, read-only handler returned live data, or matching idempotent receipt returned after live authorization |
| `400` | `bad_request` | Invalid JSON, key count not `9`, non-integer `version` or `expires_at`, non-object `payload`, invalid token format, or any other handler-returned `error` key not mapped to `403`/`409`/`413` |
| `403` | `forbidden` | Missing or invalid `LANPARTY_TLS_VERIFY` / `LANPARTY_TLS_PEER`, invalid or mismatched origins, expired or `> 120s` `expires_at`, unregistered operation, unknown/revoked/unapproved peer, generation mismatch, expired pairing deadline, or handler authorization denial |
| `405` | `method` | HTTP verb other than `POST` |
| `409` | `replay` or `conflict` | Reused `(peer, generation, nonce)` or reused `(peer, generation, operation_id)` with a different `[operation, payload]` SHA-256 hash |
| `413` | `too_large` | Declared `CONTENT_LENGTH` or request body exceeds `524288` bytes |
| `503` | `unavailable` | Unhandled exception thrown during dispatch (rolls back the transaction so the sender can retry) |

## 6. Transactions, Handler Contract, Replay Protection, Receipts, and Outbox

Schema v4 ([Schema/Federation.php](../Schema/Federation.php)) creates six peer tables (`lanparty_peers`, `lanparty_pairings`, `lanparty_peer_games`, `lanparty_nonces`, `lanparty_receipts`, `lanparty_outbox`), where `lanparty_pairings` records pairing generation history and expiry deadlines per `(peer, generation)`.

- **Single-transaction dispatch** `PeerDispatcher::receive` wraps peer lookup, live authorization (`$authorize($identity, $payload, $now)`), nonce pruning/recording, and handler execution (plus receipt lookup and storage for mutating operations) in one `PeerStore::transaction` call ([Model/PeerStore.php](../Model/PeerStore.php)) with `PeerStore::lockPeer` row locking.
- **Mutating (`register`) vs read-only (`registerRead`) handlers** Mutating operations registered with `PeerDispatcher::register` use `lanparty_receipts` for idempotency and run inside a savepoint. Read-only operations registered with `PeerDispatcher::registerRead` (such as `games.list`) still enforce peer state checks, live authorization, and single-use `lanparty_nonces`, then invoke the read handler directly and **bypass `lanparty_receipts`**, so live state is always re-read and response bodies are never stored in receipts.
- **Incoming handler contract** Registered handlers run inside the dispatcher-owned transaction and **must join it using `PeerStore::query` only**. Handlers must never open a nested `PeerStore::transaction` / `beginTransaction()` / `commit()` / `rollBack()` or write through a separate database connection.
- **Rollback of handler errors** Before invoking a mutating `apply` handler, `PeerDispatcher::receive` creates `SAVEPOINT lanparty_apply`:
  - If `apply` returns an array containing an `error` key, the dispatcher executes `ROLLBACK TO SAVEPOINT lanparty_apply` and returns that error **without writing to `lanparty_receipts`**. The outer transaction still commits the consumed nonce, rolling back any partial handler writes while avoiding a frozen error receipt so the sender can retry with the same `operation_id` and a fresh `nonce`.
  - If a handler throws an exception (for example on a lock conflict or transient storage failure), `PeerStore::transaction` rolls back the entire transaction — handler writes, nonce insert, and receipt write — and `LanPartyPeerController::exchange` responds with HTTP `503` (`{"error":"unavailable"}`) for safe retry.
  - Only an array return without an `error` key releases `SAVEPOINT lanparty_apply` and permanently persists the return value in `lanparty_receipts` for `(peer, generation, operation_id)`.
- **Pending and revoked peers** Unapproved peers may only call `peer.approve` or `peer.revoke`. Revoked peers are denied on all inbound operations except `peer.revoke`.
- **Replay and idempotency** Expired nonces for the peer are pruned, every accepted `(peer, generation, nonce)` is stored, and retries of mutating operations must send a fresh `nonce` with the same `operation_id` and identical `[operation, payload]` SHA-256 hash (`JSON_PRESERVE_ZERO_FRACTION`). Live authorization always runs before returning a stored receipt. Conflicting payloads return `conflict` (`409`) without changing state. Read-only handlers registered with `registerRead` still require fresh nonces but skip receipt lookup and storage.
- **Bounded outbox & retry limits** `PeerOutbox::drain` ([Model/PeerOutbox.php](../Model/PeerOutbox.php)) selects due rows (`due_at >= 0` and `due_at <= now`, ordered by `due_at, operation_id`) in a batch clamped to `1`–`10` rows (default `2`) and claims each row by advancing `due_at` to `now + 60` (a `60`-second retry lease/cooldown) before sending. It deletes obsolete rows (missing peer, stale generation, or revoked peer for any operation other than terminal `peer.revoke`), leaves rows for unapproved peers other than `peer.approve` / `peer.revoke` deferred for `60` seconds, deletes rows on `ok === true`, and halts permanent failures (`conflict`, `bad_request`, `too_large`) by setting `due_at = -1`. Transient failures (such as `unavailable` or `forbidden`) have no fixed max-attempt counter: they remain queued and become eligible again after their `60`-second lease until they succeed, become obsolete, or halt on a permanent error. Halted rows (`due_at < 0`) are never retried by `drain` and are counted separately in the admin UI.
  - **Activity trigger** When `LANPARTY_ORIGIN` is configured, `Plugin.php` runs `PeerOutbox::onActivity` on authenticated `LauncherController` shutdown (after `fastcgi_finish_request` if available), draining at most **`1` due row** per request.
  - **Admin retry trigger** Submitting **Retry pending deliveries** (`command=retry`) in [Controller/LanPartyPeersController.php](../Controller/LanPartyPeersController.php) calls `PeerOutbox::drain` with its default limit of at most **`2` due rows** per click.

## 7. Cold Start, Pairing Lifecycle, and Admin Flow (Task 3)

Task 3 peer pairing, revocation, game mapping, and live discovery are implemented in [Model/PeerDirectory.php](../Model/PeerDirectory.php), registered on `PeerDispatcher` in [Plugin.php](../Plugin.php), and exposed to Kanboard administrators (`Role::APP_ADMIN`) under **Settings -> Federated peers** via [Controller/LanPartyPeersController.php](../Controller/LanPartyPeersController.php), [Template/config/sidebar.php](../Template/config/sidebar.php), and [Template/config/peers.php](../Template/config/peers.php) (`GET /lanparty/peers` and CSRF-protected `POST /lanparty/peers/update`).

Cold start requires no central directory, hosted account service, Planet Beige, or Kanworks. Hosts `A` and `B` begin with empty peer state:

1. **Out-of-band certificate verification** Operators `A` and `B` exchange canonical HTTPS origins and public client certificates out of band, verify SHA-256 fingerprints, and configure their TLS terminators (Section 3).
2. **Initiation on Host `A`** In **Settings -> Federated peers**, operator `A` enters `B`'s canonical HTTPS origin (`origin`), leaves **Pairing invitation** blank, checks the required confirmation checkbox (`verified=1`) confirming `B`'s client certificate fingerprint was verified out of band and configured at the TLS terminator, and clicks **Approve peer** (`command=approve`). `PeerDirectory::approve` validates both origins (rejecting self-pairing or an already non-revoked peer), generates a 48-character lowercase hex `generation` (`bin2hex(random_bytes(24))`) with a **`900`-second (15-minute) deadline** (`expires_at = now + 900`), verifies `(peer, generation)` is not already in `lanparty_pairings` (replacing any previously revoked `lanparty_peers` row on re-pair), records `(peer, generation, expires_at)` in `lanparty_pairings`, enrolls `B` in `lanparty_peers` as pending (`approved = 0, revoked = 0`), queues `peer.approve` (payload `{}`) in `lanparty_outbox`, and prints the expiring invitation JSON object on the page:
   ```json
   {
     "origin": "https://a.example",
     "recipient": "https://b.example",
     "generation": "<48-char lowercase hex generation>",
     "expires_at": 1735689600
   }
   ```
3. **Verification & acceptance on Host `B`** Operator `A` sends that exact invitation JSON to operator `B` out of band. Operator `B` verifies that `origin` matches `A`'s verified origin, `recipient` matches `B`'s own `LANPARTY_ORIGIN`, and `expires_at` is within the `900`-second window (`now < expires_at <= now + 900`), then enters `A`'s origin, pastes the exact invitation JSON into **Pairing invitation**, checks the required TLS-terminator verification checkbox (`verified=1`), and clicks **Approve peer**. `PeerDirectory::approve` validates `origin`, `recipient`, the 48-character lowercase hex `generation`, `now < expires_at <= now + 900`, and uniqueness in `lanparty_pairings`, enrolls `A` as pending with the matching `generation` and deadline, and queues `peer.approve` in `B`'s outbox. Expired, malformed, >900s-out, recipient-mismatched, or previously used invitations are rejected.
4. **Mutual `peer.approve` within the 900-second deadline** Both `A` and `B` must deliver `peer.approve` (`{}`) through `lanparty_outbox` -> `POST /lanparty/federation/v1/exchange`, drained on authenticated launcher activity (up to `1` due row) or via **Retry pending deliveries** (up to `2` due rows per click). The admin page reports both the pending queue count (`due_at >= 0`) and the halted permanent-failure count (`due_at < 0`). While a peer is still pending, inbound `peer.approve` authorization checks `lanparty_pairings` for `(peer, generation)` with `expires_at > now`, rejecting late approvals after the `900`-second deadline with `forbidden` (`403`). Once approved, `lanparty_peers.approved` becomes `1` and idempotent `peer.approve` retries remain authorized. One-sided approval never exposes games or player data; ordinary operations stay deferred until both sides have approved.
5. **Per-peer game mapping opt-in & removal** For each `approved` peer, **Settings -> Federated peers** lists every enabled local game (`GameRegistry::all()`). Each game row submits `command=map` to `PeerDirectory::map`:
   - **Opt in / update** Enter a publisher HTTPS game ID (`https://...`, up to `512` bytes, valid URL with no userinfo, query string, or fragment, and unique per peer) and a **comma-separated list** of supported protocol versions (`1`–`32` trimmed entries, each `1`–`64` characters matching `[a-zA-Z0-9./_-]`), then click **Save**. Only mapped games that remain enabled in `GameRegistry` are advertised; disabled and unmapped/private games stay hidden.
   - **Remove a mapping** Leave **Publisher HTTPS game ID** blank and click **Save**. Saving a blank publisher ID deletes the `(peer, slug)` row from `lanparty_peer_games` so the game is no longer advertised to that peer.
6. **Direct read-only `games.list` discovery** Clicking **Mapped shared games** (`command=games.list`) for an approved peer calls `PeerDirectory::discover`, which issues a **direct** authenticated `PeerTransport::exchange` call for `games.list` (`{}`) — never queued through `lanparty_outbox` — and displays the filtered JSON list. On the peer host, `games.list` is registered via `PeerDispatcher::registerRead`, so it bypasses `lanparty_receipts` and always returns live enabled mappings. `PeerDirectory::request` re-verifies the peer's active generation after the response arrives (failing closed with `forbidden` if revoked or rotated in flight), and `PeerDirectory::discover` drops any entry with an invalid `game_id` or protocol list. `PeerDirectory::resolve` matches compatibility strictly by exact publisher HTTPS `game_id` and a common protocol version (never local slug matching or peer-supplied launch URLs); mismatches leave local Play intact.
7. **Revocation & pairing generation history** Either operator may revoke a pending or approved peer at any time via **Revoke peer** (`command=revoke`). `PeerDirectory::revoke` sets `revoked = 1` and `approved = 0`, immediately stops remote exchanges and grants, **purges local peer game mappings** (`lanparty_peer_games`) for that peer, deletes non-terminal queued outbox rows (`operation <> 'peer.revoke'`), and queues a terminal `peer.revoke` notification while leaving local Play and local history unaffected. Because `lanparty_pairings` retains every prior `(peer, generation)` pair, re-pairing later cannot reuse any revoked or previously used generation and requires a **fresh `generation`** with new mutual approval within a new `900`-second window.

## 8. Current Scope & Operator Hygiene

- **Wired vs follow-up scope** [Plugin.php](../Plugin.php) currently wires `PeerDirectory` (`peer.approve`, `peer.revoke`, and read-only `games.list`) on `PeerDispatcher`, the **Settings -> Federated peers** admin UI (`LanPartyPeersController`), and the launcher shutdown outbox hook. Follow-up federation domain operations — including identity linking, private save sync, shared boards, friends/presence/invites, and room admission — are not registered on `PeerDispatcher` yet and fail closed. No live two-host pilot has run yet.
- **Privacy hygiene** Never log client private keys, session or reservation tokens, raw private saves, player IP addresses, or WebRTC SDP/ICE payloads.
- **Direct WebRTC consent** Any future direct peer-to-peer WebRTC game must disclose IP exposure and obtain unanimous consent for the current room roster before creating `RTCPeerConnection` instances, gathering ICE candidates, negotiating, or sending signaling messages.
