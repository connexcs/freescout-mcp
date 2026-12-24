# Installation and upgrade

## Requirements

- FreeScout 1.8.237 or newer
- PHP 8.1 or newer with `curl` and `fileinfo`
- HTTPS for every non-loopback deployment
- Shell or hosting-panel access to the FreeScout installation
- A database and file backup before installation or upgrade

The release ZIP already contains production Composer dependencies. Do not run Composer in FreeScout's root directory and do not replace FreeScout's own dependencies.

## Install the release ZIP

Download `McpServer-<version>.zip` and `McpServer-<version>.zip.sha256` from the repository's GitHub Releases page and verify the archive before use:

```bash
sha256sum -c McpServer-1.1.0.zip.sha256
```

The archive contains one top-level `McpServer` directory. For a FreeScout installation at `/var/www/html`:

```bash
cd /var/www/html
unzip /path/to/McpServer-1.1.0.zip -d Modules
test -f Modules/McpServer/module.json
test -f Modules/McpServer/vendor/autoload.php
```

The resulting path must be `/var/www/html/Modules/McpServer/module.json`, not `/var/www/html/Modules/McpServer/McpServer/module.json`. Retain the empty `Public` directory because FreeScout expects it when activating custom modules.

Set ownership to the same account that owns the rest of FreeScout. In a conventional installation this is `www-data`:

```bash
chown -R www-data:www-data /var/www/html/Modules/McpServer
```

Then:

1. Open **Manage → Modules**.
2. Activate **MCP Server**. FreeScout discovers migrations during activation.
3. If the database tables were not created, use **Manage → System → Tools → Migrate DB**, or run `php artisan migrate --force` from the FreeScout root.
4. Open **Manage → Settings → MCP Server** and choose the token, OAuth, lifetime, and write-tool policies.
5. Add the environment settings described in [Configuration](configuration.md).
6. Run `php artisan freescout:clear-cache` after changing `.env`.
7. Leave `MCP_SERVER_ENABLED=false` until configuration and HTTPS are ready; enable it last.

FreeScout's official custom-module instructions likewise require unpacking into `/Modules` and activating from **Manage → Modules**: [FreeScout Modules](https://github.com/freescout-help-desk/freescout/wiki/FreeScout-Modules#3-installing-custom-modules).

## Verify installation

Create a personal token as described in [Client configuration](clients.md), place it in the current shell, and call discovery:

```bash
read -rsp 'FreeScout MCP token: ' FREESCOUT_MCP_TOKEN && echo
export FREESCOUT_MCP_TOKEN
curl --fail-with-body --silent --show-error https://support.example.com/mcp \
  -H "Authorization: Bearer $FREESCOUT_MCP_TOKEN" \
  -H 'Content-Type: application/json' \
  -H 'MCP-Protocol-Version: 2026-07-28' \
  -H 'Mcp-Method: server/discover' \
  --data '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'
```

A successful response identifies `freescout-mcp` and advertises protocol `2026-07-28`. The hidden prompt keeps the value out of shell history. Never place it in a repository, command transcript, or support ticket.

## Upgrade

The module stores state only in FreeScout's database. It does not store configuration or tokens inside its module directory.

1. Back up the FreeScout database and the current `Modules/McpServer` directory.
2. Set `MCP_SERVER_ENABLED=false` and clear FreeScout's cache.
3. Replace the complete `Modules/McpServer` directory with the directory from the new ZIP. Do not merge old `vendor` contents into the new release.
4. Restore ownership and verify that `Public` and `vendor/autoload.php` are present.
5. Run `php artisan migrate --force` from the FreeScout root.
6. Run `php artisan freescout:clear-cache`.
7. Review the changelog and new configuration defaults.
8. Re-enable the endpoint and perform the discovery check.

### Upgrade with the command

Once a release that includes `mcpserver:upgrade` is installed, later upgrades can be done from the FreeScout root as the account that owns the FreeScout files:

```bash
php artisan mcpserver:upgrade --check   # report installed and latest version only
php artisan mcpserver:upgrade           # show release notes, ask, then upgrade
```

The command takes the latest non-draft, non-prerelease GitHub Release of `connexcs/freescout-mcp`, downloads `McpServer-<version>.zip` over HTTPS from GitHub only, verifies its published SHA-256 file and, once the installed version ships a trusted signing key, its Ed25519 signature, rejects archives with unsafe paths, links, a different module alias or a version that does not match the release, then swaps the directory, runs `php artisan migrate --force` and `php artisan freescout:clear-cache` in fresh processes, and journals recovery. Failures before migration begins restore old code; a failed or interrupted migration requires database-compatibility verification before directory recovery; after migration succeeds, recovery keeps new code and completes cache clearing and archival. The previous module is kept in `storage/app/mcpserver/backups` (the newest three). The database is not backed up or rolled back by the command: take a database backup first, as in the manual steps above.

#### Update from the settings page

Administrators can also update from **Settings → MCP Server → Module Updates**. **Check for updates** looks up the latest release (the result is remembered for six hours; opening the page never contacts GitHub). When a newer release exists, **Update Now** asks for confirmation and queues a job; an explicitly configured background queue worker, running as the account that owns the files, runs the same steps as the command above, and the page shows progress and the result. The button is unavailable when `QUEUE_DRIVER` is `sync` (the update must not run inside a web request), while another update is running, or when nothing newer is published. The web process itself never replaces files or runs `artisan`.

Requirements: the PHP `curl` and `zip` extensions, `sodium` when signatures are enforced, `proc_open` not listed in `disable_functions`, and write access to `Modules/`. If `posix_kill` is disabled or process-group termination fails, the journal and new tree are retained for operator recovery; rollback never starts while that child may still be running. The endpoint answers `503` with `Retry-After` while an upgrade journal exists, including when interrupted recovery is needed. The checksum proves the download matches the published file; it does not protect against a compromised repository. Until a trusted signing key ships in the installed version, the trust anchor is the `connexcs/freescout-mcp` GitHub repository; see [Release authenticity](security.md#release-authenticity).

Migrations preserve existing personal tokens, OAuth connections, idempotency rows, and audit rows. Never roll back only the database migrations while running newer module code. For a rollback, restore both the previous module directory and its matching database backup.

## Uninstall

Deactivate the module before removing its directory. Removing the code does not automatically delete MCP database tables. Retaining them permits later reinstallation without losing token metadata or audits; remove them only under an explicit data-retention decision and after a backup.

Queued/running requests expire after 30 minutes, longer than the job timeout. A
new request gets a new identity: late or duplicate deliveries of an old request
cannot claim it or overwrite its progress. If an interruption leaves a swap journal,
run the recovery command before retrying; do not delete state files manually.
### Atomic upgrade requirements and interruption recovery

Automated upgrades require Linux `renameat2(RENAME_EXCHANGE)`, Python 3 with ctypes,
and PHP `proc_open`. Staging, backups and Modules must be on the same filesystem.
The helper probes exchange support before changing live files. Unsupported hosts
receive an error and must use the manual installation procedure. The live module
must be a concrete directory, not a symlink.

The directory exchange leaves both names present, including after process death.
An intent journal is written before exchange. While that journal exists, `/mcp`
returns 503 even after the worker exits. Run `php artisan mcpserver:upgrade --recover`
to recover known safe states under the upgrade lock and clear application
caches, without contacting GitHub. A direct subsequent upgrade recovers prepared exchanges first; uncertain artisan phases require explicit operator recovery.
Do not delete the journal or staging tree manually: they identify the old version.
Database migrations are additive and are never reversed by directory recovery.
The journal protects against process interruption; filesystem durability after
power loss depends on the host filesystem and its storage guarantees.

Recovery distinguishes prepared exchanges, uncertain artisan execution and committed
migrations. Once a successful migration is recorded, recovery keeps the new code,
retries cache clearing and publishes the old tree as a backup before deleting the
journal. An uncertain migration requires verification that all upgrade artisan
children have stopped and that the database is compatible with directory rollback,
then explicitly confirm completed/reconciled migrations with `--recover --confirm-children-stopped --confirm-migrations-complete` to retain new code. A recorded PID that still exists blocks
recovery even with confirmation. If database compatibility is uncertain, restore
matching code and database backups manually. `--check` only needs curl; `--recover`
does not require curl or zip. Normal upgrades need all documented prerequisites.

Upgrade subprocesses inherit the exclusive deployment lock descriptor. A worker
crash therefore cannot release the lock while its helper or artisan child is still
running. Artisan runs in a private session; timeouts signal its entire process group.
If termination cannot be confirmed, the parent closes its descriptor without
unlocking the child's copy, retains the journal, and requires operator recovery.

Before the critical update phase, the updater takes an exclusive traffic lock and
waits for existing HTTP requests to drain. Provider registration takes a shared
lease before loading module dependencies and holds it through request shutdown.
This covers MCP, OAuth and administrator routes, and removes the phase-check race.
FreeScout HTTP requests return 503 while this critical phase or recovery is active;
downloads and validation occur before the traffic lock. Queued update polling must
retry transient 503 responses. CLI migration children skip the HTTP reader lease.
A migration error may leave a partially changed schema, so it never triggers an
automatic directory rollback. Verify or restore the database before confirming
recovery; take the database backup required by the upgrade instructions.

### Enable the traffic gate before the first automated upgrade

The shared request lease cannot protect an HTTP worker that booted older provider
code. During the initial manual installation of the updater, externally drain all
existing HTTP requests and restart PHP-FPM (or the actual HTTP application workers).
Only then set `MCP_SERVER_UPGRADE_TRAFFIC_GATE_READY=true` and clear configuration
caches. Automated upgrades and recovery refuse to modify code until this setup is
acknowledged. CLI operators may instead pass `--workers-drained` after performing
the same external drain/restart. The setting attests to deployment setup; it does
not itself restart workers. Repeat the drain if deploying code that bypasses the gate.

An on-disk `migration_pending` phase is ambiguous even if children have stopped:
it may include completed migrations whose commit-marker write failed. Recovery
never rolls old code over that state. Manually repair or verify the database first,
then use `--recover --confirm-children-stopped --confirm-migrations-complete` to
keep the new code and finish forward. Unknown journal phases are rejected without
changing files. Recovery-time child failures retain inherited locks and record the
child PID in the journal, just like failures during a fresh upgrade.

### Required queue worker for settings updates

`schedule:run` alone does not consume this update job. Run a supervised, long-lived
CLI worker for the configured queue connection and queue, for example:

```bash
php artisan queue:work database --queue=custom-module-updates --sleep=3 --tries=1 --timeout=1500
```

Replace `database` and `custom-module-updates` with the actual connection and queue
from `config/queue.php`. Configure a process supervisor to restart the worker after
exit or cache-clear restarts, and run it as the FreeScout file owner. The worker's
CLI PHP must enable PCNTL asynchronous signals and alarms; the job validates these
functions and enforces its own 1500-second deadline, even outside daemon mode.
The status lease is 1800 seconds. A worker killed before it can report failure
expires through that lease; any surviving artisan child still holds deployment
locks and a recovery journal, so it cannot race another filesystem upgrade.

After each upgrade job returns, it sets Laravel's active worker `shouldQuit` flag.
Laravel acknowledges the job before exiting its daemon loop, and the configured
supervisor then starts a fresh PHP process. This also applies after failures that
may have left new module code installed, preventing later jobs from reusing old
module class definitions. A deadline exit already terminates the worker directly.
