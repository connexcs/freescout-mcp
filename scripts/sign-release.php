<?php

/*
 * Signs a release ZIP: php scripts/sign-release.php build/McpServer-<version>.zip
 *
 * Reads the base64 Ed25519 secret key from RELEASE_SIGNING_KEY and writes the
 * base64 detached signature of the raw ZIP bytes to <zip>.sig.
 */

use Modules\McpServer\Upgrade\ReleaseSignature;

require __DIR__.'/../Upgrade/UpgradeException.php';
require __DIR__.'/../Upgrade/ReleaseSignature.php';

function fail(string $message): void
{
    fwrite(STDERR, '::error::'.$message."\n");
    exit(1);
}

$zip = $argv[1] ?? '';
if (!is_file($zip)) {
    fail('Release archive not found: '.$zip);
}

$trusted = ReleaseSignature::shipped();
$encoded = trim((string) getenv('RELEASE_SIGNING_KEY'));
if ($encoded === '') {
    if ($trusted->isRequired()) {
        fail('RELEASE_SIGNING_KEY is not set, but Upgrade/release-signing-keys.php requires signed releases.');
    }
    fwrite(STDOUT, "::warning::RELEASE_SIGNING_KEY is not set; this release is published without a signature.\n");
    exit(0);
}

if (!function_exists('sodium_crypto_sign_detached')) {
    fail('The PHP sodium extension is required to sign the release.');
}
$secret = base64_decode($encoded, true);
if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    fail('RELEASE_SIGNING_KEY is not a base64 Ed25519 secret key.');
}

$signature = base64_encode(sodium_crypto_sign_detached((string) file_get_contents($zip), $secret))."\n";

// Check with the updater's own code, so a mismatched key fails here and not on every installation.
$public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
try {
    ($trusted->isRequired() ? $trusted : new ReleaseSignature([$public]))->verify($zip, $signature);
} catch (Throwable $e) {
    fail('The new signature does not verify: '.$e->getMessage());
}

if (file_put_contents($zip.'.sig', $signature) !== strlen($signature)) {
    fail('Cannot write '.$zip.'.sig');
}
fwrite(STDOUT, 'Signed '.$zip.' with public key '.$public."\n");
