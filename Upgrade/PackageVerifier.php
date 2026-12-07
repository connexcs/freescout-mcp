<?php

namespace Modules\McpServer\Upgrade;

/** Checks a downloaded release ZIP before any of it touches the live module. */
final class PackageVerifier
{
    private const MAX_ENTRIES = 20000;
    private const MAX_UNPACKED_BYTES = 200 * 1024 * 1024;

    public function verifyChecksum(string $zipPath, string $checksumFile, string $expectedName): void
    {
        $line = '';
        foreach (preg_split('/\R/', $checksumFile) ?: [] as $candidate) {
            if (trim($candidate) !== '') {
                $line = trim($candidate);

                break;
            }
        }

        if (!preg_match('/\A([0-9a-fA-F]{64})[ \t]+\*?(.+)\z/', $line, $m)) {
            throw new UpgradeException('The checksum file is not in sha256sum format.');
        }
        if (basename(trim($m[2])) !== $expectedName) {
            throw new UpgradeException('The checksum file is for a different archive.');
        }

        $actual = hash_file('sha256', $zipPath);
        if ($actual === false || !hash_equals(strtolower($m[1]), $actual)) {
            throw new UpgradeException('Checksum mismatch: the downloaded archive is not the published one. Nothing was changed.');
        }
    }

    /** @return string the extracted McpServer directory */
    public function extract(string $zipPath, string $destination, string $expectedVersion): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new UpgradeException('The PHP zip extension is required to unpack the release.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new UpgradeException('The downloaded archive is not a valid ZIP file.');
        }

        try {
            $this->assertSafeEntries($zip);

            if (!@mkdir($destination, 0700, true) && !is_dir($destination)) {
                throw new UpgradeException('Cannot create the extraction directory.');
            }
            if (!$zip->extractTo($destination)) {
                throw new UpgradeException('Cannot extract the release archive.');
            }
        } finally {
            $zip->close();
        }

        $root = $destination.'/McpServer';
        $this->assertManifest($root, $expectedVersion);

        return $root;
    }

    private function assertSafeEntries(\ZipArchive $zip): void
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            throw new UpgradeException('The release archive has an unexpected number of entries.');
        }

        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = is_array($stat) ? (string) $stat['name'] : '';

            if ($name === '' || strpos($name, "\0") !== false || strpos($name, '\\') !== false
                || $name[0] === '/' || preg_match('/\A[A-Za-z]:/', $name)
                || in_array('..', explode('/', $name), true)
                || ($name !== 'McpServer/' && strpos($name, 'McpServer/') !== 0)
            ) {
                throw new UpgradeException('The release archive contains an unsafe path; refusing to unpack it.');
            }

            $opsys = null;
            $attributes = null;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes)
                && $opsys === \ZipArchive::OPSYS_UNIX
                && ((($attributes >> 16) & 0170000) === 0120000)
            ) {
                throw new UpgradeException('The release archive contains a symbolic link; refusing to unpack it.');
            }

            $total += (int) $stat['size'];
            if ($total > self::MAX_UNPACKED_BYTES) {
                throw new UpgradeException('The release archive is larger than allowed when unpacked.');
            }
        }
    }

    private function assertManifest(string $root, string $expectedVersion): void
    {
        $manifest = is_file($root.'/module.json') ? json_decode((string) file_get_contents($root.'/module.json'), true) : null;
        if (!is_array($manifest) || ($manifest['alias'] ?? null) !== 'mcpserver') {
            throw new UpgradeException('The archive is not the MCP Server module (module.json alias mismatch).');
        }
        if (($manifest['version'] ?? null) !== $expectedVersion) {
            throw new UpgradeException('The archive version does not match the release ('.$expectedVersion.').');
        }
        if (!is_file($root.'/vendor/autoload.php') || !is_dir($root.'/Public')) {
            throw new UpgradeException('The archive is incomplete (vendor/autoload.php or Public/ missing).');
        }
    }
}
