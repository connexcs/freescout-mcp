<?php

namespace Modules\McpServer\Contracts;

interface MutationRepository
{
    /** @return array<string, mixed> */
    public function addNote(int $ticketId, string $body): array;

    /** @return array<string, mixed> */
    public function updateTicket(int $ticketId, ?string $status, ?int $assigneeId): array;

    /**
     * @param string[]|null $cc Null inherits current recipients; [] clears CC.
     * @param string[]|null $bcc Null inherits current recipients; [] clears BCC.
     * @param string[]|null $to Null inherits the established outbound/customer TO; [] is rejected.
     * @param 'plain'|'markdown' $bodyFormat Plain text remains the default.
     * @return array<string, mixed> Unsent draft metadata.
     */
    public function createDraftReply(int $ticketId, string $body, ?array $cc, ?array $bcc, ?array $to = null, string $bodyFormat = 'plain', ?int $authorUserId = null): array;

    /** @param string[] $cc @param string[] $bcc @return array<string, mixed> */
    public function sendReply(int $ticketId, string $body, array $cc, array $bcc, ?string $status): array;

    /** @return array<string, mixed> */
    public function createTicket(int $mailboxId, string $subject, ?int $customerId, ?string $customerEmail, string $body, ?int $assigneeId, ?string $status, bool $draft = false, ?int $authorUserId = null): array;

    public function tagsAvailable(): bool;

    /** @param string[] $tags @return array<string, mixed> */
    public function setTicketTags(int $ticketId, array $tags, string $action = 'replace', bool $createMissing = false): array;
}
