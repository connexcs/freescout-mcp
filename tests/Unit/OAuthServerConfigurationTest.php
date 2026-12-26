<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\OAuth\OAuthServerConfiguration;
use PHPUnit\Framework\TestCase;

final class OAuthServerConfigurationTest extends TestCase
{
    public function testChallengeScopeRequestsWriteOnlyWhenWriteToolsAreEnabled(): void
    {
        $config = new OAuthServerConfiguration();

        self::assertSame('mcp:read mcp:write', $config->challengeScope(true));
        self::assertSame('mcp:read', $config->challengeScope(false));
    }

    public function testChallengeScopesAreResourceScopesOnly(): void
    {
        $config = new OAuthServerConfiguration();
        $resourceScopes = ['mcp:read', 'mcp:write'];

        foreach ([true, false] as $enabled) {
            $scopes = explode(' ', $config->challengeScope($enabled));
            self::assertSame([], array_diff($scopes, $resourceScopes));
            self::assertNotContains('offline_access', $scopes);
        }
    }

    /** @dataProvider validIssuers */
    public function testAcceptsHttpsAndLoopbackIssuers(string $issuer): void
    {
        self::assertTrue((new OAuthServerConfiguration())->validIssuer($issuer));
    }

    /** @return array<string, array{string}> */
    public static function validIssuers(): array
    {
        return [
            'https' => ['https://help.example'],
            'https with path and port' => ['https://help.example:8443/support'],
            'http localhost' => ['http://localhost:8080'],
            'http ipv4 loopback' => ['http://127.0.0.1'],
        ];
    }

    /** @dataProvider invalidIssuers */
    public function testRejectsIssuersWithForbiddenComponents(string $issuer): void
    {
        self::assertFalse((new OAuthServerConfiguration())->validIssuer($issuer));
    }

    /** @return array<string, array{string}> */
    public static function invalidIssuers(): array
    {
        return [
            'user only' => ['https://user@help.example'],
            'user and password' => ['https://user:secret@help.example'],
            'query only' => ['https://help.example/?tenant=1'],
            'fragment only' => ['https://help.example/#top'],
            'query and fragment' => ['https://help.example/?a=1#b'],
            'all four' => ['https://user:secret@help.example/?a=1#b'],
            'http on a public host' => ['http://help.example'],
            'no host' => ['/support'],
            'empty' => [''],
        ];
    }
}
