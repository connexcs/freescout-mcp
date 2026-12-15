<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Upgrade\CurlHttpClient;
use Modules\McpServer\Upgrade\UpgradeException;
use PHPUnit\Framework\TestCase;

final class CurlHttpClientTest extends TestCase
{
    /** @dataProvider allowed */
    public function testAllowsGitHubHosts(string $url): void
    {
        self::assertTrue(CurlHttpClient::isAllowedUrl($url));
    }

    public static function allowed(): array
    {
        return [
            ['https://api.github.com/repos/connexcs/freescout-mcp/releases/latest'],
            ['https://github.com/connexcs/freescout-mcp/releases/download/v1.2.0/McpServer-1.2.0.zip'],
            ['https://objects.githubusercontent.com/github-production-release-asset/1?X-Amz=1'],
            ['https://release-assets.githubusercontent.com/x'],
            ['https://GitHub.com:443/x'],
        ];
    }

    /** @dataProvider refused */
    public function testRefusesEverythingElse(string $url): void
    {
        self::assertFalse(CurlHttpClient::isAllowedUrl($url));
    }

    public static function refused(): array
    {
        return [
            'plain http' => ['http://github.com/x'],
            'lookalike suffix' => ['https://github.com.evil.example/x'],
            'lookalike prefix' => ['https://evilgithub.com/x'],
            'bare suffix' => ['https://githubusercontent.com/x'],
            'other host' => ['https://example.com/x'],
            'userinfo' => ['https://user@github.com/x'],
            'odd port' => ['https://github.com:8443/x'],
            'relative' => ['/x'],
            'scheme-less' => ['//github.com/x'],
            'file' => ['file:///etc/passwd'],
            'empty' => [''],
        ];
    }

    /**
     * The client has no transport seam (HTTPS to GitHub only), so this makes one real request to a repository
     * that cannot exist and checks the HTTP status survives as the exception code, which GitHubReleaseSource
     * relies on to explain "no release published yet". Skipped when GitHub cannot be reached.
     */
    public function testHttpStatusIsCarriedAsTheExceptionCode(): void
    {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('The PHP curl extension is not available.');
        }

        try {
            (new CurlHttpClient())->get('https://api.github.com/repos/connexcs/freescout-mcp-no-such-repo-404/releases/latest', 65536);
            self::fail('Expected a 404 from GitHub.');
        } catch (UpgradeException $e) {
            if ($e->getCode() === 0) {
                self::markTestSkipped('GitHub could not be reached: '.$e->getMessage());
            }

            self::assertSame(404, $e->getCode());
            self::assertStringContainsString('failed with HTTP 404', $e->getMessage());
        }
    }
}
