<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\FakeHttpClient;
use Modules\McpServer\Upgrade\GitHubReleaseSource;
use Modules\McpServer\Upgrade\UpgradeException;
use PHPUnit\Framework\TestCase;

final class GitHubReleaseSourceTest extends TestCase
{
    private const BASE = 'https://github.com/connexcs/freescout-mcp/releases/download/v1.2.0/';

    /** @return array<string, mixed> */
    private function release(array $override = []): array
    {
        return array_merge([
            'tag_name' => 'v1.2.0',
            'draft' => false,
            'prerelease' => false,
            'body' => "Notes\n- thing",
            'assets' => [
                ['name' => 'McpServer-1.2.0.zip', 'browser_download_url' => self::BASE.'McpServer-1.2.0.zip'],
                ['name' => 'McpServer-1.2.0.zip.sha256', 'browser_download_url' => self::BASE.'McpServer-1.2.0.zip.sha256'],
            ],
        ], $override);
    }

    public function testParsesAValidRelease(): void
    {
        $release = (new GitHubReleaseSource(new FakeHttpClient()))->parse($this->release());

        self::assertSame('1.2.0', $release->version);
        self::assertSame('v1.2.0', $release->tag);
        self::assertSame('McpServer-1.2.0.zip', $release->zipName());
        self::assertSame(self::BASE.'McpServer-1.2.0.zip', $release->zipUrl);
        self::assertSame(self::BASE.'McpServer-1.2.0.zip.sha256', $release->checksumUrl);
        self::assertSame('https://github.com/connexcs/freescout-mcp/releases/tag/v1.2.0', $release->pageUrl);
        self::assertStringContainsString('- thing', $release->notes);
    }

    /** @return array<string, mixed> */
    private function signedRelease(string $signatureUrl): array
    {
        $release = $this->release();
        $release['assets'][] = ['name' => 'McpServer-1.2.0.zip.sig', 'browser_download_url' => $signatureUrl];

        return $release;
    }

    public function testSignatureAssetIsOptionalOnlyWhenNotRequired(): void
    {
        self::assertNull((new GitHubReleaseSource(new FakeHttpClient()))->parse($this->release())->signatureUrl);

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage('missing the asset McpServer-1.2.0.zip.sig');
        (new GitHubReleaseSource(new FakeHttpClient(), GitHubReleaseSource::REPOSITORY, true))->parse($this->release());
    }

    public function testReadsTheSignatureAssetUrl(): void
    {
        $url = self::BASE.'McpServer-1.2.0.zip.sig';
        foreach ([false, true] as $required) {
            $source = new GitHubReleaseSource(new FakeHttpClient(), GitHubReleaseSource::REPOSITORY, $required);
            self::assertSame($url, $source->parse($this->signedRelease($url))->signatureUrl);
        }
    }

    public function testRejectsASignatureHostedElsewhere(): void
    {
        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage('not hosted where expected');
        (new GitHubReleaseSource(new FakeHttpClient()))->parse($this->signedRelease('https://evil.example/McpServer-1.2.0.zip.sig'));
    }

    public function testLatestReadsTheLatestReleaseEndpoint(): void
    {
        $http = new FakeHttpClient();
        $http->responses['https://api.github.com/repos/connexcs/freescout-mcp/releases/latest'] = json_encode($this->release());

        self::assertSame('1.2.0', (new GitHubReleaseSource($http))->latest()->version);
    }

    public function testExplainsWhenNoReleaseIsPublishedYet(): void
    {
        $http = new FakeHttpClient();
        $http->statuses['https://api.github.com/repos/connexcs/freescout-mcp/releases/latest'] = 404;

        try {
            (new GitHubReleaseSource($http))->latest();
            self::fail('Expected an UpgradeException.');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('No release has been published yet', $e->getMessage());
            self::assertStringContainsString('tags one', $e->getMessage());
            self::assertStringNotContainsString('HTTP 404', $e->getMessage());
        }
    }

    public function testOtherHttpFailuresKeepTheirMessage(): void
    {
        $http = new FakeHttpClient();
        $http->statuses['https://api.github.com/repos/connexcs/freescout-mcp/releases/latest'] = 503;

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage('failed with HTTP 503');
        (new GitHubReleaseSource($http))->latest();
    }

    public function testRejectsUnreadableJson(): void
    {
        $http = new FakeHttpClient();
        $http->responses['https://api.github.com/repos/connexcs/freescout-mcp/releases/latest'] = '<html>';

        $this->expectException(UpgradeException::class);
        (new GitHubReleaseSource($http))->latest();
    }

    /** @dataProvider badReleases */
    public function testRejectsUnacceptableReleases(array $override): void
    {
        $this->expectException(UpgradeException::class);
        (new GitHubReleaseSource(new FakeHttpClient()))->parse($this->release($override));
    }

    public static function badReleases(): array
    {
        $base = 'https://github.com/connexcs/freescout-mcp/releases/download/v1.2.0/';
        $zip = ['name' => 'McpServer-1.2.0.zip', 'browser_download_url' => $base.'McpServer-1.2.0.zip'];
        $sum = ['name' => 'McpServer-1.2.0.zip.sha256', 'browser_download_url' => $base.'McpServer-1.2.0.zip.sha256'];

        return [
            'draft' => [['draft' => true]],
            'prerelease' => [['prerelease' => true]],
            'missing flags' => [['draft' => null]],
            'tag without v' => [['tag_name' => '1.2.0']],
            'two part tag' => [['tag_name' => 'v1.2']],
            'prerelease tag' => [['tag_name' => 'v1.2.0-rc1']],
            'no checksum asset' => [['assets' => [$zip]]],
            'no zip asset' => [['assets' => [$sum]]],
            'zip on another host' => [['assets' => [['name' => $zip['name'], 'browser_download_url' => 'https://evil.example/McpServer-1.2.0.zip'], $sum]]],
            'zip from another repo' => [['assets' => [['name' => $zip['name'], 'browser_download_url' => 'https://github.com/other/repo/releases/download/v1.2.0/McpServer-1.2.0.zip'], $sum]]],
            'asset for another tag' => [['assets' => [['name' => $zip['name'], 'browser_download_url' => 'https://github.com/connexcs/freescout-mcp/releases/download/v1.1.0/McpServer-1.2.0.zip'], $sum]]],
        ];
    }
}
