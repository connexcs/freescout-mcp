<?php

namespace Modules\McpServer\Security;

final class McpRequestContext
{
    /** @var AuthenticatedPrincipal|null */
    private $principal;

    private $freshMysqlTagTransaction = false;

    public function set(AuthenticatedPrincipal $principal): void
    {
        $this->freshMysqlTagTransaction = false;
        $this->principal = $principal;
    }

    public function clear(): void
    {
        $this->freshMysqlTagTransaction = false;
        $this->principal = null;
    }

    /** @internal Allow one repository call from the executor's fresh transaction. */
    public function allowFreshMysqlTagTransaction(): void
    {
        $this->freshMysqlTagTransaction = true;
    }

    /** @internal Consume the permission before any repository reads or hooks. */
    public function consumeFreshMysqlTagTransaction(): bool
    {
        $allowed = $this->freshMysqlTagTransaction;
        $this->freshMysqlTagTransaction = false;
        return $allowed;
    }

    public function principal(): ?AuthenticatedPrincipal
    {
        return $this->principal;
    }

    /** @return object|null */
    public function user()
    {
        return null === $this->principal ? null : $this->principal->user;
    }

    /** @return object|null */
    public function token()
    {
        return null === $this->principal ? null : $this->principal->token;
    }
}
