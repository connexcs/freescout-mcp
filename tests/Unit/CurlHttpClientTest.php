<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Upgrade\CurlHttpClient;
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

    public function testHttpStatusIsCarriedAsTheExceptionCode(): void
    {
        $e = CurlHttpClient::statusFailure('api.github.com', 404);

        self::assertSame(404, $e->getCode());
        self::assertSame('Download from api.github.com failed with HTTP 404.', $e->getMessage());
        self::assertSame(503, CurlHttpClient::statusFailure('github.com', 503)->getCode());
    }
}
