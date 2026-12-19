# LAN Party Federation v1 Contract & Operator Guide

> **Status** Transport, dispatcher, schema v4–v6 tables, the peer exchange route, Task 3 peer pairing, revocation, game mapping, and live discovery (`peer.approve`, `peer.revoke`, `games.list`, and the admin peers UI under Settings), Task 4 home identity linking (`link.begin`, `link.confirm`, `link.revoke`, `GET /lanparty/identity`, `POST /lanparty/identity/update`, schema v5), and Task 5 per-game `save/N` private save sync (`save.read`, `save.write`, `GET /lanparty/sync/:slug`, `POST /lanparty/sync/update`, schema v6) are implemented and wired in [Plugin.php](../Plugin.php) for [Kanboard #8159](https://work.beige.codes/task/8159). Later domain operations (shared boards, friends/presence/invites, rooms) remain unregistered and fail closed. No live two-host pilot has run yet — see [docs/pilot.md](pilot.md).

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
- **Mutating (`register`) vs read-only (`registerRead`) handlers** Mutating operations registered with `PeerDispatcher::register` use `lanparty_receipts` for idempotency and run inside a savepoint. Read-only operations registered with `PeerDispatcher::registerRead` (such as `games.list` and `save.read`) still enforce peer state checks, live authorization, and single-use `lanparty_nonces`, then invoke the read handler directly and **bypass `lanparty_receipts`**, so live state is always re-read and response bodies (including private saves) are never stored in receipts.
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

## 8. Home Identity Linking, Service Grants, and Offline Unlinking (Task 4)

Task 4 is implemented and wired in [Plugin.php](../Plugin.php) (routes `GET /lanparty/identity`, `POST /lanparty/identity/update`, `auth.success` listener, and `IdentityLink::register`), [Schema/Identity.php](../Schema/Identity.php) (schema v5), [Model/IdentityLink.php](../Model/IdentityLink.php), [Controller/LanPartyIdentityController.php](../Controller/LanPartyIdentityController.php), [Template/launcher/identity.php](../Template/launcher/identity.php), and [Template/launcher/index.php](../Template/launcher/index.php).

### Storage (Schema v5)

`createIdentityTables` in [Schema/Identity.php](../Schema/Identity.php) adds three tables:

- `lanparty_home_players (user_id PK, player_id UNIQUE)` — stores each local user's stable 64-character lowercase hex `player_id` (`bin2hex(random_bytes(32))`), lazily created on the home host at first `link.confirm`.
- `lanparty_links (peer, generation, link_id PK, user_id, home, player_id, local_name, remote_name, session_hash, expires_at, state, changed_at)` — tracks pending (`offered`, `claimed`, `approved`), `active`, and `revoked` links. While pending, `changed_at` retains the sign-in timestamp (`auth['at']`) so a delayed unlink can invalidate older pending proofs without discarding a newer sign-in.
- `lanparty_grants (link_id, service, game_id; PK (link_id, service, game_id))` — stores per-link, per-service, per-game revocable capability grants (`ON DELETE CASCADE` from `lanparty_links`).

### Player UI & Session Freshness

- **UI & routes** Players reach **Home identity & linked hosts** from the launcher top bar ([Template/launcher/index.php](../Template/launcher/index.php)) at `GET /lanparty/identity` and submit actions to `POST /lanparty/identity/update` (signed-in user + reusable CSRF via `checkReusableCSRFParam()`). Rendering the page runs `IdentityLink::expireClaims` to reconcile any expired or username-changed visitor claims even if the original session is gone. For each approved, non-revoked peer (`PeerDirectory::active()`), the screen shows any active link (`remote_name`, `home`, and an **Unlink host** `<details>` confirmation form), any pending link (`home`, one-time `code` immediately after `begin`, named-account confirmation when `claimed`, and **Cancel**), or start controls (**Link an account on another host** `begin` and a remote `code` field with **Continue** `claim`).
- **Explicit password/OAuth fresh sign-in proof** [Plugin.php](../Plugin.php) attaches `IdentityLink::onSignIn` directly via `$this->dispatcher->addListener('auth.success', ...)` (preserving the `AuthSuccessEvent` and authentication provider name). On every `auth.success` event, `IdentityLink::onSignIn` clears any prior `lanparty_identity_auth` session entry, resolves the provider through `authenticationManager`, and records `lanparty_identity_auth = ['id' => userId, 'at' => time(), 'session' => 64-hex]` **only** when the provider implements `PasswordAuthenticationProviderInterface` or `OAuthAuthenticationProviderInterface` — rejecting `PreAuthenticationProviderInterface` (such as reverse-proxy or remember-me pre-authentication), `ApiAccessTokenAuth`, and any other or unknown provider. A profile refresh or pre-existing session does not qualify. Only `SHA-256(session)` is stored in `lanparty_links.session_hash`. `IdentityLink::fresh` requires a positive integer `at <= now()` and non-empty `session`, and rejects any session whose `at <= changed_at` or whose `session_hash` matches an existing `active` or `revoked` row for `(peer, user_id)`, so relinking after an unlink requires fresh password or OAuth sign-ins on **both** hosts. Unlinking an active link does not require a fresh sign-in.

### Link Lifecycle, Expiry Compensation & Offline Unlinking

1. **Offer on Home (`begin`)** Signed-in player with a fresh password or OAuth session clicks `begin`. `IdentityLink::begin` generates a 32-character lowercase hex `code` (`bin2hex(random_bytes(16))`), derives `link_id = SHA-256(home + "\n" + visitor + "\n" + code)`, discards any prior pending link for `(peer, user)` (queuing `link.revoke` if it had reached `claimed` or `approved` on the current peer generation), inserts `state = 'offered'` with `changed_at = auth['at']` and a **300-second (5-minute)** expiry (`expires_at = now + 300`), and displays `code` once.
2. **Claim on Visitor (`claim` -> `link.begin`)** Player signs in fresh via password or OAuth on the visiting host and submits `code`. `IdentityLink::claim` sends a **direct** `PeerDirectory::request` for `link.begin` (`operation_id = SHA-256(link_id + ":" + user_id + ":" + session)`). Home verifies the pending offer is unexpired, belongs to an active user whose username matches `local_name`, and is `offered` (or `claimed` for idempotent retry), transitions `offered -> claimed`, stores the visitor's `remote_name`, and returns home's `username`. Visitor then records its local pending row (`state = 'claimed'`, `home = peer`, `remote_name = home_username`, `changed_at = auth['at']`, `expires_at = now + 300`).
3. **Named-Account Confirmation & Lost-Reply Compensation (`confirm` -> `link.confirm`)** Both hosts show both accounts and origins (`<local_name>` on `<origin>` with `<remote_name>` on `<peer>`).
   - On **Home**, clicking **Confirm link** transitions `claimed -> approved` locally (no peer call).
   - On **Visitor**, clicking **Confirm link** first locks the peer row and schedules a compensating `link.revoke` in `lanparty_outbox` (`operation_id = SHA-256("link.revoke:" + link_id)`, `due_at = expires_at`, keeping the original expiry deadline across retries) before releasing the DB lock and sending the direct `link.confirm` request (`operation_id = link_id`).
   - On **Home**, `link.confirm` verifies `state` is `approved` (or `active` on idempotent retry), unexpired, and the user is active with unchanged username; fetches/creates `player_id` in `lanparty_home_players`; revokes any superseded active link for `(peer, user)` (queuing `link.revoke` without `revoked_at` for the old `link_id`); activates `link_id` (`changed_at = now`); and returns `player_id`.
   - On **Visitor**, after the reply returns, `IdentityLink::confirm` re-locks the peer row, verifies generation and the unchanged pending snapshot, validates `player_id`, and deletes the pre-scheduled compensating `link.revoke` matching the exact `due_at = expires_at` before activating locally. If the `link.confirm` reply was lost or timed out, the pre-scheduled `link.revoke` fires once `expires_at` is reached (or immediately via `expireClaims` / abandonment if the claim is invalidated), preventing home from remaining stranded with a half-active link. If the outbox already leased or sent the compensating `link.revoke` before visitor could clear it, visitor abandons confirmation instead of activating a diverged link.
4. **Cancel pending (`cancel`)** Either side can cancel an `offered`, `claimed`, or `approved` row. Cancelling a `claimed` or `approved` row enqueues `link.revoke` (without `revoked_at`) so the peer clears its pending row.
5. **Offline unlink (`unlink` -> `link.revoke` with `revoked_at`)** Either host can unlink even while the peer is offline. Locally, `IdentityLink::unlink` records `$now = now()`, marks the active link `revoked` (clamping `changed_at` to at least `$now` without moving it backward), discards pending rows for `(peer, user)` whose `changed_at <= $now`, deletes all `lanparty_grants` rows for `link_id`, and enqueues `link.revoke` in `lanparty_outbox` with `{"link_id": "<64-hex>", "revoked_at": <int>}`. When delivered later, the peer clamps `cutoff = min(revoked_at, now)`, revokes the matching active link (advancing `changed_at` only if `< cutoff` so delayed delivery cannot block a newer sign-in), discards only pending rows with `changed_at <= cutoff`, and deletes its `lanparty_grants`. Because `link.revoke` matches `(peer, generation, link_id)` and each link has a fresh `link_id`, a delayed cancellation from an earlier offline unlink cannot revoke a newer relinked association.

### Task 4 Wire Operations

All three operations are mutating (`PeerDispatcher::register`) and require an approved, non-revoked peer with matching `generation`.

| Operation | Direction & Delivery | Request `payload` Fields | Success Response | Authorization & Notes |
|---|---|---|---|---|
| `link.begin` | Visitor -> Home (direct) | `code` (`^[a-f0-9]{32}$`), `username` (1–255 bytes, no ASCII control chars `0x00`–`0x1f`) — exactly 2 keys | `{"ok": true, "username": "<home_username>"}` | Home row for `link_id` must be unexpired, `users.is_active`, matching `local_name`, and `state` in `['offered','claimed']`. Apply denies non-`offered` states (`forbidden`); identical retries return the stored receipt. |
| `link.confirm` | Visitor -> Home (direct) | `link_id` (`^[a-f0-9]{64}$`) — exactly 1 key | `{"ok": true, "player_id": "<64-hex>"}` | Home row must be unexpired, `users.is_active`, matching `local_name`, and `state` in `['approved','active']`. Apply denies non-`approved` states (`forbidden`); identical retries return the stored receipt. |
| `link.revoke` | Either -> Peer (`lanparty_outbox`) | `link_id` (`^[a-f0-9]{64}$`), and optional `revoked_at` (positive integer `> 0`, sent on explicit `unlink`; omitted on pending cancel, expiry compensation, and superseded-link replacement) — 1 or 2 keys | `{"ok": true}` | Deletes matching pending row or marks active row `revoked`, advances `changed_at` up to `min(revoked_at ?? 0, now)` without moving backward, discards pending rows with `changed_at <= cutoff` when `revoked_at` is present, and deletes `lanparty_grants` for `link_id`. |

### Data Minimization, Service Grants, and Account Recovery

- **Canonical identity** Federated identity is `(home origin, player_id)`. Accounts are never matched by display name, username, or email.
- **Minimal wire data** Only `code`, `username` (during `link.begin` to name both accounts prior to confirmation), `link_id`, and opaque `player_id` cross the wire. Email addresses, credentials, session tokens, roles, and local profile fields are never transmitted.
- **Preserved local history** `lanparty_scores`, `lanparty_saves`, and `lanparty_runs` remain keyed to local `user_id` on their original install. Linking or unlinking never merges or erases local history.
- **Revocable grants** `IdentityLink::setGrant` manages `(link_id, service, game_id)` rows (`service` matches `^[a-z][a-z0-9._-]{0,31}$`, `game_id` trimmed `<= 512` bytes) for the user's current active link. `IdentityLink::granted` re-verifies live peer approval, peer `generation`, `users.is_active`, active link state, and grant existence on every request. Disabled users, unlinked hosts, and revoked peers lose access immediately.
- **Home-only recovery** Password resets, account disable/re-enable, and identity recovery remain exclusively with the player's home Kanboard host.

## 9. Private Save Sync (`save/N`) and Offline Conflict Resolution (Task 5)

Task 5 is implemented and wired in [Plugin.php](../Plugin.php) (routes `GET /lanparty/sync/:slug`, `POST /lanparty/sync/update`, and `SaveSync::register`), [Schema/SaveSync.php](../Schema/SaveSync.php) (schema v6), [Model/SaveSync.php](../Model/SaveSync.php), [Model/SaveModel.php](../Model/SaveModel.php), [Controller/SaveController.php](../Controller/SaveController.php), [Controller/LanPartySyncController.php](../Controller/LanPartySyncController.php), [Template/launcher/sync.php](../Template/launcher/sync.php), and [Template/launcher/game.php](../Template/launcher/game.php).

### Storage (Schema v6) & Local Offline Draft

`createSaveSyncTables` in [Schema/SaveSync.php](../Schema/SaveSync.php) adds three metadata tables alongside existing `lanparty_saves`:

- `lanparty_save_versions (user_id, game_slug, revision CHAR(32); PK (user_id, game_slug))` — records an opaque 32-character lowercase hex revision (`bin2hex(random_bytes(16))`) updated atomically on every local write.
- `lanparty_save_leases (link_id, game_id, lease_id CHAR(32), expires_at BIGINT; PK (link_id, game_id))` — holds a **30-second per-`(link_id, game_id)` sync lease** (`ON DELETE CASCADE` from `lanparty_links`) to serialize concurrent sync or conflict-resolution requests across tabs without keeping a database transaction open during outbound HTTP calls.
- `lanparty_save_cursors (link_id, game_id, game_slug, local_revision, home_revision; PK (link_id, game_id))` — records the visiting host's last synced revision pair for a `(link_id, game_id, game_slug)` (`ON DELETE CASCADE` from `lanparty_links`).

**Local draft preservation** The existing `lanparty_saves (user_id, game_slug, data, updated_at)` row **is** the offline draft. Local game bridge endpoints (`POST /lanparty/save` -> `{"saved": true}`, `GET /lanparty/load/:slug` -> `{"data": "<json text>|null"}` in [Controller/SaveController.php](../Controller/SaveController.php)) keep their exact contract. `SaveModel::save` ([Model/SaveModel.php](../Model/SaveModel.php)) delegates inside a transaction to `SaveSync::replace`, which locks the `users` row, validates the slug and raw JSON text (`<= 65,536` bytes), writes `lanparty_saves` (with current time for local saves or a preserved `savedAt` edit timestamp during sync), and rotates `lanparty_save_versions`. Pre-v6 rows without a version record fall back to `SHA-256(data)` as their revision; an absent save reports `revision = "0"`, `updated_at = 0`, `data = null`. Local writes never depend on remote connectivity and survive transport failures intact.

### Explicit Per-Game `save/N` Mapping & Both-Ends Opt-In

Private save sync requires explicit opt-in from both operators and the player on **both** hosts:

1. **Operator mapping on both hosts** Under **Settings -> Federated peers**, both operators must map the enabled local game to the **same canonical publisher HTTPS `game_id`** and include **exactly one** save format version matching `^save/[1-9][0-9]{0,8}$` (for example `save/1`, `save/2`) in its comma-separated `protocols` list (`lanparty_peer_games`). Games with zero or multiple `save/N` entries are excluded from save sync.
2. **Active identity link** The player must have an active link designating one host as `home`.
3. **Player grant on both hosts** `SaveSync::scope` checks `IdentityLink::granted($peer, $user, $link_id, 'save', $game_id)` on the visiting host before initiating sync **and** on the home host before authorizing `save.read` or `save.write`. The player must enable the per-game `save` grant on **both** hosts via `/lanparty/sync/:slug` (`command=allow`); disabling (`command=disable`) on either host immediately blocks remote access (`forbidden`) while keeping local saves usable.

### Player UI & Explicit Sync Model (No Background Polling)

- **Game page link** When `LANPARTY_ORIGIN` is set, [Template/launcher/game.php](../Template/launcher/game.php) shows a **Private save sync** button linking to `GET /lanparty/sync/:slug` ([Controller/LanPartySyncController.php](../Controller/LanPartySyncController.php)).
- **Explicit sync only** There is **no background polling** and no hidden network sync during gameplay. Players explicitly visit `/lanparty/sync/:slug` **before play** (to pull the home save) or **on reconnect / after offline play** (to push local edits or resolve divergence). Participating launch-out games may also call `SaveSync` directly.
- **Role-specific controls** `POST /lanparty/sync/update` requires a signed-in user, form CSRF (`checkCSRFForm()`), and hidden `slug`, `peer`, `game_id`, and `link_id` matching the live `SaveSync::options()` entry:
  - Both hosts expose **Allow** (`command=allow`) and **Disable** (`command=disable`) for the per-game `save` grant.
  - Only the **visiting host** (`home === peer`) exposes the **Private save sync** trigger (`command=sync`) and conflict choice buttons (`command=home`, `command=local`).

### Task 5 Wire Operations

Both operations are sent directly from the visiting host to the home host via `PeerDirectory::request` (never queued in `lanparty_outbox`).

| Operation | Handler Mode | Request `payload` Fields | Success Response | Validation & Size Limits |
|---|---|---|---|---|
| `save.read` | Read-only (`registerRead`, bypasses `lanparty_receipts`) | `link_id` (64-hex), `game_id` (publisher HTTPS ID), `format` (game's mapped `save/N` matching `^save/[1-9][0-9]{0,8}$`) | `{"ok": true, "format": "<save/N>", "revision": "<0\|32-hex\|64-hex>", "updated_at": <int>, "data": "<raw JSON>\|null"}` | Authorizes active home link (`home === origin`), resolved enabled slug for `(game_id, format)` whose single mapped `save/N` matches `format`, active user, and active `save` grant. Raw saves never enter `lanparty_receipts`. |
| `save.write` | Mutating (`register`, savepoint + receipt on success) | `link_id` (64-hex), `game_id` (publisher HTTPS ID), `format` (game's mapped `save/N`), `data` (raw JSON string), `base_revision` (expected home revision string), optional `updated_at` (integer `0 <= updated_at <= now + 120` preserving local edit time) | `{"ok": true, "revision": "<32-hex>", "updated_at": <int>}` | Locks home `users` row. Rejects `strlen(data) > 65536` with `too_large` (`413`, strictly `>` so `65,536` passes and `65,537` fails before persistence), non-string/invalid JSON or out-of-range `updated_at` with `bad_request` (`400`), incompatible `format` with `forbidden` (`403`), and mismatched `base_revision` with `conflict` (`409`). Preserves `updated_at` when supplied. |

Save payloads are validated with `json_validate()` and stored/transmitted verbatim as raw JSON strings (never decoded into PHP arrays) so JSON objects such as `{}` or `{"0":1}` do not mutate. The `65,536`-byte save limit is enforced independently of the `524,288`-byte transport envelope limit.

### Sync Algorithm, 30-Second Lease, Edit-Time Preservation, and Conflict Resolution

1. **Acquire 30-second per-`(link_id, game_id)` lease** Before any remote I/O, `SaveSync::sync` opens a short transaction holding `lockPeer`, re-verifies `scope`, deletes any expired lease (`expires_at <= now`) for `(link_id, game_id)`, fails with `conflict` (`saves.conflict.changed_again`) if an unexpired lease is already held by another tab/request, and inserts a 32-hex `lease_id` into `lanparty_save_leases` with `expires_at = now + 30`. The lease is released in a `finally` block once `transfer` finishes.
2. **Read & validate** `SaveSync::transfer` snapshots the local save under transaction lock, reads the local cursor (`("0","0")` if absent), and fetches the home save via `save.read` with the game's mapped `save/N` `format`. It rejects mismatched `format`, invalid `updated_at` (non-integer, `< 0`, or `> now + 120`), invalid `revision`, invalid JSON, or `> 65,536`-byte payloads (`bad_request`) without overwriting local data.
3. **Detect divergence** Computes a deterministic `choice = SHA-256(json_encode([scope, local.revision, home.revision, cursor]))`. Local is `dirty` when `local.revision !== cursor.local_revision`; states are `diverged` when `dirty`, `home.revision !== cursor.home_revision`, and `local.data !== home.data`.
   - **Clean local / pull (preserving home edit time)** If not `dirty` and `home.data` differs (and is non-null), the visiting host pulls home's save locally via `SaveSync::replace(..., $home['updated_at'])`, preserving home's edit timestamp, and advances the cursor.
   - **Fast-forward push (preserving local edit time)** If `dirty` and home has not moved since `cursor.home_revision` (and data differs), the visiting host pushes `local.data` along with `'updated_at' => $local['updated_at']` via `save.write` with `base_revision = home.revision` so home records the local draft's edit timestamp.
   - **Conflict prompt & cancel** If `diverged` without a valid `(keep, choice)` pair, `sync` returns `{"error": "conflict", "choice": "<64-hex>", "local": <unix_ts>, "home": <unix_ts>}` without changing either side. [Template/launcher/sync.php](../Template/launcher/sync.php) displays both copies with source origin and UTC ISO-8601 edit timestamp (`Home copy (<peer>)` and `Local draft (<origin>)`) and offers **Keep home copy** (`command=home`), **Keep local draft** (`command=local`), or **Cancel and keep both copies** (GET link back to `/lanparty/sync/:slug`, making zero writes and preserving both copies).
4. **Compare-and-set on final choice & concurrent tabs**
   - Choosing `home` or `local` requires `choice === token` (proving neither local nor home revision moved since the prompt was rendered).
   - Before pushing `local`, `transfer` re-verifies `ownsLease`, local `scope`, and local `revision`, then sends `save.write` with `base_revision = home.revision` and `updated_at = local.updated_at`; if home changed again in the meantime, home rejects with `conflict` (`409`) so the newer edit is never silently lost.
   - The final local commit runs inside a transaction holding `lockPeer`, re-verifying `ownsLease`, `scope`, `cursor`, and locked `local.revision` before replacing `lanparty_saves` (with `$home['updated_at']` on pull) and updating `lanparty_save_cursors`. Two tabs resolving concurrently, a stalled sync whose 30-second lease expired, or an edit racing the commit cleanly fail with `conflict` (`saves.conflict.changed_again`) without corrupting data.

### Limitations & Recovery

- **Limitations**
  - One private JSON save per `(user_id, game_slug)` up to `65,536` bytes per mapped `save/N` format; no binary blobs, multi-slot saves, automatic JSON merge, or wire-level save deletion to `null`.
  - Explicit sync only (no background polling or push notifications when the home copy changes).
  - Requires identical publisher HTTPS `game_id` + a single matching `save/N` operator mapping on both hosts, an active identity link, and player `save` grants enabled on both hosts.
  - While `save.read` bypasses `lanparty_receipts` completely, `save.write` is mutating and stores only its `request_hash` (SHA-256) and metadata response (`ok`, `revision`, `updated_at`) — never the raw save JSON — in `lanparty_receipts`.
- **Recovery**
  - **Offline home host or transport failure** Local play and `SaveModel::save` continue normally; edits stay in `lanparty_saves` as the local draft until the player runs explicit sync after reconnection.
  - **Response lost after home `save.write` commit** The next explicit sync reads the committed home save, sees `local.data === home.data` (not diverged), skips re-uploading, and advances `lanparty_save_cursors`.
  - **Conflict changed again / concurrent tabs / lease expiry** Trigger **Private save sync** again (wait up to 30 seconds if an interrupted sync lease has not yet cleared) to inspect the updated timestamps and choose `Keep home copy`, `Keep local draft`, or cancel.
  - **Expired link code (`> 300s`), lost `link.confirm` reply, or stale sign-in** Sign in fresh via password or OAuth on both hosts and start a new `begin` / `claim` / `confirm` cycle. Abandoned visitor claims are cleaned up automatically by expiry compensation and `expireClaims`.
  - **Offline unlink, grant removal, disabled user, or peer revocation** Remote access stops immediately while local saves and score history stay intact. Re-enabling requires restoring peer pairing (fresh generation if revoked), re-linking with two fresh password/OAuth sign-ins (if unlinked), ensuring matching `save/N` mappings exist on both hosts, and re-enabling the per-game `save` grant on both hosts.

## 10. Current Scope & Operator Hygiene

- **Implemented vs follow-up scope**
  - **Implemented and wired** [Plugin.php](../Plugin.php) wires `PeerDirectory` (`peer.approve`, `peer.revoke`, read-only `games.list`), the `POST /lanparty/federation/v1/exchange` route, the **Settings -> Federated peers** admin UI (`LanPartyPeersController`), `IdentityLink` (`link.begin`, `link.confirm`, `link.revoke`, `auth.success` explicit password/OAuth listener, `GET /lanparty/identity`, `POST /lanparty/identity/update`), `SaveSync` (`save.read`, `save.write`, `GET /lanparty/sync/:slug`, `POST /lanparty/sync/update`), schemas v4–v6, and the launcher shutdown outbox hook.
  - **Unregistered / fail closed** Follow-up domain operations — shared leaderboards (Task 6), friends/presence/invites (Task 7), and room admission (Task 8) — are not registered on `PeerDispatcher` and fail closed.
  - **Pilot status** No live two-host pilot has run yet; see [docs/pilot.md](pilot.md).
- **Privacy hygiene** Never log client private keys, session or reservation tokens, raw private saves, player IP addresses, or WebRTC SDP/ICE payloads.
- **Direct WebRTC consent** Any future direct peer-to-peer WebRTC game must disclose IP exposure and obtain unanimous consent for the current room roster before creating `RTCPeerConnection` instances, gathering ICE candidates, negotiating, or sending signaling messages.
