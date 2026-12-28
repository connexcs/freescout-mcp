<?php

namespace Modules\McpServer\Upgrade;

/**
 * Reads the latest published (non-draft, non-prerelease) GitHub Release of the
 * pinned repository and accepts it only if it has the exact assets and URLs the
 * release workflow produces.
 */
final class GitHubReleaseSource implements ReleaseSource
{
    public const REPOSITORY = 'connexcs/freescout-mcp';

    private const MAX_NOTES_CHARS = 4000;

    private $http;
    private $repository;
    private $signatureRequired;

    public function __construct(HttpClient $http, string $repository = self::REPOSITORY, bool $signatureRequired = false)
    {
        $this->http = $http;
        $this->repository = $repository;
        $this->signatureRequired = $signatureRequired;
    }

    public function latest(): Release
    {
        try {
            $body = $this->http->get('https://api.github.com/repos/'.$this->repository.'/releases/latest', 1024 * 1024);
        } catch (UpgradeException $e) {
            // GitHub answers 404 for "latest release" until a non-draft, non-prerelease Release exists.
            if ($e->getCode() === 404) {
                throw new UpgradeException(
                    'No release has been published yet for '.$this->repository.'. Updates are installed only from a '
                    .'published GitHub Release (a vX.Y.Z tag whose workflow attaches the module zip and its sha256 '
                    .'checksum), so the check has nothing to compare against until a maintainer tags one.',
                    404,
                    $e
                );
            }

            throw $e;
        }

        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new UpgradeException('GitHub returned an unreadable release description.');
        }

        if (!is_array($data)) {
            throw new UpgradeException('GitHub returned an unreadable release description.');
        }

        return $this->parse($data);
    }

    /** @param array<string, mixed> $data */
    public function parse(array $data): Release
    {
        if (($data['draft'] ?? null) !== false || ($data['prerelease'] ?? null) !== false) {
            throw new UpgradeException('The latest release is a draft or prerelease; refusing to use it.');
        }

        $tag = $data['tag_name'] ?? null;
        if (!is_string($tag) || !preg_match('/\Av(\d+\.\d+\.\d+)\z/', $tag, $m)) {
            throw new UpgradeException('The latest release tag is not a plain vX.Y.Z version.');
        }
        $version = $m[1];

        $urls = [];
        foreach ((array) ($data['assets'] ?? []) as $asset) {
            if (is_array($asset) && is_string($asset['name'] ?? null) && is_string($asset['browser_download_url'] ?? null)) {
                $urls[$asset['name']] = $asset['browser_download_url'];
            }
        }

        $zipName = 'McpServer-'.$version.'.zip';
        $prefix = 'https://github.com/'.$this->repository.'/releases/download/'.$tag.'/';
        $signatureName = $zipName.'.sig';
        $names = [$zipName, $zipName.'.sha256'];
        if ($this->signatureRequired || isset($urls[$signatureName])) {
            $names[] = $signatureName;
        }
        foreach ($names as $name) {
            if (!isset($urls[$name])) {
                throw new UpgradeException('The release is missing the asset '.$name.'.');
            }
            if ($urls[$name] !== $prefix.$name) {
                throw new UpgradeException('The release asset '.$name.' is not hosted where expected.');
            }
        }

        $notes = is_string($data['body'] ?? null) ? $data['body'] : '';
        if (strlen($notes) > self::MAX_NOTES_CHARS) {
            $notes = substr($notes, 0, self::MAX_NOTES_CHARS)."\n[truncated]";
        }

        return new Release(
            $tag,
            $version,
            $urls[$zipName],
            $urls[$zipName.'.sha256'],
            'https://github.com/'.$this->repository.'/releases/tag/'.$tag,
            $notes,
            $urls[$signatureName] ?? null
        );
    }
}
