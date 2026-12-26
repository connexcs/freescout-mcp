<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Security\AuthenticatedPrincipal;
use PHPUnit\Framework\TestCase;

final class AuthenticatedPrincipalTest extends TestCase
{
    public function testOAuthScopesAndAuditIdentityAreSeparatedFromPersonalTokens(): void
    {
        $oauth = new AuthenticatedPrincipal((object) ['id' => 7], (object) ['id' => 3], 'oauth', ['mcp:read']);
        $personal = new AuthenticatedPrincipal((object) ['id' => 7], (object) ['id' => 3]);

        self::assertTrue($oauth->hasScope('mcp:read'));
        self::assertFalse($oauth->hasScope('mcp:write'));
        self::assertSame(4294967299, $oauth->auditTokenId());
        self::assertSame(3, $personal->auditTokenId());
    }

    public function testIdempotencyScopeSurvivesOAuthRefreshWhileAuditIdentityDoesNot(): void
    {
        $first = $this->oauth(3, 3);
        $refreshed = $this->oauth(9, 3);

        self::assertSame(4294967299, $first->idempotencyScopeId());
        self::assertSame($first->idempotencyScopeId(), $refreshed->idempotencyScopeId());
        self::assertSame(4294967305, $refreshed->auditTokenId());
    }

    public function testDifferentOAuthConnectionsHaveDifferentIdempotencyScopes(): void
    {
        self::assertNotSame($this->oauth(9, 3)->idempotencyScopeId(), $this->oauth(10, 5)->idempotencyScopeId());
    }

    public function testOAuthIdempotencyScopeFallsBackToTheAccessToken(): void
    {
        $principal = $this->oauth(9, null);

        self::assertSame($principal->auditTokenId(), $principal->idempotencyScopeId());
    }

    public function testPersonalTokenIdempotencyScopeIsTheTokenId(): void
    {
        $user = (object) ['id' => 7];

        self::assertSame(3, (new AuthenticatedPrincipal($user, (object) ['id' => 3]))->idempotencyScopeId());
        self::assertSame(4, (new AuthenticatedPrincipal($user, (object) ['id' => 4]))->idempotencyScopeId());
    }

    private function oauth(int $tokenId, ?int $connectionTokenId): AuthenticatedPrincipal
    {
        return new AuthenticatedPrincipal((object) ['id' => 7], (object) ['id' => $tokenId], 'oauth', ['mcp:read', 'mcp:write'], $connectionTokenId);
    }
}
