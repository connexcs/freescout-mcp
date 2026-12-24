# Release process

## Release gates

From a clean checkout with the supported PHP and Node versions:

```bash
composer install --no-interaction --prefer-dist
composer check
composer interop-inspector
scripts/build-release.sh
```

`composer check` validates Composer metadata, known dependency advisories, PHP syntax, unit/protocol tests, documentation links/version consistency, and client configuration fixtures. Inspector is separate because it downloads the pinned Node package.

The build script installs production dependencies into a clean staging directory, creates `build/McpServer-<version>.zip`, writes its SHA-256 checksum, and validates the archive layout and manifest.

The `Release` workflow also records a build provenance attestation for the ZIP. Check that a downloaded ZIP was built by this repository's workflow with `gh attestation verify McpServer-<version>.zip --repo connexcs/freescout-mcp`; releases published before attestation was added have none.

## Release checklist

1. Update `CHANGELOG.md` and the version in `version.txt`, `module.json`, and `Config/config.php`.
2. Review the latest final MCP specification, official PHP SDK, Codex MCP documentation, Claude Code MCP documentation, and supported FreeScout release.
3. Run the PHP 8.1–8.4 CI matrix, Inspector probe, dependency audit, FreeScout runtime/migration/auth/read/OAuth fixtures, and packaged-install test.
4. Verify the archive contains no tests, development scripts, `.git`, plaintext credentials, or development Composer packages.
5. Merge the release commit to `main` once CI is green.
6. Tag the exact commit as `v<version>` and push the tag (for example `git tag v1.1.0 && git push origin v1.1.0`). The `Release` workflow (`.github/workflows/release.yml`) refuses a tag that does not match `version.txt`, reruns `composer check`, builds the ZIP, and publishes `McpServer-<version>.zip` and its `.sha256` together as a GitHub Release, with the notes taken from the matching `CHANGELOG.md` section. Do not upload release assets by hand.
7. Install the published ZIP on a staging FreeScout instance before production rollout.

## Supported upgrade path

Version 1.0.0 supports an in-place upgrade from the 0.2–0.6 development builds. Version 1.1.0 upgrades in place from 1.0.0 and includes the tag-creation lock migration; run the bundled migrations before enabling global tag creation. Apply every bundled migration and replace the complete module directory so obsolete dependencies cannot survive. See [Installation and upgrade](installation.md).
