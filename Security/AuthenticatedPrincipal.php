<?php

namespace Modules\McpServer\Security;

final class AuthenticatedPrincipal
{
    /** @var object */
    public $user;

    /** @var object */
    public $token;
    /** @var string */
    public $credentialType;
    /** @var string[] */
    public $scopes;
    /** @var int|null First access-token ID of the OAuth connection. */
    private $connectionTokenId;

    /** @param object $user @param object $token @param string[] $scopes */
    public function __construct($user, $token, string $credentialType = 'personal', array $scopes = ['mcp:read', 'mcp:write'], ?int $connectionTokenId = null)
    {
        $this->user = $user;
        $this->token = $token;
        $this->credentialType = $credentialType;
        $this->scopes = $scopes;
        $this->connectionTokenId = $connectionTokenId;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function auditTokenId(): int
    {
        $id = (int) $this->token->id;

        return 'oauth' === $this->credentialType ? 4294967296 + $id : $id;
    }

    /** Unlike auditTokenId(), this stays the same when an OAuth access token is refreshed. */
    public function idempotencyScopeId(): int
    {
        if ('oauth' !== $this->credentialType || null === $this->connectionTokenId) {
            return $this->auditTokenId();
        }

        return 4294967296 + $this->connectionTokenId;
    }
}
