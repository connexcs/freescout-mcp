# Changelog

## Unreleased

### Fixed

- The update check says "No release has been published yet" instead of "Download from api.github.com failed with
  HTTP 404" when the repository has no published GitHub Release.

### Added

- `php artisan mcpserver:upgrade` checks the latest published GitHub Release and upgrades the module in place
  (`--check` only reports; `--yes` skips the confirmation). It verifies the release checksum, refuses unsafe or
  mismatched archives, keeps the previous module under `storage/app/mcpserver/backups`, runs `migrate` and
  `freescout:clear-cache`, and journals recovery. Failed migrations retain the new tree until database compatibility
  is verified; after completed migrations recovery finishes forward. FreeScout HTTP traffic answers 503 during
  the critical update phase and while any recovery journal remains. Available from the release that contains it; earlier versions are upgraded
  by hand once.
- Settings → MCP Server shows the installed and latest release (checked on demand, remembered for six hours) with an
  **Update Now** button for administrators, in the same style as FreeScout's own module update row. The button asks for
  confirmation, then queues a job that runs the same upgrade in FreeScout's queue worker; progress and the outcome are
  shown on the page. It is unavailable while the queue driver is `sync`, while an update is already running, or when
  nothing newer is published. The web process never runs the update itself.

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

