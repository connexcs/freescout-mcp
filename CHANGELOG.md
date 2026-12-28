# Changelog

## Unreleased

## 1.2.0 — 2026-12-28

### Upgrade notes

- Upgrade from 1.1.0 by hand, as before (see [Installation and upgrade](docs/installation.md)). 1.2.0 is the first
  release with the self-updater; later releases can be installed with `mcpserver:upgrade` or **Update Now**.
- Run the bundled migrations. They add `family_id` to `mcpserver_oauth_codes` and new client indexes on the OAuth
  tables. Exchanging an authorization code fails until the `family_id` column exists.
- Before the first automated upgrade, drain HTTP requests, restart PHP-FPM (or whatever runs FreeScout's HTTP
  workers), and then set `MCP_SERVER_UPGRADE_TRAFFIC_GATE_READY=true`. Until you do, automated upgrades refuse to
  change any files.
- 1.2.0 ships a trusted release-signing key. Installations running 1.2.0 accept only updates with a valid Ed25519
  signature.
- OAuth URLs containing userinfo, a query string or a fragment are now rejected. If your issuer URL contains any of
  these, OAuth is disabled after the upgrade. Clients whose ID URL contains any of these stop working once their
  cached metadata expires.
- Dynamically registered OAuth clients with more than 20 redirect URIs are now rejected.
- Schedule `php artisan mcpserver:prune` (for example daily from cron). It does not run automatically.

### Added

- `php artisan mcpserver:upgrade` checks the latest published GitHub Release and upgrades the module in place
  (`--check` only reports; `--yes` skips the confirmation). It verifies the release checksum, refuses unsafe or
  mismatched archives, keeps the previous module under `storage/app/mcpserver/backups`, runs `migrate` and
  `freescout:clear-cache`, and journals recovery. Failed migrations retain the new tree until database compatibility
  is verified; after completed migrations recovery finishes forward. FreeScout HTTP traffic answers 503 during
  the critical update phase and while any recovery journal remains.
- Settings → MCP Server shows the installed and latest release (checked on demand, remembered for six hours) with an
  **Update Now** button for administrators, in the same style as FreeScout's own module update row. The button asks for
  confirmation, then queues a job that runs the same upgrade in FreeScout's queue worker; progress and the outcome are
  shown on the page. It is unavailable while the queue driver is `sync`, while an update is already running, or when
  nothing newer is published. The web process never runs the update itself.
- The self-updater verifies a detached Ed25519 signature (`McpServer-<version>.zip.sig`) over the release ZIP against
  the public keys in `Upgrade/release-signing-keys.php` of the installed version. A missing or invalid signature, a
  malformed key list or a missing `sodium` extension aborts the update before extraction. The release workflow signs
  the ZIP with the `RELEASE_SIGNING_KEY` secret.
- `freescout_create_ticket` accepts `draft: true` to save the conversation and its first thread as an unsent draft;
  it returns both IDs and schedules no delivery. Sending still requires `confirm_send: true`, which is rejected in
  draft mode.
- Administrators can pass `author_user_id` to either draft tool to make an eligible user the draft's author. It
  defaults to the authenticated user.
- Opt-in recipient restriction, `MCP_SERVER_RESTRICT_RECIPIENTS` (default `false`). When enabled, `to`/`cc`/`bcc` on
  the reply and draft-reply tools must already be on the ticket, and `freescout_create_ticket` accepts only an existing
  customer the user can access. Rejections happen before any write, do not echo addresses, and are audited as `denied`.
- Tools now set `openWorldHint`: `true` for tools that return ticket, thread, customer or Knowledge Base content and
  for the reply, draft-reply and create-ticket tools; `false` for notes, ticket updates, tags, mailboxes and users.
- `php artisan mcpserver:prune` (`--dry-run` prints counts) deletes expired authorization codes, dead OAuth token
  families, unused dynamically registered clients, and completed idempotency rows. It deletes audit rows only when
  `MCP_SERVER_RETENTION_AUDIT_DAYS` is above 0. Retention is set with `MCP_SERVER_RETENTION_OAUTH_DAYS` (default 30),
  `MCP_SERVER_RETENTION_UNUSED_CLIENT_DAYS` (7), `MCP_SERVER_RETENTION_IDEMPOTENCY_DAYS` (30) and
  `MCP_SERVER_RETENTION_AUDIT_DAYS` (0). Setting any of them to `0` keeps those rows forever.
- `MCP_SERVER_SEARCH_SCAN_LIMIT` (default 5,000; clamped to 1,000–100,000) caps the candidate tickets
  `freescout_search_tickets` examines per call. If a page is not filled by then, the call asks the caller to narrow the
  filters or continue with `cursor`.
- The release workflow records a build provenance attestation for the ZIP, which can be checked with
  `gh attestation verify`. `SECURITY.md` describes how to report vulnerabilities privately.

### Changed

- The OAuth consent page always says the client stays connected using rotating refresh tokens. Every client already
  received refresh tokens, but the page only said so when `offline_access` was requested.
- OAuth idempotency keys now apply to the whole connection rather than to a single access token. A key reused with
  different arguments after a token refresh is now rejected. Audit rows still record the individual access token.
- Customer and tag visibility checks read conversations in batches of 200 and stop once the answer is known, instead
  of loading every match.

### Fixed

- Retrying a mutation with the same `idempotency_key` after an OAuth token refresh no longer runs it again. Before,
  this could send a customer the same reply twice.
- A valid token is accepted even when its source address has reached the failed-authentication limit. Missing,
  malformed and invalid tokens still count towards the limit and receive `429`.
- A client ID metadata URL with userinfo, a query string or a fragment is rejected with `invalid_client`. Before,
  such a URL was rejected only if it had all three. An issuer URL containing any of them disables OAuth, as intended.
- Markdown draft replies whose ticket has no recipient return an actionable error; they can be saved with an explicit
  `to` address.
- The update check says "No release has been published yet" instead of "Download from api.github.com failed with
  HTTP 404" when the repository has no published GitHub Release.

### Security

- Images in Markdown drafts are replaced with their escaped alt text, so an image URL chosen by the model can never be
  loaded when the draft is viewed or sent. Links still work and unsafe schemes remain blocked.
- Replaying a used authorization code with a valid secret revokes the token family issued from its first exchange,
  including tokens rotated since (RFC 6749 §4.1.2). Refresh, revocation and replay take a per-family lock.
- The unauthenticated token endpoint no longer fetches client metadata documents; only the signed-in authorization
  step does. The public-address check also refuses special-purpose IPv4 and IPv6 ranges, judges IPv6 addresses that
  embed an IPv4 address (mapped, compatible, NAT64, 6to4) by that IPv4 address, and refuses hostnames that resolve to
  more than 16 addresses.
- Only known client metadata fields are stored. Strings are limited to 2,048 bytes and `redirect_uris` to 20 entries,
  and registration bodies over 16 KB are rejected.
- Updated `league/commonmark` from 2.10.11 to 2.11.4 to clear advisory GHSA-3jp3-hwvj-8g9p (memory exhaustion from
  small Markdown input).
- Every GitHub Action in CI and the release workflow is pinned to a commit SHA, and Dependabot keeps the pins updated.

## 1.1.0 — 2026-12-07

### Added

- Tag edits support incremental add/remove, case-insensitive normalization, and
  optional administrator-only global creation with transactional catalogue locking.

- Unsent draft replies support safe Markdown and explicit TO/CC/BCC overrides.
  Omitted recipients inherit the existing exchange; empty CC/BCC lists clear them.
- Ticket search: UTC date boundaries, explicit assignee/state filters, and numbered
  authorized pages alongside cursors. Search now scans beyond denied candidate windows.
- Read-only ticket analysis extracts bounded deterministic signals with thread evidence,
  tentative classifications, negation handling, and explicit partial-result coverage.

### Fixed

- Ticket replies: a failed HTML-to-text conversion now falls back to tag-stripped text
  for that reply, allowing thread and context tools to return the rest of the ticket.
  Reply bodies are cleaned to valid UTF-8 and retain the 50,000-character limit.
  The new `body_fallback` flag identifies fallback conversions; warnings contain only
  the thread ID and exception type, never email content.
- OAuth: the consent redirect is no longer blocked by FreeScout's Content-Security-Policy.
  The app layout emits `form-action 'self'`, and browsers enforce `form-action` across
  redirects, so approving consent returned a correct 302 that the browser then refused to
  follow. The authorization code was never delivered and the consent page appeared to do
  nothing. The validated redirect origin is now registered on FreeScout's `csp.form_action`
  filter. Affected every browser-based MCP client.
- OAuth: CIMD client metadata is no longer unreachable on IPv4-only hosts. `CURLOPT_RESOLVE`
  entries are keyed by `host:port`, so emitting one entry per DNS answer made the AAAA record
  replace the A record rather than adding a fallback. All addresses are now passed in a single
  comma-separated entry.
- OAuth: write tools are now reachable by OAuth connectors. The 401 `WWW-Authenticate`
  challenge hard-coded `scope="mcp:read"`, and MCP clients request the challenge scope
  verbatim, so every OAuth token lacked `mcp:write` and write tools were never listed even
  with them enabled. The challenge now advertises `mcp:read mcp:write` when write tools are
  enabled (`mcp:read` otherwise). Existing connections must
  disconnect and reconnect once to obtain the new scope.

### Security

- Upgraded `mcp/sdk` from 0.8.1 to 0.9.0 to clear advisory GHSA-f4rf-6ghj-mhr6 (SDK OAuth
  middleware endpoints bypass request body limits), which failed `composer audit` in CI.

## 1.0.0 — 2026-09-01

First stable release.

- Native PHP MCP `2026-07-28` stateless HTTP endpoint inside FreeScout.
- User-specific personal tokens with one-time plaintext display, keyed-hash storage, expiry, revocation, and administrator policy controls.
- OAuth authorization code with S256 PKCE, consent, scoped short-lived access tokens, rotating refresh tokens, family revocation, CIMD, and DCR fallback.
- Permission-scoped ticket, thread, mailbox, customer, user, and optional Knowledge Base read tools.
- Opt-in internal-note, ticket-update, and unsent-draft tools with transaction-safe idempotency and content-free audits.
- Host/origin controls, rate limiting, bounded request/output sizes, enumeration resistance, and disabled/deleted-user enforcement.
- Codex and Claude Code configuration fixtures, protocol/security qualification, deployment documentation, CI, and validated production ZIP packaging.

