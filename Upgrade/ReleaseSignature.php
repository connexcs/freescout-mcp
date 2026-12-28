<?php

namespace Modules\McpServer\Upgrade;

/**
 * Verifies the detached Ed25519 signature of a release ZIP against the public
 * keys shipped in the installed module. Unlike the checksum, this trust anchor
 * is not hosted with the release it vouches for.
 */
final class ReleaseSignature
{
    /** A base64 signature is 88 bytes; anything much longer is not a signature file. */
    public const MAX_FILE_BYTES = 1024;

    private $trustedKeys;

    /** @param list<string> $trustedKeys base64 Ed25519 public keys; empty means signatures are not enforced */
    public function __construct(array $trustedKeys)
    {
        $this->trustedKeys = $trustedKeys;
    }

    public static function shipped(): self
    {
        return new self(require __DIR__.'/release-signing-keys.php');
    }

    public function isRequired(): bool
    {
        return $this->trustedKeys !== [];
    }

    /** @param string $signatureFile contents of the .sig asset: the base64 signature of the raw ZIP bytes */
    public function verify(string $zipPath, string $signatureFile): void
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new UpgradeException('The PHP sodium extension is required to verify the release signature. Nothing was changed.');
        }

        $keys = [];
        foreach ($this->trustedKeys as $encoded) {
            $key = is_string($encoded) ? base64_decode($encoded, true) : false;
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new UpgradeException('The trusted release signing keys are malformed. Nothing was changed.');
            }
            $keys[] = $key;
        }

        $signature = base64_decode(trim($signatureFile), true);
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new UpgradeException('The release signature file is malformed. Nothing was changed.');
        }

        $archive = file_get_contents($zipPath);
        if ($archive === false) {
            throw new UpgradeException('Cannot read the downloaded archive to verify its signature.');
        }

        foreach ($keys as $key) {
            if (sodium_crypto_sign_verify_detached($signature, $archive, $key)) {
                return;
            }
        }

        throw new UpgradeException('Signature mismatch: the downloaded archive was not signed by a trusted release key. Nothing was changed.');
    }
}
