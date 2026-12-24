<?php

namespace Modules\McpServer\Repositories;

use App\Conversation;
use App\Customer;
use App\Folder;
use App\Mailbox;
use App\Thread;
use App\User;
use Mcp\Exception\ToolCallException;
use Modules\McpServer\Contracts\MutationRepository;
use Modules\McpServer\Security\McpRequestContext;
use Modules\McpServer\Support\KeysetScan;

final class FreeScoutMutationRepository implements MutationRepository
{
    private $context;

    public function __construct(McpRequestContext $context)
    {
        $this->context = $context;
    }

    public function addNote(int $ticketId, string $body): array
    {
        $conversation = $this->authorizedConversation($ticketId);
        $before = (int) Thread::where('conversation_id', $conversation->id)->max('id');
        $conversation->createUserThread($this->user(), $this->plainTextHtml($body), ['type' => Thread::TYPE_NOTE]);
        $thread = Thread::where('conversation_id', $conversation->id)
            ->where('id', '>', $before)
            ->where('type', Thread::TYPE_NOTE)
            ->where('created_by_user_id', $this->user()->id)
            ->where('body', $this->plainTextHtml($body))
            ->orderBy('id', 'desc')
            ->first();
        if (null === $thread) {
            throw new \RuntimeException('FreeScout did not create the note thread.');
        }

        return ['ticket_id' => (int) $conversation->id, 'thread_id' => (int) $thread->id, 'created' => true];
    }

    public function updateTicket(int $ticketId, ?string $status, ?int $assigneeId): array
    {
        $conversation = $this->authorizedConversation($ticketId);
        $changed = [];
        $statusId = $this->statusId($status);

        if (null !== $statusId && (int) $conversation->status === $statusId) {
            throw new ToolCallException('Status already set.');
        }

        if (null !== $assigneeId) {
            $normalized = -1 === $assigneeId ? null : $assigneeId;
            $currentAssignee = null === $conversation->user_id ? null : (int) $conversation->user_id;
            if ($currentAssignee === $normalized) {
                throw new ToolCallException('Assignee already set.');
            }
            if (-1 !== $assigneeId && !$conversation->mailbox->userHasAccess($assigneeId)) {
                throw new ToolCallException('Assignee is not available for this mailbox.');
            }
        }

        if (null !== $statusId) {
            $conversation->changeStatus($statusId, $this->user());
            $changed['status'] = $status;
            $conversation->refresh();
        }
        if (null !== $assigneeId) {
            $conversation->changeUser($assigneeId, $this->user());
            $changed['assignee_id'] = -1 === $assigneeId ? null : $assigneeId;
            $conversation->refresh();
        }

        return [
            'ticket_id' => (int) $conversation->id,
            'status' => Conversation::$statuses[(int) $conversation->status] ?? (string) $conversation->status,
            'assignee_id' => null === $conversation->user_id ? null : (int) $conversation->user_id,
            'changed' => $changed,
        ];
    }

    public function createDraftReply(int $ticketId, string $body, ?array $cc, ?array $bcc, ?array $to = null, string $bodyFormat = 'plain', ?int $authorUserId = null): array
    {
        $conversation = $this->authorizedConversation($ticketId);
        $user = $this->draftAuthor($authorUserId, $conversation->mailbox);
        if (!$user->can('update', $conversation)) {
            throw new ToolCallException('Draft author cannot access this ticket.');
        }
        $this->assertRecipientsAllowed($conversation, array_merge($to ?? [], $cc ?? [], $bcc ?? []));
        $outbound = Thread::where('conversation_id', $ticketId)->where('state', Thread::STATE_PUBLISHED)
            ->where('type', Thread::TYPE_MESSAGE)->where('source_via', Thread::PERSON_USER)
            ->whereNotNull('to')->where('to', '!=', '[]')->where('to', '!=', '')
            ->orderBy('id', 'desc')->first();
        $inheritedTo = $outbound ? $outbound->getToArray() : (trim((string) $conversation->customer_email) !== '' ? [$conversation->customer_email] : []);
        if ('markdown' === $bodyFormat && !($to ?? $inheritedTo)) {
            throw new ToolCallException('Markdown drafts require a recipient. Provide at least one address in to.');
        }
        $recipients = \Modules\McpServer\Support\DraftRecipients::resolve($to, $cc, $bcc, [
            'to' => $inheritedTo,
            'cc' => \Schema::hasColumn('conversations', 'cc') ? $conversation->getCcArray() : ($outbound ? $outbound->getCcArray() : []),
            'bcc' => \Schema::hasColumn('conversations', 'bcc') ? $conversation->getBccArray() : ($outbound ? $outbound->getBccArray() : []),
        ]);
        $html = \Modules\McpServer\Support\DraftBody::render($body, $bodyFormat);
        // Use the same sanitizer as the FreeScout editor, after safe Markdown rendering.
        if ('markdown' === $bodyFormat) { $html = \Helper::purifyHtml($html); }

        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->user_id = $user->id;
        $thread->type = Thread::TYPE_MESSAGE;
        $thread->state = Thread::STATE_DRAFT;
        $thread->source_via = Thread::PERSON_USER;
        $thread->source_type = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id = $conversation->customer_id;
        $thread->created_by_user_id = $user->id;
        $thread->body = $html;
        $thread->setTo($recipients['to']);
        $thread->setCc($recipients['cc']);
        $thread->setBcc($recipients['bcc']);
        $thread->save();

        if (!$conversation->addToFolder(Folder::TYPE_DRAFTS)) {
            throw new \RuntimeException('FreeScout Drafts folder is unavailable.');
        }
        $conversation->mailbox->updateFoldersCounters(Folder::TYPE_DRAFTS);
        event(new \App\Events\UserCreatedThreadDraft($conversation, $thread));

        return [
            'ticket_id' => (int) $conversation->id,
            'thread_id' => (int) $thread->id,
            'state' => 'draft',
            'sent' => false,
        ];
    }

    public function sendReply(int $ticketId, string $body, array $cc, array $bcc, ?string $status): array
    {
        $conversation = $this->authorizedConversation($ticketId);
        $user = $this->user();
        if ('' === trim((string) $conversation->customer_email)) {
            throw new ToolCallException('Ticket has no reply recipient.');
        }
        $this->assertRecipientsAllowed($conversation, array_merge($cc, $bcc));

        $customer = $conversation->customer;
        if (null === $customer) {
            $customer = Customer::getByEmail($conversation->customer_email);
            if (null === $customer) {
                $customer = Customer::create($conversation->customer_email);
            }
            $conversation->customer_id = $customer->id;
            $conversation->setRelation('customer', $customer);
        }

        $statusId = $this->statusId($status) ?? Conversation::STATUS_PENDING;
        $prevStatus = (int) $conversation->status;
        $wasClosed = $conversation->isClosed();
        $statusChanged = $prevStatus !== $statusId;
        $now = date('Y-m-d H:i:s');

        $conversation->status = $statusId;
        if ($statusChanged && $conversation->isClosed()) {
            $conversation->closed_by_user_id = $user->id;
            $conversation->closed_at = $now;
        } elseif ($statusChanged && $wasClosed) {
            $conversation->closed_by_user_id = null;
            $conversation->closed_at = null;
        }
        $conversation->state = Conversation::STATE_PUBLISHED;
        $conversation->setCc($cc);
        $conversation->setBcc($bcc);
        $conversation->last_reply_at = $now;
        $conversation->last_reply_from = Conversation::PERSON_USER;
        $conversation->user_updated_at = $now;
        $conversation->setPreview($this->plainTextHtml($body));
        $conversation->updateFolder();
        $conversation->save();

        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type = Thread::TYPE_MESSAGE;
        $thread->source_via = Thread::PERSON_USER;
        $thread->source_type = Thread::SOURCE_TYPE_WEB;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->customer_id = $customer->id;
        $thread->user_id = $conversation->user_id;
        $thread->status = $statusId;
        $thread->created_by_user_id = $user->id;
        $thread->body = $this->plainTextHtml($body);
        $thread->setTo($conversation->customer_email);
        $thread->setCc($cc);
        $thread->setBcc($bcc);
        $thread->save();

        $this->fireSendReplySaveHook($conversation, $body, $cc, $bcc, $statusId, false);
        if ($statusChanged) {
            event(new \App\Events\ConversationStatusChanged($conversation));
            \Eventy::action('conversation.status_changed', $conversation, $user, true, $prevStatus);
        }

        $conversation->mailbox->updateFoldersCounters();
        $this->scheduleCustomerVisibleDelivery($conversation, $thread, false);
        $conversation->refresh();

        return [
            'ticket_id' => (int) $conversation->id,
            'thread_id' => (int) $thread->id,
            'state' => 'published',
            'sent' => false,
            'delivery_state' => 'scheduled',
            'status' => Conversation::$statuses[(int) $conversation->status] ?? (string) $conversation->status,
        ];
    }

    public function createTicket(int $mailboxId, string $subject, ?int $customerId, ?string $customerEmail, string $body, ?int $assigneeId, ?string $status, bool $draft = false, ?int $authorUserId = null): array
    {
        $mailbox = Mailbox::find($mailboxId);
        if (null === $mailbox || !$this->user()->can('view', $mailbox)) {
            throw new ToolCallException('Mailbox not found.');
        }

        $author = $draft ? $this->draftAuthor($authorUserId, $mailbox) : $this->user();
        $customer = null;
        if (null !== $customerId) {
            $customer = $this->authorizedCustomer($customerId);
            if (null === $customer) {
                throw new ToolCallException('Customer not found.');
            }
            if (null !== $customerEmail && !in_array(mb_strtolower($customerEmail), array_map('mb_strtolower', $customer->emails->pluck('email')->all()), true)) {
                throw new ToolCallException('Customer email does not belong to customer.');
            }
            $customerEmail = $customerEmail ?: $customer->getMainEmail();
        } else {
            if (null === $customerEmail) {
                throw new ToolCallException('Provide customer_id or customer_email.');
            }
            $customer = Customer::getByEmail($customerEmail);
            if (null === $customer) {
                if ($this->recipientsRestricted()) {
                    throw new ToolCallException(\Modules\McpServer\Support\RecipientRestriction::UNKNOWN_CUSTOMER);
                }
                $customer = Customer::create($customerEmail);
            } else {
                $customer = $this->authorizedCustomer((int) $customer->id);
                if (null === $customer) {
                    // Same error as an unknown address, so restriction does not reveal hidden customers.
                    throw new ToolCallException($this->recipientsRestricted() ? \Modules\McpServer\Support\RecipientRestriction::UNKNOWN_CUSTOMER : 'Customer not found.');
                }
            }
        }
        if (!$customer || !$customerEmail) {
            throw new ToolCallException('Customer not found.');
        }

        if (null !== $assigneeId && -1 !== $assigneeId && !$mailbox->userHasAccess($assigneeId)) {
            throw new ToolCallException('Assignee is not available for this mailbox.');
        }

        $statusId = $this->statusId($status) ?? Conversation::STATUS_PENDING;
        $now = date('Y-m-d H:i:s');
        $conversation = new Conversation();
        $conversation->type = Conversation::TYPE_EMAIL;
        $conversation->subject = $subject;
        $conversation->mailbox_id = $mailbox->id;
        $conversation->customer_id = $customer->id;
        $conversation->customer_email = $customerEmail;
        $conversation->user_id = (null === $assigneeId || -1 === $assigneeId) ? null : $assigneeId;
        $conversation->status = $statusId;
        if (!$draft && Conversation::STATUS_CLOSED === $statusId) {
            $conversation->closed_by_user_id = $this->user()->id;
            $conversation->closed_at = $now;
        }
        $conversation->state = $draft ? Conversation::STATE_DRAFT : Conversation::STATE_PUBLISHED;
        $conversation->source_via = Conversation::PERSON_USER;
        $conversation->source_type = Conversation::SOURCE_TYPE_WEB;
        $conversation->created_by_user_id = $author->id;
        if (!$draft) {
            $conversation->last_reply_at = $now;
            $conversation->last_reply_from = Conversation::PERSON_USER;
            $conversation->user_updated_at = $now;
            $conversation->setPreview($this->plainTextHtml($body));
        }
        $conversation->updateFolder();
        $conversation->save();

        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type = Thread::TYPE_MESSAGE;
        $thread->source_via = Thread::PERSON_USER;
        $thread->source_type = Thread::SOURCE_TYPE_WEB;
        $thread->state = $draft ? Thread::STATE_DRAFT : Thread::STATE_PUBLISHED;
        $thread->first = true;
        $thread->customer_id = $customer->id;
        $thread->user_id = $draft ? $author->id : $conversation->user_id;
        $thread->status = $statusId;
        $thread->created_by_user_id = $author->id;
        $thread->body = $this->plainTextHtml($body);
        $thread->setTo($customerEmail);
        $thread->save();

        if ($draft) {
            if (!$conversation->addToFolder(Folder::TYPE_DRAFTS)) {
                throw new \RuntimeException('FreeScout Drafts folder is unavailable.');
            }
            $conversation->mailbox->updateFoldersCounters(Folder::TYPE_DRAFTS);
            event(new \App\Events\UserCreatedConversationDraft($conversation, $thread));
        } else {
            $this->fireSendReplySaveHook($conversation, $body, [], [], $statusId, true);
            $conversation->mailbox->updateFoldersCounters();
            $this->scheduleCustomerVisibleDelivery($conversation, $thread, true);
        }
        $conversation->refresh();

        return [
            'ticket_id' => (int) $conversation->id,
            'number' => (int) $conversation->number,
            'thread_id' => (int) $thread->id,
            'created' => true,
            'sent' => false,
            'state' => $draft ? 'draft' : 'published',
            'delivery_state' => $draft ? 'not_scheduled' : 'scheduled',
            'status' => Conversation::$statuses[(int) $conversation->status] ?? (string) $conversation->status,
        ];
    }

    public function tagsAvailable(): bool
    {
        return \Schema::hasTable('tags') && \Schema::hasTable('conversation_tag')
            && \Schema::hasColumn('tags', 'id') && \Schema::hasColumn('tags', 'name')
            && \Schema::hasColumn('conversation_tag', 'conversation_id') && \Schema::hasColumn('conversation_tag', 'tag_id');
    }

    public function setTicketTags(int $ticketId, array $tags, string $action = 'replace', bool $createMissing = false): array
    {
        if ('mysql' === \DB::connection()->getDriverName()) {
            $freshExecutorTransaction = $this->context->consumeFreshMysqlTagTransaction();
            if (\DB::transactionLevel() > 0 && !$freshExecutorTransaction) {
                throw new ToolCallException(\Modules\McpServer\Support\TagEdit::OWN_TRANSACTION_REQUIRED);
            }
        }
        return \DB::transaction(function () use ($ticketId, $tags, $action, $createMissing) {
            if ('pgsql' === \DB::connection()->getDriverName() && 'read committed' !== \DB::selectOne('SHOW transaction_isolation')->transaction_isolation) {
                throw new ToolCallException(\Modules\McpServer\Support\TagEdit::READ_COMMITTED_REQUIRED);
            }
            $normalized = \Modules\McpServer\Support\TagEdit::names($tags, $action);
            if ($createMissing && (!$this->user()->isAdmin() || !config('mcpserver.tag_creation_enabled', false))) {
                throw new ToolCallException(\Modules\McpServer\Support\TagEdit::CREATION_DENIED);
            }
            if ($createMissing) {
                // A pre-existing singleton row serializes cross-ticket MCP tag creation, even
                // on PostgreSQL where locking an absent tag cannot prevent another insert.
                if (!\Schema::hasTable('mcpserver_tag_locks') || !\DB::table('mcpserver_tag_locks')->where('id', 1)->lockForUpdate()->first()) {
                    throw new ToolCallException(\Modules\McpServer\Support\TagEdit::MIGRATION_REQUIRED);
                }
            }
            // Every MCP tag edit locks the conversation before reading its current assignments.
            $conversation = $this->authorizedConversation($ticketId);
            if (!$this->tagsAvailable()) { throw new ToolCallException('Tags module is unavailable.'); }
            $assignedTags = $this->assignedTagsByNormalizedName((int) $conversation->id, $normalized);
            $unassignedNames = array_values(array_filter($normalized, function ($name) use ($assignedTags) {
                return !isset($assignedTags[\Modules\McpServer\Support\TagEdit::key($name)]);
            }));
            $existingTags = 'remove' === $action || !$unassignedNames ? [] : $this->tagsByNormalizedName($unassignedNames);
            $tagIds = [];
            foreach ($normalized as $name) {
                $key = \Modules\McpServer\Support\TagEdit::key($name);
                $assigned = $assignedTags[$key] ?? [];
                if ('remove' === $action) {
                    // Legacy case-sensitive catalogues can contain several equivalent rows.
                    foreach ($assigned as $tag) { $tagIds[] = (int) $tag->id; }
                    continue;
                }
                // Preserve an existing assignment before choosing a global equivalent.
                $existing = $assigned[0] ?? $existingTags[$key] ?? null;
                if (!$existing) {
                    if (!$createMissing) { throw new ToolCallException('Unknown tag: '.$name.'.'); }
                    $attributes = ['name' => $name];
                    if (\Schema::hasColumn('tags', 'counter')) { $attributes['counter'] = 0; }
                    foreach (['created_at', 'updated_at'] as $column) {
                        if (\Schema::hasColumn('tags', $column)) { $attributes[$column] = date('Y-m-d H:i:s'); }
                    }
                    $tagIds[] = (int) \DB::table('tags')->insertGetId($attributes);
                } else {
                    if (!$this->tagVisibleToUser((int) $existing->id)) {
                        throw new ToolCallException('Unknown tag: '.$name.'.');
                    }
                    $tagIds[] = (int) $existing->id;
                }
            }
            $current = \DB::table('conversation_tag')->where('conversation_id', $conversation->id)->pluck('tag_id')->map(function ($id) { return (int) $id; })->all();
            $tagIds = \Modules\McpServer\Support\TagEdit::ids($current, $tagIds, $action);
            $add = array_values(array_diff($tagIds, $current));
            $remove = array_values(array_diff($current, $tagIds));

            foreach ($remove as $tagId) {
                \DB::table('conversation_tag')->where('conversation_id', $conversation->id)->where('tag_id', $tagId)->delete();
                if (\Schema::hasColumn('tags', 'counter')) {
                    \DB::table('tags')->where('id', $tagId)->where('counter', '>', 0)->decrement('counter');
                }
            }
            foreach ($add as $tagId) {
                \DB::table('conversation_tag')->insert(['conversation_id' => $conversation->id, 'tag_id' => $tagId]);
                if (\Schema::hasColumn('tags', 'counter')) {
                    \DB::table('tags')->where('id', $tagId)->increment('counter');
                }
            }

            if ($add || $remove) { \Eventy::action('conversation.tags_changed', $conversation, $tagIds, $current, $this->user()); }

            return [
                'ticket_id' => (int) $conversation->id,
                'tags' => \DB::table('tags')->whereIn('id', $tagIds)->orderBy('name')->get(['id', 'name'])->map(function ($tag) {
                    return ['id' => (int) $tag->id, 'name' => (string) $tag->name];
                })->all(),
            ];
        });
    }

    /** All assigned equivalents, ordered by ID; removal must not leave legacy variants. */
    private function assignedTagsByNormalizedName(int $ticketId, array $names): array
    {
        $wanted = [];
        foreach ($names as $name) { $wanted[\Modules\McpServer\Support\TagEdit::key($name)] = true; }
        $found = []; $after = 0;
        while ($wanted) {
            $rows = \DB::table('tags')->join('conversation_tag', 'conversation_tag.tag_id', '=', 'tags.id')
                ->where('conversation_tag.conversation_id', $ticketId)->where('tags.id', '>', $after)
                ->orderBy('tags.id')->limit(200)->get(['tags.id', 'tags.name']);
            foreach ($rows as $row) {
                $key = \Modules\McpServer\Support\TagEdit::key((string) $row->name);
                if (isset($wanted[$key])) { $found[$key][] = $row; }
                $after = (int) $row->id;
            }
            if (count($rows) < 200) { break; }
        }
        return $found;
    }

    /** Match using the same Unicode normalization as validation, independent of DB collation. */
    private function tagsByNormalizedName(array $names): array
    {
        $wanted = [];
        foreach ($names as $name) { $wanted[\Modules\McpServer\Support\TagEdit::key($name)] = true; }
        $found = []; $visibility = [];
        $match = function ($rows) use (&$wanted, &$found, &$visibility) {
            $unchecked = [];
            foreach ($rows as $row) {
                $key = \Modules\McpServer\Support\TagEdit::key((string) $row->name);
                $id = (int) $row->id;
                if (isset($wanted[$key]) && !array_key_exists($id, $visibility)) { $unchecked[] = $id; }
            }
            $visible = $this->visibleTagIds($unchecked);
            foreach ($unchecked as $id) { $visibility[$id] = isset($visible[$id]); }
            foreach ($rows as $row) {
                $key = \Modules\McpServer\Support\TagEdit::key((string) $row->name);
                if (!isset($wanted[$key])) { continue; }
                // Hidden rows remain existing names, but cannot mask visible equivalents.
                $found[$key] = $found[$key] ?? $row;
                if ($visibility[(int) $row->id]) { $found[$key] = $row; unset($wanted[$key]); }
            }
        };
        // The native name index resolves exact names and case variants on common CI collations.
        $match(\DB::table('tags')->whereIn('name', $names)->orderBy('id')->limit(count($names))->get(['id', 'name']));
        $after = 0; $scanned = 0;
        $maximum = max(200, min(10000, (int) config('mcpserver.tag_lookup_scan_limit', 2000)));
        while ($wanted && $scanned < $maximum) {
            $size = min(200, $maximum - $scanned);
            $rows = \DB::table('tags')->where('id', '>', $after)->orderBy('id')->limit($size)->get(['id', 'name']);
            $scanned += count($rows);
            $match($rows);
            foreach ($rows as $row) { $after = (int) $row->id; }
            if (count($rows) < $size) { break; }
        }
        if ($wanted && $scanned >= $maximum && \DB::table('tags')->where('id', '>', $after)->exists()) {
            // An incomplete catalogue must never be mistaken for an absent name.
            throw new ToolCallException(\Modules\McpServer\Support\TagEdit::LOOKUP_LIMIT);
        }
        return $found;
    }

    private function scheduleCustomerVisibleDelivery($conversation, $thread, bool $created): void
    {
        if ($created) {
            event(new \App\Events\UserCreatedConversation($conversation, $thread));
            \Eventy::action('conversation.created_by_user_can_undo', $conversation, $thread);
            \Helper::backgroundAction('conversation.created_by_user', [$conversation, $thread], now()->addSeconds(Conversation::UNDO_TIMOUT));
            return;
        }

        event(new \App\Events\UserReplied($conversation, $thread));
        \Eventy::action('conversation.user_replied_can_undo', $conversation, $thread);
        \Helper::backgroundAction('conversation.user_replied', [$conversation, $thread], now()->addSeconds(Conversation::UNDO_TIMOUT));
    }

    private function fireSendReplySaveHook($conversation, string $body, array $cc, array $bcc, int $statusId, bool $isCreate): void
    {
        $request = \Illuminate\Http\Request::create('/mcp', 'POST', [
            'body' => $body,
            'cc' => $cc,
            'bcc' => $bcc,
            'status' => $statusId,
            'type' => Conversation::TYPE_EMAIL,
            'is_create' => $isCreate ? 1 : 0,
        ]);
        \Eventy::action('conversation.send_reply_save', $conversation, $request);
    }

    /** @return object|null */
    private function authorizedCustomer(int $customerId)
    {
        $customer = Customer::with('emails')->find($customerId);
        if (null === $customer) {
            return null;
        }

        $query = Conversation::query()->where('customer_id', $customerId);
        $this->applyConversationAuthorization($query);

        return $this->anyConversationVisible($query) ? $customer : null;
    }

    /** Stop at the first conversation the native policy allows, loading one batch at a time. */
    private function anyConversationVisible($query): bool
    {
        $rows = KeysetScan::rows(function ($last, int $size) use ($query) {
            $chunk = clone $query;
            if (null !== $last) { $chunk->where('conversations.id', '<', (int) $last->id); }
            return $chunk->orderBy('conversations.id', 'desc')->limit($size)->get();
        });
        foreach ($rows as $conversation) {
            if ($this->user()->can('view', $conversation)) {
                return true;
            }
        }

        return false;
    }

    /** Evaluate one catalogue batch together, retaining native conversation policy checks. */
    private function visibleTagIds(array $tagIds): array
    {
        if (!$tagIds) { return []; }
        $remaining = array_fill_keys($tagIds, true); $visible = [];
        $rows = KeysetScan::rows(function ($last, int $size) use (&$remaining) {
            $query = Conversation::query()
                ->join('conversation_tag as mcp_tag_visibility', 'mcp_tag_visibility.conversation_id', '=', 'conversations.id')
                ->whereIn('mcp_tag_visibility.tag_id', array_keys($remaining))
                ->select('conversations.*', 'mcp_tag_visibility.tag_id as mcp_visibility_tag_id');
            $this->applyConversationAuthorization($query);
            if (null !== $last) {
                // A conversation's tags can span two batches, so the keyset is (conversation, tag).
                $query->where('conversations.id', '<=', (int) $last->id)->where(function ($after) use ($last) {
                    $after->where('conversations.id', '<', (int) $last->id)->orWhere('mcp_tag_visibility.tag_id', '<', (int) $last->mcp_visibility_tag_id);
                });
            }
            return $query->orderBy('conversations.id', 'desc')->orderBy('mcp_tag_visibility.tag_id', 'desc')->limit($size)->get();
        });
        $checkedId = null; $canView = false;
        foreach ($rows as $conversation) {
            $tagId = (int) $conversation->mcp_visibility_tag_id;
            if (!isset($remaining[$tagId])) { continue; }
            // Rows are ordered by conversation, so remembering the last decision is enough.
            if ($checkedId !== (int) $conversation->id) { $checkedId = (int) $conversation->id; $canView = $this->user()->can('view', $conversation); }
            if (!$canView) { continue; }
            $visible[$tagId] = true; unset($remaining[$tagId]);
            if (!$remaining) { break; }
        }
        return $visible;
    }

    private function tagVisibleToUser(int $tagId): bool
    {
        $query = Conversation::query()->whereExists(function ($sub) use ($tagId) {
            $sub->select(\DB::raw(1))
                ->from('conversation_tag')
                ->whereColumn('conversation_tag.conversation_id', 'conversations.id')
                ->where('conversation_tag.tag_id', $tagId);
        });
        $this->applyConversationAuthorization($query);

        return $this->anyConversationVisible($query);
    }

    /** @return object */
    private function authorizedConversation(int $ticketId)
    {
        $conversation = Conversation::with(['mailbox', 'customer.emails'])->where('id', $ticketId)->lockForUpdate()->first();
        if (null === $conversation || !$this->user()->can('update', $conversation)) {
            throw new ToolCallException('Ticket not found.');
        }

        return $conversation;
    }

    private function applyConversationAuthorization($query): void
    {
        $user = $this->user();
        $query->whereIn('mailbox_id', array_map('intval', $user->mailboxesIdsCanView()));
        if (!$user->isAdmin() && $user->canSeeOnlyAssignedConversations()) {
            $query->where(function ($assigned) use ($user) {
                $assigned->where('user_id', $user->id)->orWhere('created_by_user_id', $user->id);
            });
        }
    }

    /** @return object */
    private function user()
    {
        $user = $this->context->user();
        if (null === $user) {
            throw new \LogicException('Mutation attempted without an authenticated user.');
        }

        return $user;
    }

    private function recipientsRestricted(): bool
    {
        return (bool) config('mcpserver.restrict_recipients', false);
    }

    /** @param string[] $requested Addresses supplied by the caller, not inherited ones. */
    private function assertRecipientsAllowed(Conversation $conversation, array $requested): void
    {
        if (!$requested || !$this->recipientsRestricted()) {
            return;
        }
        $known = [[$conversation->customer_email]];
        if (null !== $conversation->customer) {
            $known[] = $conversation->customer->emails->pluck('email')->all();
        }
        if (\Schema::hasColumn('conversations', 'cc')) { $known[] = $conversation->getCcArray(); }
        if (\Schema::hasColumn('conversations', 'bcc')) { $known[] = $conversation->getBccArray(); }
        // Drafts are excluded so that an unsent draft cannot introduce a new recipient.
        // Read in batches and keep only distinct addresses, so a long ticket costs bounded memory.
        $known = array_values(array_unique(array_merge(...$known)));
        Thread::where('conversation_id', $conversation->id)
            ->where('state', Thread::STATE_PUBLISHED)
            ->select(['id', 'to', 'cc', 'bcc'])
            ->chunkById(200, function ($threads) use (&$known) {
                $batch = [$known];
                foreach ($threads as $thread) {
                    $batch[] = $thread->getToArray();
                    $batch[] = $thread->getCcArray();
                    $batch[] = $thread->getBccArray();
                }
                $known = array_values(array_unique(array_merge(...$batch)));
            });
        \Modules\McpServer\Support\RecipientRestriction::assertKnown($requested, $known);
    }

    private function draftAuthor(?int $authorUserId, Mailbox $mailbox): User
    {
        $actor = $this->user();
        if (null === $authorUserId || (int) $actor->id === $authorUserId) {
            return $actor;
        }
        if (!$actor->isAdmin()) {
            throw new ToolCallException('Only administrators can select another draft author.');
        }
        $author = User::find($authorUserId);
        if (!$author || !$author->isActive() || (int) $author->type !== User::TYPE_USER || !$author->can('view', $mailbox)) {
            throw new ToolCallException('Draft author is not available for this mailbox.');
        }

        return $author;
    }

    private function statusId(?string $status): ?int
    {
        if (null === $status) {
            return null;
        }
        $id = array_search($status, Conversation::$statuses, true);
        if (false === $id) {
            throw new ToolCallException('Invalid status.');
        }

        return (int) $id;
    }

    private function plainTextHtml(string $body): string
    {
        return nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
    }
}
