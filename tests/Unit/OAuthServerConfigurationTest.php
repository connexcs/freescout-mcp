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
}
