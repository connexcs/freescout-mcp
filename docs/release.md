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
6. Tag the exact commit as `v<version>` and push the tag (for example `git tag v1.1.0 && git push origin v1.1.0`). The `Release` workflow (`.github/workflows/release.yml`) refuses a tag that does not match `version.txt`, reruns `composer check`, builds the ZIP, and publishes `McpServer-<version>.zip`, its `.sha256` and, when [signing](#release-signing) is configured, its `.sig` together as a GitHub Release, with the notes taken from the matching `CHANGELOG.md` section. Do not upload release assets by hand.
7. Install the published ZIP on a staging FreeScout instance before production rollout.

## Release signing

The self-updater verifies a detached Ed25519 signature, `McpServer-<version>.zip.sig`, over the exact bytes of the ZIP. It trusts only the public keys in `Upgrade/release-signing-keys.php` of the version already installed. While that list is empty, updates are checked by checksum only.

The `publish` job signs with the `RELEASE_SIGNING_KEY` Actions secret, using `scripts/sign-release.php`:

| Secret | Key list in the tagged commit | Result |
| --- | --- | --- |
| absent | empty | published unsigned, with a workflow warning |
| absent | has keys | the release fails; installations would refuse it |
| present | empty | signed and published |
| present | has keys | signed and published only if the signature verifies against the list |

### Enable signing

1. On a trusted machine, generate the key pair. This writes the secret key to `release-signing.key` and prints the public key:

   ```bash
   (umask 077 && php -r '$k = sodium_crypto_sign_keypair(); file_put_contents("release-signing.key", base64_encode(sodium_crypto_sign_secretkey($k))); echo base64_encode(sodium_crypto_sign_publickey($k)), "\n";')
   ```

2. Store the secret key with `gh secret set RELEASE_SIGNING_KEY < release-signing.key`, keep an offline backup, and delete the working copy. Never commit it.
3. Add the public key as a string to the list in `Upgrade/release-signing-keys.php` and publish a release containing it. Installations enforce signatures from the update after that one.

To print the public key for a secret key again:

```bash
php -r 'echo base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode(trim(file_get_contents("release-signing.key"))))), "\n";'
```

### Rotate the key

1. Generate a new pair and publish a release that lists both public keys, still signed with the old key.
2. Allow time for installations to update, then replace the `RELEASE_SIGNING_KEY` secret with the new key.
3. Remove the old public key in a later release.

An installation that skipped the release from step 1 does not know the new key and refuses later updates; it needs one [manual upgrade](installation.md). If the old key is compromised, replace the secret immediately, remove the old key from the list, and tell administrators to upgrade manually: installed versions keep trusting the old key until they are replaced.

## Supported upgrade path

Version 1.0.0 supports an in-place upgrade from the 0.2–0.6 development builds. Version 1.1.0 upgrades in place from 1.0.0 and includes the tag-creation lock migration; run the bundled migrations before enabling global tag creation. Apply every bundled migration and replace the complete module directory so obsolete dependencies cannot survive. See [Installation and upgrade](installation.md).
