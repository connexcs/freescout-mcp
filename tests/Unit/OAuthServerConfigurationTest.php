<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\OAuth\OAuthServerConfiguration;
use PHPUnit\Framework\TestCase;

final class OAuthServerConfigurationTest extends TestCase
{
    public function testChallengeScopeRequestsWriteOnlyWhenWriteToolsAreEnabled(): void
    {
        $config = new OAuthServerConfiguration();

        self::assertSame('mcp:read mcp:write offline_access', $config->challengeScope(true));
        self::assertSame('mcp:read offline_access', $config->challengeScope(false));
    }

    public function testChallengeScopesAreAllSupported(): void
    {
        $config = new OAuthServerConfiguration();

        foreach ([true, false] as $enabled) {
            $scopes = explode(' ', $config->challengeScope($enabled));
            self::assertSame([], array_diff($scopes, $config->supportedScopes()));
        }
    }
}
