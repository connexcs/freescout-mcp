<?php

namespace Modules\McpServer\Tests\Support;

use Modules\McpServer\Contracts\MutationRepository;

final class FakeMutationRepository implements MutationRepository
{
    public $calls = [];
    /** @var \Throwable|null Thrown by recipient-setting operations. */
    public $recipientFailure;

    public function addNote(int $ticketId, string $body): array
    {
        $this->calls[] = ['note', $ticketId, $body];
        return ['ticket_id' => $ticketId, 'thread_id' => 10];
    }

    public function updateTicket(int $ticketId, ?string $status, ?int $assigneeId): array
    {
        $this->calls[] = ['update', $ticketId, $status, $assigneeId];
        return ['ticket_id' => $ticketId, 'status' => $status, 'assignee_id' => $assigneeId];
    }

    public function createDraftReply(int $ticketId, string $body, ?array $cc, ?array $bcc, ?array $to = null, string $bodyFormat = 'plain', ?int $authorUserId = null): array
    {
        $this->calls[] = ['draft', $ticketId, $body, $cc, $bcc, $to, $bodyFormat];
        if (null !== $this->recipientFailure) { throw $this->recipientFailure; }
        return ['ticket_id' => $ticketId, 'thread_id' => 11, 'sent' => false];
    }

    public function sendReply(int $ticketId, string $body, array $cc, array $bcc, ?string $status): array
    {
        $this->calls[] = ['send', $ticketId, $body, $cc, $bcc, $status];
        if (null !== $this->recipientFailure) { throw $this->recipientFailure; }
        return ['ticket_id' => $ticketId, 'thread_id' => 12, 'state' => 'published', 'sent' => false, 'delivery_state' => 'scheduled', 'status' => $status ?? 'pending'];
    }

    public function createTicket(int $mailboxId, string $subject, ?int $customerId, ?string $customerEmail, string $body, ?int $assigneeId, ?string $status, bool $draft = false, ?int $authorUserId = null): array
    {
        $this->calls[] = ['create', $mailboxId, $subject, $customerId, $customerEmail, $body, $assigneeId, $status, $draft, $authorUserId];
        if (null !== $this->recipientFailure) { throw $this->recipientFailure; }
        return ['ticket_id' => 20, 'number' => 10020, 'thread_id' => 21, 'created' => true, 'sent' => false, 'delivery_state' => $draft ? 'not_scheduled' : 'scheduled', 'status' => $status ?? 'pending'];
    }

    public function tagsAvailable(): bool
    {
        return true;
    }

    public function setTicketTags(int $ticketId, array $tags, string $action = 'replace', bool $createMissing = false): array
    {
        $this->calls[] = ['tags', $ticketId, $tags, $action, $createMissing];
        return ['ticket_id' => $ticketId, 'tags' => array_map(function ($name, $index) {
            return ['id' => $index + 1, 'name' => $name];
        }, $tags, array_keys($tags))];
    }
}
