<?php

namespace Modules\McpServer\Tools;

use Mcp\Exception\ToolCallException;
use Modules\McpServer\Contracts\ReadRepository;
use Modules\McpServer\Support\SearchSince;

final class ReadToolService
{
    private $repository;

    public function __construct(ReadRepository $repository) { $this->repository = $repository; }
    public function tagsAvailable(): bool { return $this->repository->tagsAvailable(); }

    public function getTicket(array $arguments): array
    {
        $ticket = $this->repository->ticket($this->positiveId($arguments, 'ticket_id'));
        if (null === $ticket) { throw new ToolCallException('Ticket not found.'); }
        return ['ticket' => $ticket];
    }

    public function getTicketContext(array $arguments): array
    {
        $ticket = $this->repository->ticket($this->positiveId($arguments, 'ticket_id'));
        if (null === $ticket) { throw new ToolCallException('Ticket not found.'); }
        $threads = $this->repository->ticketThreads((int) $ticket['id'], $this->limit($arguments, 20), null);
        return ['ticket' => $ticket, 'threads' => $threads['items'], 'next_cursor' => $threads['next_cursor']];
    }

    public function getTicketThreads(array $arguments): array
    {
        $id = $this->positiveId($arguments, 'ticket_id');
        if (null === $this->repository->ticket($id)) { throw new ToolCallException('Ticket not found.'); }
        return $this->repository->ticketThreads($id, $this->limit($arguments), $this->cursor($arguments));
    }

    public function analyzeTicket(array $arguments): array
    {
        $id = $this->positiveId($arguments, 'ticket_id');
        if (null === $this->repository->ticket($id)) { throw new ToolCallException('Ticket not found.'); }
        $maximum = filter_var($arguments['max_threads'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if (false === $maximum) { throw new ToolCallException('max_threads must be between 1 and 100.'); }
        $cursor = $this->cursor($arguments); $threads = []; $seen = [];
        do {
            $page = $this->repository->ticketThreads($id, min(25, $maximum - count($threads)), $cursor);
            if (!$page['items'] && null !== $page['next_cursor']) { throw new ToolCallException('Thread pagination did not advance.'); }
            $threads = array_merge($threads, $page['items']);
            $cursor = $page['next_cursor'];
            if (null !== $cursor && isset($seen[$cursor])) { throw new ToolCallException('Thread pagination did not advance.'); }
            if (null !== $cursor) { $seen[$cursor] = true; }
        } while (null !== $cursor && count($threads) < $maximum);
        return (new \Modules\McpServer\Analysis\TicketAnalyzer())->analyze($id, $threads, $cursor);
    }

    public function getTicketTags(array $arguments): array
    {
        $id = $this->positiveId($arguments, 'ticket_id');
        if (null === $this->repository->ticket($id)) { throw new ToolCallException('Ticket not found.'); }
        return ['ticket_id' => $id, 'tags' => $this->repository->ticketTags($id)];
    }

    public function searchTags(array $arguments): array
    {
        return $this->repository->tags($this->shortString($arguments, 'query', 191, false), $this->limit($arguments), $this->cursor($arguments));
    }

    public function searchTickets(array $arguments): array
    {
        $query = $this->shortString($arguments, 'query', 200, false); $filters = [];
        foreach (['mailbox_id', 'customer_id', 'assignee_id'] as $name) { if (isset($arguments[$name])) { $filters[$name] = $this->positiveId($arguments, $name); } }
        if (isset($arguments['status'])) { $filters['status'] = $this->status($arguments['status']); }
        if (isset($arguments['tag'])) { $filters['tag'] = $this->shortString($arguments, 'tag', 191); }
        if (array_key_exists('assignee', $arguments)) {
            if (!in_array($arguments['assignee'], ['any', 'unassigned', 'user'], true)) { throw new ToolCallException('Invalid assignee mode.'); }
            if (('user' === $arguments['assignee']) !== isset($arguments['assignee_id'])) { throw new ToolCallException('assignee_id is required only with assignee=user.'); }
            $filters['assignee'] = $arguments['assignee'];
        }
        if (array_key_exists('state', $arguments)) {
            if (!in_array($arguments['state'], ['published', 'deleted'], true)) { throw new ToolCallException('Invalid state.'); }
            $filters['state'] = $arguments['state'];
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach (['created_since', 'updated_since'] as $name) {
            if (array_key_exists($name, $arguments)) { $filters[$name] = SearchSince::parse($arguments[$name], $now); }
        }
        if (array_key_exists('page', $arguments)) {
            if (array_key_exists('cursor', $arguments)) { throw new ToolCallException('page and cursor cannot be combined.'); }
            $page = filter_var($arguments['page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (false === $page || $page - 1 > intdiv(PHP_INT_MAX, $this->limit($arguments))) { throw new ToolCallException('page must be positive and its offset must fit a platform integer.'); }
            $filters['page'] = (int) $page;
        }
        return $this->repository->searchTickets($query, $filters, $this->limit($arguments), $this->cursor($arguments));
    }

    public function getMailboxes(array $arguments): array { return $this->repository->mailboxes($this->limit($arguments), $this->cursor($arguments)); }
    public function searchCustomers(array $arguments): array { return $this->repository->customers($this->shortString($arguments, 'query', 200), $this->limit($arguments), $this->cursor($arguments)); }
    public function searchUsers(array $arguments): array { return $this->repository->users($this->shortString($arguments, 'query', 200, false), $this->limit($arguments), $this->cursor($arguments)); }

    private function status($value): string
    {
        if (!is_string($value) || !in_array($value, ['active', 'pending', 'closed', 'spam'], true)) { throw new ToolCallException('Invalid status.'); }
        return $value;
    }

    private function positiveId(array $arguments, string $name): int
    {
        $value = filter_var($arguments[$name] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $value) { throw new ToolCallException($name.' must be a positive integer.'); }
        return (int) $value;
    }

    private function limit(array $arguments, int $default = 25): int
    {
        if (!isset($arguments['limit'])) { return $default; }
        $value = filter_var($arguments['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if (false === $value) { throw new ToolCallException('limit must be between 1 and 100.'); }
        return (int) $value;
    }

    private function cursor(array $arguments): ?string
    {
        if (!isset($arguments['cursor'])) { return null; }
        if (!is_string($arguments['cursor']) || strlen($arguments['cursor']) > 128) { throw new ToolCallException('Invalid pagination cursor.'); }
        return $arguments['cursor'];
    }

    private function shortString(array $arguments, string $name, int $max, bool $required = true): string
    {
        $value = $arguments[$name] ?? '';
        if (!is_string($value) || ($required && '' === trim($value)) || mb_strlen($value) > $max) { throw new ToolCallException($name.' must be '.($required ? 'a non-empty ' : 'a ').'string no longer than '.$max.' characters.'); }
        return trim($value);
    }
}
