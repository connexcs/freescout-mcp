<?php

if (!isset($argv[1])) {
    fwrite(STDERR, "Usage: APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: php scripts/freescout-read-integration.php /path/to/freescout\n");
    exit(2);
}

$root = realpath($argv[1]);
if (false === $root || !is_file($root.'/bootstrap/app.php')) {
    fwrite(STDERR, "The supplied directory is not a FreeScout checkout.\n");
    exit(2);
}

require $root.'/vendor/autoload.php';
require dirname(__DIR__).'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
// FreeScout's pinned Laravel 5.5 dependencies emit PHP 8.4 deprecations that
// its error handler otherwise promotes to exceptions in this test fixture.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_exception_handler(function ($exception) { fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n"); exit(1); });

if (!$app->environment('testing') || 'sqlite' !== config('database.default') || ':memory:' !== config('database.connections.sqlite.database')) {
    fwrite(STDERR, "Refusing to run unless an in-memory SQLite testing database is configured.\n");
    exit(2);
}

$schema = \Schema::connection('sqlite');
$schema->create('users', function ($table) {
    $table->increments('id'); $table->string('first_name')->nullable(); $table->string('last_name')->nullable();
    $table->string('email'); $table->integer('role'); $table->integer('type'); $table->integer('status');
    $table->text('permissions')->nullable(); $table->timestamps();
});
$schema->create('mailboxes', function ($table) {
    $table->increments('id'); $table->string('name'); $table->string('email'); $table->text('meta')->nullable(); $table->timestamps();
});
$schema->create('folders', function ($table) {
    $table->increments('id'); $table->integer('mailbox_id'); $table->integer('user_id')->nullable(); $table->integer('type');
    $table->integer('active_count')->default(0); $table->integer('total_count')->default(0);
});
$schema->create('conversation_folder', function ($table) {
    $table->increments('id'); $table->integer('folder_id'); $table->integer('conversation_id');
});
$schema->create('followers', function ($table) {
    $table->increments('id'); $table->integer('conversation_id'); $table->integer('user_id');
});
$schema->create('polycast_events', function ($table) {
    $table->increments('id'); $table->text('channels'); $table->text('event'); $table->text('payload'); $table->timestamp('created_at')->nullable();
});
$schema->create('mailbox_user', function ($table) {
    $table->increments('id'); $table->integer('mailbox_id'); $table->integer('user_id'); $table->text('access')->nullable();
    $table->boolean('hide')->default(false); $table->boolean('mute')->default(false);
});
$schema->create('customers', function ($table) {
    $table->increments('id'); $table->string('first_name')->nullable(); $table->string('last_name')->nullable();
    $table->string('company')->nullable(); $table->timestamps();
});
$schema->create('emails', function ($table) {
    $table->increments('id'); $table->integer('customer_id'); $table->string('email'); $table->integer('type')->default(1);
});
$schema->create('conversations', function ($table) {
    $table->increments('id'); $table->integer('number'); $table->integer('threads_count')->default(0);
    $table->integer('type')->default(1); $table->integer('status')->default(1); $table->integer('state')->default(2); $table->integer('folder_id')->default(0);
    $table->text('cc')->nullable(); $table->text('bcc')->nullable(); $table->string('subject')->nullable(); $table->string('customer_email')->nullable(); $table->string('preview')->default('');
    $table->boolean('has_attachments')->default(false); $table->integer('mailbox_id'); $table->integer('user_id')->nullable();
    $table->integer('customer_id')->nullable(); $table->integer('created_by_user_id')->nullable();
    $table->integer('source_via')->default(2); $table->integer('source_type')->default(2); $table->boolean('read_by_user')->default(true);
    $table->timestamp('last_reply_at')->nullable(); $table->integer('last_reply_from')->nullable(); $table->timestamp('user_updated_at')->nullable();
    $table->integer('closed_by_user_id')->nullable(); $table->timestamp('closed_at')->nullable(); $table->timestamps();
});
$schema->create('threads', function ($table) {
    $table->increments('id'); $table->integer('conversation_id'); $table->integer('user_id')->nullable(); $table->integer('type'); $table->integer('state');
    $table->integer('status')->default(1); $table->integer('action_type')->nullable(); $table->string('action_data')->nullable();
    $table->text('body')->nullable(); $table->string('from')->nullable(); $table->text('to')->nullable(); $table->text('cc')->nullable(); $table->text('bcc')->nullable();
    $table->boolean('has_attachments')->default(false); $table->integer('source_via')->default(2); $table->integer('source_type')->default(2);
    $table->integer('customer_id')->nullable(); $table->integer('created_by_user_id')->nullable(); $table->integer('created_by_customer_id')->nullable();
    $table->integer('edited_by_user_id')->nullable(); $table->timestamp('edited_at')->nullable(); $table->boolean('first')->default(false); $table->timestamps();
});
$schema->create('attachments', function ($table) {
    $table->increments('id'); $table->integer('thread_id'); $table->boolean('embedded')->default(false);
    $table->string('file_name'); $table->string('mime_type')->nullable(); $table->integer('size')->nullable();
});
$schema->create('modules', function ($table) {
    $table->increments('id'); $table->string('alias')->unique(); $table->boolean('active'); $table->boolean('activated')->default(false); $table->string('license')->nullable();
});
$schema->create('options', function ($table) {
    $table->increments('id'); $table->string('name')->unique(); $table->text('value');
});
$schema->create('kb_categories', function ($table) {
    $table->increments('id'); $table->integer('mailbox_id'); $table->string('name'); $table->integer('parent_id')->nullable();
});
$schema->create('kb_articles', function ($table) {
    $table->increments('id'); $table->integer('mailbox_id'); $table->integer('category_id')->nullable(); $table->string('title'); $table->text('body');
});
$schema->create('mcpserver_audit_logs', function ($table) {
    $table->bigIncrements('id'); $table->integer('user_id')->nullable(); $table->integer('token_id')->nullable();
    $table->string('tool'); $table->string('target_type'); $table->integer('target_id')->nullable(); $table->string('outcome');
    $table->string('idempotency_key')->nullable(); $table->text('argument_meta')->nullable(); $table->string('error_code')->nullable(); $table->timestamp('created_at')->nullable();
});
$schema->create('tags', function ($table) { $table->increments('id'); $table->string('name')->unique(); $table->integer('counter')->default(0); $table->timestamps(); });
$schema->create('conversation_tag', function ($table) { $table->integer('conversation_id'); $table->integer('tag_id'); $table->unique(['conversation_id', 'tag_id']); });
require dirname(__DIR__).'/Database/Migrations/2026_12_07_000000_create_mcpserver_tag_locks_table.php';
(new \CreateMcpserverTagLocksTable())->up();
$schema->create('mcpserver_idempotency', function ($table) {
    $table->bigIncrements('id'); $table->integer('token_id'); $table->string('tool'); $table->string('idempotency_key');
    $table->string('request_hash'); $table->text('response_json')->nullable(); $table->timestamp('completed_at')->nullable(); $table->timestamps();
    $table->unique(['token_id', 'tool', 'idempotency_key']);
});

$now = \Carbon\Carbon::now();
$admin = \DB::table('users')->insertGetId(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'role' => \App\User::ROLE_ADMIN, 'type' => \App\User::TYPE_USER, 'status' => \App\User::STATUS_ACTIVE, 'permissions' => null, 'created_at' => $now, 'updated_at' => $now]);
$userA = \DB::table('users')->insertGetId(['first_name' => 'Alice', 'last_name' => 'Agent', 'email' => 'alice@example.test', 'role' => \App\User::ROLE_USER, 'type' => \App\User::TYPE_USER, 'status' => \App\User::STATUS_ACTIVE, 'permissions' => null, 'created_at' => $now, 'updated_at' => $now]);
$userB = \DB::table('users')->insertGetId(['first_name' => 'Bob', 'last_name' => 'Agent', 'email' => 'bob@example.test', 'role' => \App\User::ROLE_USER, 'type' => \App\User::TYPE_USER, 'status' => \App\User::STATUS_ACTIVE, 'permissions' => null, 'created_at' => $now, 'updated_at' => $now]);
$limited = \DB::table('users')->insertGetId(['first_name' => 'Limited', 'last_name' => 'Agent', 'email' => 'limited@example.test', 'role' => \App\User::ROLE_USER, 'type' => \App\User::TYPE_USER, 'status' => \App\User::STATUS_ACTIVE, 'permissions' => json_encode([\App\User::PERM_ONLY_ASSIGNED_TICKETS => 1]), 'created_at' => $now, 'updated_at' => $now]);
$noAccess = \DB::table('users')->insertGetId(['first_name' => 'No', 'last_name' => 'Access', 'email' => 'no-access@example.test', 'role' => \App\User::ROLE_USER, 'type' => \App\User::TYPE_USER, 'status' => \App\User::STATUS_ACTIVE, 'permissions' => null, 'created_at' => $now, 'updated_at' => $now]);
$mailboxA = \DB::table('mailboxes')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'created_at' => $now, 'updated_at' => $now]);
$mailboxB = \DB::table('mailboxes')->insertGetId(['name' => 'B', 'email' => 'b@example.test', 'created_at' => $now, 'updated_at' => $now]);
foreach ([$mailboxA, $mailboxB] as $mailboxId) {
    foreach ([\App\Folder::TYPE_UNASSIGNED, \App\Folder::TYPE_DRAFTS, \App\Folder::TYPE_ASSIGNED, \App\Folder::TYPE_CLOSED, \App\Folder::TYPE_SPAM] as $type) {
        \DB::table('folders')->insert(['mailbox_id' => $mailboxId, 'type' => $type]);
    }
}
foreach ([[$mailboxA, $userA], [$mailboxB, $userB], [$mailboxA, $limited]] as $access) {
    \DB::table('mailbox_user')->insert(['mailbox_id' => $access[0], 'user_id' => $access[1], 'access' => null]);
}
$customerA = \DB::table('customers')->insertGetId(['first_name' => 'Allowed', 'last_name' => 'Customer', 'company' => null, 'created_at' => $now, 'updated_at' => $now]);
$customerB = \DB::table('customers')->insertGetId(['first_name' => 'Secret', 'last_name' => 'Customer', 'company' => null, 'created_at' => $now, 'updated_at' => $now]);
\DB::table('emails')->insert([['customer_id' => $customerA, 'email' => 'allowed@example.test'], ['customer_id' => $customerB, 'email' => 'secret@example.test']]);
$ticketA = \DB::table('conversations')->insertGetId(['number' => 101, 'subject' => 'Allowed ticket', 'customer_email' => 'allowed@example.test', 'preview' => 'visible', 'mailbox_id' => $mailboxA, 'user_id' => $userA, 'customer_id' => $customerA, 'created_by_user_id' => $userA, 'last_reply_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
$ticketB = \DB::table('conversations')->insertGetId(['number' => 202, 'subject' => 'Secret ticket', 'customer_email' => 'secret@example.test', 'preview' => 'classified', 'mailbox_id' => $mailboxB, 'user_id' => $userB, 'customer_id' => $customerB, 'created_by_user_id' => $userB, 'last_reply_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
$ticketLimited = \DB::table('conversations')->insertGetId(['number' => 303, 'subject' => 'Assigned ticket', 'customer_email' => 'allowed@example.test', 'preview' => 'assigned', 'mailbox_id' => $mailboxA, 'user_id' => $limited, 'customer_id' => $customerA, 'created_by_user_id' => $userA, 'last_reply_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
\DB::table('modules')->insert(['alias' => 'knowledgebase', 'active' => true]);
$categoryA = \DB::table('kb_categories')->insertGetId(['mailbox_id' => $mailboxA, 'name' => 'Allowed category']);
$categoryB = \DB::table('kb_categories')->insertGetId(['mailbox_id' => $mailboxB, 'name' => 'Secret category']);
$articleA = \DB::table('kb_articles')->insertGetId(['mailbox_id' => $mailboxA, 'category_id' => $categoryA, 'title' => 'Allowed article', 'body' => '<p>Visible body</p>']);
$articleB = \DB::table('kb_articles')->insertGetId(['mailbox_id' => $mailboxB, 'category_id' => $categoryB, 'title' => 'Secret article', 'body' => '<p>Classified body</p>']);

$context = new \Modules\McpServer\Security\McpRequestContext();
$repository = new \Modules\McpServer\Repositories\FreeScoutReadRepository($context);
$readTools = new \Modules\McpServer\Tools\ReadToolService($repository);
$setUser = static function (int $id) use ($context) {
    $user = \App\User::findOrFail($id);
    \Auth::setUser($user);
    $context->set(new \Modules\McpServer\Security\AuthenticatedPrincipal($user, (object) ['id' => 1]));
};

$setUser($userA);
if (null === $repository->ticket($ticketA) || null !== $repository->ticket($ticketB)) {
    throw new \RuntimeException('Direct ticket authorization failed.');
}
foreach ([$ticketB, 999999] as $inaccessibleId) {
    foreach (['getTicket', 'getTicketContext', 'getTicketThreads', 'analyzeTicket'] as $method) {
        try {
            $readTools->{$method}(['ticket_id' => $inaccessibleId]);
            throw new \RuntimeException('Ticket enumeration probe was allowed.');
        } catch (\Mcp\Exception\ToolCallException $exception) {
            if ('Ticket not found.' !== $exception->getMessage()) {
                throw $exception;
            }
        }
    }
}
$analysisThread = \DB::table('threads')->insertGetId(['conversation_id' => $ticketA, 'type' => \App\Thread::TYPE_CUSTOMER, 'state' => \App\Thread::STATE_PUBLISHED, 'created_by_customer_id' => $customerA, 'source_via' => \App\Thread::PERSON_CUSTOMER, 'body' => '<div>Could you add export?<br style="mso-special-character:line-break">Error: cannot export</div>']);
\DB::table('threads')->insert(['conversation_id' => $ticketA, 'type' => \App\Thread::TYPE_NOTE, 'state' => \App\Thread::STATE_DRAFT, 'body' => 'ANALYSIS-UNPUBLISHED-SECRET: bug']);
$analysis = $readTools->analyzeTicket(['ticket_id' => $ticketA]);
if ('feature_request' !== $analysis['classification']['label'] || $analysisThread !== $analysis['issue_description']['thread_id'] || str_contains(json_encode($analysis), 'ANALYSIS-UNPUBLISHED-SECRET') || 1 !== $analysis['coverage']['threads_analyzed']) {
    throw new \RuntimeException('Analysis provenance, published-only retrieval, or mailbox isolation failed.');
}
$secretSearch = $repository->searchTickets('Secret', [], 25, null);
if ([] !== $secretSearch['items'] || null !== $secretSearch['next_cursor']) {
    throw new \RuntimeException('Cross-mailbox search leaked a ticket or cursor.');
}
// Search filters must combine without exposing the other mailbox or counting denied rows.
$boundary = gmdate('Y-m-d H:i:s', strtotime($now));
$filtered = $readTools->searchTickets(['assignee' => 'user', 'assignee_id' => $userA, 'created_since' => str_replace(' ', 'T', $boundary).'Z', 'page' => 1, 'limit' => 1]);
if ([$ticketA] !== array_column($filtered['items'], 'id') || null !== $filtered['next_page']) {
    throw new \RuntimeException('Search date/assignee/page boundary failed.');
}
if ([] !== $readTools->searchTickets(['created_since' => '2099-01-01T00:00:00Z'])['items']) {
    throw new \RuntimeException('Future date filter returned records.');
}
\DB::table('conversations')->where('id', $ticketA)->update(['state' => \App\Conversation::STATE_DELETED, 'user_id' => null]);
if ([] !== $readTools->searchTickets(['query' => 'Allowed ticket'])['items']
    || [$ticketA] !== array_column($readTools->searchTickets(['state' => 'deleted', 'assignee' => 'unassigned'])['items'], 'id')) {
    throw new \RuntimeException('Published/deleted and unassigned filters failed.');
}
\DB::table('conversations')->where('id', $ticketA)->update(['state' => \App\Conversation::STATE_PUBLISHED, 'user_id' => $userA]);
$firstPage = $readTools->searchTickets(['limit' => 1, 'page' => 1]);
$secondPage = $readTools->searchTickets(['limit' => 1, 'page' => 2]);
$cursorPage = $readTools->searchTickets(['limit' => 1, 'cursor' => $firstPage['next_cursor']]);
if ([$ticketLimited] !== array_column($firstPage['items'], 'id') || [$ticketA] !== array_column($secondPage['items'], 'id') || $secondPage['items'] !== $cursorPage['items'] || null !== $secondPage['next_page']) {
    throw new \RuntimeException('Authorized numbered/cursor traversal failed.');
}
// A deep page past the scan limit is rejected, while a page filled in time still succeeds.
$scanLimit = config('mcpserver.search_scan_limit');
config(['mcpserver.search_scan_limit' => 1]);
if ($firstPage != $readTools->searchTickets(['limit' => 1, 'page' => 1])) { throw new \RuntimeException('Scan limit changed a filled page.'); }
$scanRejected = false;
try { $readTools->searchTickets(['limit' => 1, 'page' => 2]); } catch (\Mcp\Exception\ToolCallException $exception) {
    if (\Modules\McpServer\Support\AuthorizedPage::SCAN_LIMIT !== $exception->getMessage()) { throw $exception; }
    $scanRejected = true;
}
if (!$scanRejected) { throw new \RuntimeException('Search scan limit was not enforced.'); }
config(['mcpserver.search_scan_limit' => $scanLimit]);
$mailboxes = $repository->mailboxes(25, null);
if (1 !== count($mailboxes['items']) || $mailboxA !== $mailboxes['items'][0]['id']) {
    throw new \RuntimeException('Mailbox authorization failed.');
}
$customers = $repository->customers('Customer', 25, null);
if (1 !== count($customers['items']) || $customerA !== $customers['items'][0]['id']) {
    throw new \RuntimeException('Customer authorization failed.');
}
$knowledgeBase = new \Modules\McpServer\KnowledgeBase\KnowledgeBaseRepository($context);
if (!$knowledgeBase->available() || null === $knowledgeBase->article($articleA) || null !== $knowledgeBase->article($articleB)) {
    throw new \RuntimeException('Knowledge Base mailbox authorization failed.');
}
$secretArticles = $knowledgeBase->searchArticles('Secret', 25, null);
if ([] !== $secretArticles['items'] || null !== $secretArticles['next_cursor']) {
    throw new \RuntimeException('Knowledge Base search leaked an article or cursor.');
}

$mutationRepository = new \Modules\McpServer\Repositories\FreeScoutMutationRepository($context);
$mutationExecutor = new \Modules\McpServer\Mutations\MutationExecutor($context, new \Modules\McpServer\Mutations\AuditLogger($context), new \Modules\McpServer\Security\TokenCodec('integration-pepper'));
$mutationTools = new \Modules\McpServer\Mutations\MutationToolService($mutationRepository, $mutationExecutor);
$context->set(new \Modules\McpServer\Security\AuthenticatedPrincipal(\App\User::findOrFail($userA), (object) ['id' => 1], 'oauth', ['mcp:read']));
try {
    $mutationTools->addNote(['ticket_id' => $ticketA, 'body' => 'SCOPE-DENIED-BODY', 'idempotency_key' => 'scope-denied-integration']);
    throw new \RuntimeException('A read-only OAuth scope performed a mutation.');
} catch (\Mcp\Exception\ToolCallException $exception) {
    if (!str_contains($exception->getMessage(), 'mcp:write')) {
        throw $exception;
    }
}
$setUser($userA);
$note = $mutationTools->addNote(['ticket_id' => $ticketA, 'body' => 'AUDIT-NOTE-BODY', 'idempotency_key' => 'note-integration-001', 'bearer_probe' => 'fsmcp_AUDIT-BEARER-TOKEN']);
$noteReplay = $mutationTools->addNote(['ticket_id' => $ticketA, 'body' => 'AUDIT-NOTE-BODY', 'idempotency_key' => 'note-integration-001', 'bearer_probe' => 'fsmcp_AUDIT-BEARER-TOKEN']);
if ($note['thread_id'] !== $noteReplay['thread_id'] || !$noteReplay['replayed'] || 1 !== \DB::table('threads')->where('id', $note['thread_id'])->count()) {
    throw new \RuntimeException('Note idempotency failed.');
}
$updated = $mutationTools->updateTicket(['ticket_id' => $ticketA, 'status' => 'pending', 'assignee_id' => $limited, 'idempotency_key' => 'update-integration-001']);
if ('pending' !== $updated['status'] || $limited !== $updated['assignee_id']) {
    throw new \RuntimeException('Ticket status/assignment mutation failed.');
}
$unassigned = $mutationTools->updateTicket(['ticket_id' => $ticketA, 'assignee_id' => -1, 'idempotency_key' => 'update-integration-002']);
if (null !== $unassigned['assignee_id']) {
    throw new \RuntimeException('Ticket unassignment mutation failed.');
}
$draft = $mutationTools->createDraftReply(['ticket_id' => $ticketA, 'body' => 'AUDIT-DRAFT-BODY', 'cc' => ['AUDIT-RECIPIENT@example.test'], 'idempotency_key' => 'draft-integration-001']);
if ($draft['sent'] || \App\Thread::STATE_DRAFT !== (int) \DB::table('threads')->where('id', $draft['thread_id'])->value('state')) {
    throw new \RuntimeException('Draft mutation sent or published a reply.');
}
// Draft recipient defaults follow the established outbound exchange; no send path runs.
$outboundId = \DB::table('threads')->insertGetId(['conversation_id' => $ticketA, 'type' => \App\Thread::TYPE_MESSAGE, 'source_via' => \App\Thread::PERSON_USER, 'state' => \App\Thread::STATE_PUBLISHED, 'body' => 'Prior reply', 'to' => json_encode(['established@example.test']), 'cc' => json_encode(['prior-copy@example.test']), 'bcc' => json_encode(['prior-blind@example.test'])]);
\DB::table('threads')->insert(['conversation_id' => $ticketA, 'type' => \App\Thread::TYPE_MESSAGE, 'source_via' => \App\Thread::PERSON_CUSTOMER, 'state' => \App\Thread::STATE_PUBLISHED, 'body' => 'Inbound reply', 'to' => json_encode(['support-mailbox@example.test'])]);
$draftArguments = ['ticket_id' => $ticketA, 'body' => "**Bold**\n\n```\n<script>unsafe</script>\n```", 'body_format' => 'markdown', 'cc' => [], 'idempotency_key' => 'markdown-integration-01'];
$formatted = $mutationTools->createDraftReply($draftArguments);
$saved = \App\Thread::findOrFail($formatted['thread_id']);
if (['established@example.test'] !== $saved->getToArray() || [] !== $saved->getCcArray() || [] !== $saved->getBccArray() || !str_contains($saved->body, '<strong>Bold</strong>') || !str_contains($saved->body, '<pre>') || str_contains($saved->body, '<script>') || (int) $saved->state !== \App\Thread::STATE_DRAFT) {
    throw new \RuntimeException('Markdown editor HTML or inherited recipients failed.');
}
$conversationRecipients = \App\Conversation::findOrFail($ticketA);
$conversationRecipients->setCc([]); $conversationRecipients->setBcc([]); $conversationRecipients->save();
$emptyInherited = $mutationTools->createDraftReply(['ticket_id' => $ticketA, 'body' => 'No resurrected copies', 'idempotency_key' => 'draft-empty-inherited-01']);
$emptySaved = \App\Thread::findOrFail($emptyInherited['thread_id']);
if ([] !== $emptySaved->getCcArray() || [] !== $emptySaved->getBccArray()) { throw new \RuntimeException('Empty native recipients resurrected stale outbound addresses.'); }
$replayedDraft = $mutationTools->createDraftReply($draftArguments);
if (!$replayedDraft['replayed'] || $formatted['thread_id'] !== $replayedDraft['thread_id']) { throw new \RuntimeException('Formatted draft retry duplicated a draft.'); }
try {
    $mutationTools->createDraftReply(array_merge($draftArguments, ['to' => ['changed@example.test']]));
    throw new \RuntimeException('Recipient override did not change idempotency fingerprint.');
} catch (\Mcp\Exception\ToolCallException $exception) {
    if ('Idempotency key was already used with different arguments.' !== $exception->getMessage()) { throw $exception; }
}
try {
    $mutationTools->addNote(['ticket_id' => $ticketB, 'body' => 'AUDIT-FORBIDDEN-BODY', 'idempotency_key' => 'denied-integration-01']);
    throw new \RuntimeException('Cross-mailbox mutation was allowed.');
} catch (\Mcp\Exception\ToolCallException $exception) {
    if ('Ticket not found.' !== $exception->getMessage()) {
        throw $exception;
    }
}
try {
    $mutationTools->addNote(['ticket_id' => $ticketA, 'body' => '', 'idempotency_key' => 'invalid-integration-1']);
    throw new \RuntimeException('Invalid mutation was allowed.');
} catch (\Mcp\Exception\ToolCallException $exception) {
    // Expected validation failure.
}
try {
    $mutationExecutor->execute('rollback_probe', 'ticket', $ticketA, 'rollback-integration-1', ['ticket_id' => $ticketA], [], function () use ($ticketA, $userA) {
        \DB::table('followers')->insert(['conversation_id' => $ticketA, 'user_id' => $userA]);
        throw new \Mcp\Exception\ToolCallException('Probe failure.');
    });
    throw new \RuntimeException('Rollback probe unexpectedly succeeded.');
} catch (\Mcp\Exception\ToolCallException $exception) {
    if (0 !== \DB::table('followers')->count()) {
        throw new \RuntimeException('Failed mutation was not rolled back.');
    }
}
// Exercise tag edits through the real executor, authorization, and transaction boundaries.
$visibleTag = \DB::table('tags')->insertGetId(['name' => 'TAG-AUDIT-PRIVATE', 'counter' => 1]);
$secondTag = \DB::table('tags')->insertGetId(['name' => 'Second', 'counter' => 1]);
$secretTag = \DB::table('tags')->insertGetId(['name' => 'Secret-only', 'counter' => 1]);
\DB::table('conversation_tag')->insert([['conversation_id' => $ticketA, 'tag_id' => $visibleTag], ['conversation_id' => $ticketLimited, 'tag_id' => $secondTag], ['conversation_id' => $ticketB, 'tag_id' => $secretTag]]);
\DB::listen(function ($query) {
    if (str_contains($query->sql, 'select "tag_id" from "conversation_tag"') && 0 === \DB::transactionLevel()) {
        throw new \RuntimeException('Tag assignments read outside a transaction.');
    }
});
$tagArguments = ['ticket_id' => $ticketA, 'tags' => ['second', 'SECOND'], 'action' => 'add', 'idempotency_key' => 'tag-integration-001'];
$added = $mutationTools->setTicketTags($tagArguments);
$repeated = $mutationTools->setTicketTags($tagArguments);
if (2 !== count($added['tags']) || !$repeated['replayed'] || 2 !== \DB::table('tags')->where('id', $secondTag)->value('counter')) { throw new \RuntimeException('Incremental tag add or retry failed.'); }
$removed = $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['SECOND', 'absent'], 'action' => 'remove', 'idempotency_key' => 'tag-integration-002']);
if ([$visibleTag] !== array_column($removed['tags'], 'id')) { throw new \RuntimeException('Remove overwrote unrelated tags.'); }
try {
    $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['Secret-only'], 'action' => 'add', 'idempotency_key' => 'tag-integration-003']);
    throw new \RuntimeException('Invisible global tag was assignable.');
} catch (\Mcp\Exception\ToolCallException $expected) {}
$maskedHidden = \DB::table('tags')->insertGetId(['name' => 'Masked Straße', 'counter' => 1]);
$maskedVisible = \DB::table('tags')->insertGetId(['name' => 'MASKED STRASSE', 'counter' => 1]);
\DB::table('conversation_tag')->insert([['conversation_id' => $ticketB, 'tag_id' => $maskedHidden], ['conversation_id' => $ticketLimited, 'tag_id' => $maskedVisible]]);
$unmasked = $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['masked strasse'], 'action' => 'add', 'idempotency_key' => 'legacy-visible-001']);
$unmaskedIds = array_column($unmasked['tags'], 'id');
if (!in_array($maskedVisible, $unmaskedIds, true) || in_array($maskedHidden, $unmaskedIds, true)) { throw new \RuntimeException('Hidden legacy equivalent masked or replaced a visible tag.'); }
// Many hidden legacy equivalents must use batched permission queries.
$batchTagIds = [];
for ($variant = 0; $variant < 400; ++$variant) {
    $name = 'batchcase';
    for ($letter = 0; $letter < strlen($name); ++$letter) {
        if ($variant & (1 << $letter)) { $name[$letter] = strtoupper($name[$letter]); }
    }
    $batchTagIds[] = \DB::table('tags')->insertGetId(['name' => $name, 'counter' => 0]);
}
$batchVisible = $batchTagIds[399];
\DB::table('conversation_tag')->insert(['conversation_id' => $ticketLimited, 'tag_id' => $batchVisible]);
$visibilityQueries = 0; $countVisibilityQueries = true;
\DB::listen(function ($query) use (&$visibilityQueries, &$countVisibilityQueries) {
    if ($countVisibilityQueries && false !== stripos($query->sql, 'conversation_tag') && false !== stripos($query->sql, 'conversations')) { ++$visibilityQueries; }
});
$batchResult = $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['BATCHCASE'], 'action' => 'add', 'idempotency_key' => 'legacy-batch-001']);
$countVisibilityQueries = false;
if (!in_array($batchVisible, array_column($batchResult['tags'], 'id'), true) || $visibilityQueries > 10) { throw new \RuntimeException('Legacy visibility lookup was not batched or lost the visible equivalent.'); }
\DB::table('conversation_tag')->whereIn('tag_id', $batchTagIds)->delete();
\DB::table('tags')->whereIn('id', $batchTagIds)->delete();
config(['mcpserver.tag_creation_enabled' => true]);
try {
    $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['New global'], 'create_missing' => true, 'idempotency_key' => 'tag-integration-004']);
    throw new \RuntimeException('Conversation update permission created a global tag.');
} catch (\Mcp\Exception\ToolCallException $expected) {}
$setUser($admin);
$orphanTag = \DB::table('tags')->insertGetId(['name' => 'Unlinked global']);
try {
    $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['Unlinked global'], 'create_missing' => true, 'idempotency_key' => 'tag-integration-orphan']);
    throw new \RuntimeException('Creation opt-in bypassed existing tag visibility.');
} catch (\Mcp\Exception\ToolCallException $expected) {}
$createdTag = $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['New global'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'tag-integration-005']);
$mutationTools->setTicketTags(['ticket_id' => $ticketLimited, 'tags' => ['NEW GLOBAL'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'tag-integration-006']);
if (1 !== \DB::table('tags')->whereRaw('LOWER(name) = ?', ['new global'])->count()) { throw new \RuntimeException('Case variations duplicated a global tag.'); }
config(['mcpserver.tag_creation_enabled' => false]);
try {
    $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['Disabled creation'], 'create_missing' => true, 'idempotency_key' => 'tag-integration-007']);
    throw new \RuntimeException('Disabled tag creation was allowed.');
} catch (\Mcp\Exception\ToolCallException $expected) {}
$setUser($userA);
$unicodeTag = \DB::table('tags')->insertGetId(['name' => 'Älpha', 'counter' => 1]);
\DB::table('conversation_tag')->insert(['conversation_id' => $ticketA, 'tag_id' => $unicodeTag]);
$unicodeEdit = $mutationTools->setTicketTags(['ticket_id' => $ticketLimited, 'tags' => ['älPHA'], 'action' => 'add', 'idempotency_key' => 'unicode-tag-001']);
if (!in_array($unicodeTag, array_column($unicodeEdit['tags'], 'id'), true)) { throw new \RuntimeException('Unicode case variant did not resolve an existing tag.'); }
$setUser($admin); config(['mcpserver.tag_creation_enabled' => true]);
$mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['Ömega'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'unicode-tag-002']);
$mutationTools->setTicketTags(['ticket_id' => $ticketLimited, 'tags' => ['öMEGA'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'unicode-tag-003']);
if (1 !== \DB::table('tags')->whereIn('name', ['Ömega', 'öMEGA'])->count()) { throw new \RuntimeException('Unicode creation duplicated a tag.'); }
$mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['Σ', 'ς'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'unicode-fold-001']);
$mutationTools->setTicketTags(['ticket_id' => $ticketLimited, 'tags' => ['σ'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'unicode-fold-002']);
if (1 !== \DB::table('tags')->whereIn('name', ['Σ', 'ς', 'σ'])->count()) { throw new \RuntimeException('Unicode full case folding duplicated a tag.'); }
// Legacy case-sensitive catalogues may already contain equivalent global rows.
$legacyLower = \DB::table('tags')->insertGetId(['name' => 'Legacy Straße', 'counter' => 0]);
$legacyUpper = \DB::table('tags')->insertGetId(['name' => 'LEGACY STRASSE', 'counter' => 1]);
\DB::table('conversation_tag')->insert(['conversation_id' => $ticketA, 'tag_id' => $legacyUpper]);
$mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['legacy strasse'], 'action' => 'add', 'idempotency_key' => 'legacy-fold-001']);
if (\DB::table('conversation_tag')->where('conversation_id', $ticketA)->where('tag_id', $legacyLower)->exists()) { throw new \RuntimeException('Add attached a global equivalent instead of reusing the assigned variant.'); }
\DB::table('conversation_tag')->insert(['conversation_id' => $ticketA, 'tag_id' => $legacyLower]);
\DB::table('tags')->where('id', $legacyLower)->update(['counter' => 1]);
$legacyReplacement = $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['LEGACY STRASSE'], 'action' => 'replace', 'idempotency_key' => 'legacy-fold-003']);
if ([$legacyLower] !== array_column($legacyReplacement['tags'], 'id')) { throw new \RuntimeException('Replace did not retain the lowest-ID assigned equivalent.'); }
\DB::table('conversation_tag')->insert(['conversation_id' => $ticketA, 'tag_id' => $legacyUpper]);
\DB::table('tags')->where('id', $legacyUpper)->update(['counter' => 1]);
$mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['legacy strasse'], 'action' => 'remove', 'idempotency_key' => 'legacy-fold-002']);
if (\DB::table('conversation_tag')->where('conversation_id', $ticketA)->whereIn('tag_id', [$legacyLower, $legacyUpper])->exists()) { throw new \RuntimeException('Removal left an assigned case-fold equivalent behind.'); }
if (0 !== (int) \DB::table('tags')->whereIn('id', [$legacyLower, $legacyUpper])->sum('counter')) { throw new \RuntimeException('Legacy equivalent removal left incorrect counters.'); }
$setUser($userA);
$cleared = $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => [], 'idempotency_key' => 'tag-integration-008']);
if ([] !== $cleared['tags']) { throw new \RuntimeException('Empty replacement did not clear tags.'); }
foreach ($readTools->searchTags([])['items'] as $tag) {
    if (isset($tag['counter']) || $tag['id'] === $secretTag) { throw new \RuntimeException('Tag read disclosed global data.'); }
}
foreach (['tag-integration-004', 'tag-integration-007'] as $key) {
    if (1 !== \DB::table('mcpserver_audit_logs')->where('idempotency_key', $key)->count()) { throw new \RuntimeException('Tag creation denial produced duplicate audit outcomes.'); }
}
$audits = \DB::table('mcpserver_audit_logs')->get();
if (!$audits->contains('outcome', 'succeeded') || !$audits->contains('outcome', 'replayed') || !$audits->contains('outcome', 'denied') || !$audits->contains('outcome', 'validation_failed')) {
    throw new \RuntimeException('Mutation audit outcomes are incomplete.');
}
if (!$audits->contains('error_code', 'insufficient_scope')) {
    throw new \RuntimeException('Scope denial was not audited.');
}
$auditDump = json_encode($audits, JSON_THROW_ON_ERROR);
foreach (['fsmcp_AUDIT-BEARER-TOKEN', 'AUDIT-NOTE-BODY', 'AUDIT-DRAFT-BODY', 'AUDIT-FORBIDDEN-BODY', 'SCOPE-DENIED-BODY', 'AUDIT-RECIPIENT@example.test', 'TAG-AUDIT-PRIVATE'] as $sensitiveValue) {
    if (str_contains($auditDump, $sensitiveValue)) {
        throw new \RuntimeException('Audit log stored sensitive content: '.$sensitiveValue);
    }
}

$setUser($limited);
if (null !== $repository->ticket($ticketA) || null === $repository->ticket($ticketLimited)) {
    throw new \RuntimeException('Assigned-only ticket authorization failed.');
}

$setUser($noAccess);
if (null !== $repository->ticket($ticketA) || [] !== $repository->searchTickets('', [], 25, null)['items']
    || [] !== $repository->mailboxes(25, null)['items'] || [] !== $repository->customers('Customer', 25, null)['items']
    || [] !== $knowledgeBase->searchArticles('', 25, null)['items']) {
    throw new \RuntimeException('No-access user received FreeScout data.');
}

$setUser($admin);
if (null === $repository->ticket($ticketA) || null === $repository->ticket($ticketB)
    || 2 !== count($repository->mailboxes(25, null)['items']) || null === $knowledgeBase->article($articleB)) {
    throw new \RuntimeException('Administrator access matrix failed.');
}

$setUser($admin); config(['mcpserver.tag_lookup_scan_limit' => 200, 'mcpserver.tag_creation_enabled' => true]);
for ($i = 0; $i < 201; ++$i) { \DB::table('tags')->insert(['name' => 'Bounded lookup '.$i]); }
$beforeRemoval = \DB::table('conversation_tag')->where('conversation_id', $ticketA)->orderBy('tag_id')->get()->pluck('tag_id')->all();
$mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['Missing in a large catalogue'], 'action' => 'remove', 'idempotency_key' => 'bounded-tag-removal-01']);
if ($beforeRemoval !== \DB::table('conversation_tag')->where('conversation_id', $ticketA)->orderBy('tag_id')->get()->pluck('tag_id')->all()) { throw new \RuntimeException('Absent removal changed assignments in a large catalogue.'); }
try {
    $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['Never create from partial lookup'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'bounded-tag-lookup-01']);
    throw new \RuntimeException('An incomplete tag lookup created a tag.');
} catch (\Mcp\Exception\ToolCallException $exception) {
    if (!str_contains($exception->getMessage(), 'safe scan limit')) { throw $exception; }
}
if (1 !== \DB::table('mcpserver_audit_logs')->where('idempotency_key', 'bounded-tag-lookup-01')->count()) { throw new \RuntimeException('Lookup limit produced duplicate audit outcomes.'); }
if (\DB::table('tags')->where('name', 'Never create from partial lookup')->exists()) { throw new \RuntimeException('Partial lookup mutated tags.'); }
// The indexed fast path must still resolve an exact name beyond the fallback scan bound.
$tailTag = \DB::table('tags')->insertGetId(['name' => 'Exact tail tag']);
\DB::table('conversation_tag')->insert(['conversation_id' => $ticketA, 'tag_id' => $tailTag]);
$tailEdit = $mutationTools->setTicketTags(['ticket_id' => $ticketLimited, 'tags' => ['Exact tail tag'], 'action' => 'add', 'idempotency_key' => 'bounded-tag-lookup-02']);
if (!in_array($tailTag, array_column($tailEdit['tags'], 'id'), true)) { throw new \RuntimeException('Indexed exact-name lookup scanned the catalogue.'); }
\Schema::drop('mcpserver_tag_locks');
try {
    $mutationTools->setTicketTags(['ticket_id' => $ticketA, 'tags' => ['Missing migration'], 'create_missing' => true, 'idempotency_key' => 'tag-migration-audit-01']);
    throw new \RuntimeException('Missing creation migration was accepted.');
} catch (\Mcp\Exception\ToolCallException $exception) {
    if ($exception->getMessage() !== \Modules\McpServer\Support\TagEdit::MIGRATION_REQUIRED) { throw $exception; }
}
if (1 !== \DB::table('mcpserver_audit_logs')->where('idempotency_key', 'tag-migration-audit-01')->count()) { throw new \RuntimeException('Migration error produced duplicate audit outcomes.'); }
// Check native draft ownership and ensure no send event runs during creation.
$sendEvents = 0;
\Event::listen([\App\Events\UserCreatedConversation::class, \App\Events\UserReplied::class], function () use (&$sendEvents) {
    ++$sendEvents;
});
$newDraft = [
    'mailbox_id' => $mailboxA,
    'subject' => 'Review before sending',
    'customer_id' => $customerA,
    'body' => "First message\nfor review",
    'draft' => true,
    'author_user_id' => $limited,
    'assignee_id' => $userA,
    'idempotency_key' => 'new-draft-integration-01',
];
$createdDraft = $mutationTools->createTicket($newDraft);
$replayedDraft = $mutationTools->createTicket($newDraft);
$draftConversation = \App\Conversation::findOrFail($createdDraft['ticket_id']);
$firstDraft = \App\Thread::findOrFail($createdDraft['thread_id']);
if ($createdDraft['sent'] || 'not_scheduled' !== $createdDraft['delivery_state'] || $sendEvents
    || !$draftConversation->isDraft() || !$firstDraft->isDraft() || !$firstDraft->first
    || \App\Folder::TYPE_DRAFTS !== (int) $draftConversation->folder->type
    || $limited !== (int) $draftConversation->created_by_user_id || $limited !== (int) $firstDraft->created_by_user_id
    || $userA !== (int) $draftConversation->user_id || $limited !== (int) $firstDraft->user_id
    || !$draftConversation->customer || $customerA !== (int) $draftConversation->customer_id
    || ['allowed@example.test'] !== $firstDraft->getToArray()
    || !$replayedDraft['replayed'] || $createdDraft['thread_id'] !== $replayedDraft['thread_id']) {
    throw new \RuntimeException('New draft state, ownership, or idempotency failed.');
}
if (!\App\User::findOrFail($limited)->can('update', $draftConversation)) {
    throw new \RuntimeException('Selected author cannot open the new draft.');
}
$replyForReviewer = $mutationTools->createDraftReply([
    'ticket_id' => $ticketA, 'body' => 'Review this reply', 'author_user_id' => $userA, 'idempotency_key' => 'reply-for-review-01',
]);
if ($userA !== (int) \App\Thread::findOrFail($replyForReviewer['thread_id'])->created_by_user_id) {
    throw new \RuntimeException('Reply draft was not created for the selected author.');
}
$setUser($userA);
try {
    $mutationTools->createTicket(array_replace($newDraft, ['idempotency_key' => 'new-draft-denied-01']));
    throw new \RuntimeException('A nonadministrator selected another draft author.');
} catch (\Mcp\Exception\ToolCallException $exception) {
    if ('Only administrators can select another draft author.' !== $exception->getMessage()) {
        throw $exception;
    }
}
$emptyTicket = \DB::table('conversations')->insertGetId([
    'number' => 999, 'mailbox_id' => $mailboxA, 'created_by_user_id' => $userA,
]);
$markdown = ['ticket_id' => $emptyTicket, 'body' => '**Review**', 'body_format' => 'markdown', 'idempotency_key' => 'empty-markdown-draft-01'];
try {
    $mutationTools->createDraftReply($markdown);
    throw new \RuntimeException('A Markdown reply with no recipient was accepted.');
} catch (\Mcp\Exception\ToolCallException $exception) {
    if ('Markdown drafts require a recipient. Provide at least one address in to.' !== $exception->getMessage()) {
        throw $exception;
    }
}
$withRecipient = $mutationTools->createDraftReply($markdown + ['to' => ['allowed@example.test']]);
if (!str_contains(\App\Thread::findOrFail($withRecipient['thread_id'])->body, '<strong>Review</strong>')) {
    throw new \RuntimeException('Markdown draft with an explicit recipient failed on an empty ticket.');
}

// Recipient restriction: each address below exists in exactly one place, so every lookup source is proved separately.
$restrictedCustomer = \DB::table('customers')->insertGetId(['first_name' => 'Restricted', 'last_name' => 'Customer', 'created_at' => $now, 'updated_at' => $now]);
\DB::table('emails')->insert(['customer_id' => $restrictedCustomer, 'email' => 'customer-alias@example.test']);
$restrictedTicket = \DB::table('conversations')->insertGetId([
    'number' => 1001, 'mailbox_id' => $mailboxA, 'user_id' => $userA, 'customer_id' => $restrictedCustomer, 'created_by_user_id' => $userA,
    'customer_email' => 'ticket-customer@example.test', 'cc' => json_encode(['ticket-cc@example.test']), 'bcc' => json_encode(['ticket-bcc@example.test']),
    'created_at' => $now, 'updated_at' => $now,
]);
$insertThread = static function (int $ticketId, int $state, array $recipients) use ($userA) {
    $thread = new \App\Thread();
    $thread->conversation_id = $ticketId; $thread->type = \App\Thread::TYPE_MESSAGE; $thread->state = $state;
    $thread->source_via = \App\Thread::PERSON_USER; $thread->created_by_user_id = $userA; $thread->body = 'Recipient fixture';
    $thread->setTo($recipients['to']); $thread->setCc($recipients['cc']); $thread->setBcc($recipients['bcc']);
    $thread->save();
    return (int) $thread->id;
};
$insertThread($restrictedTicket, \App\Thread::STATE_PUBLISHED, ['to' => ['thread-to@example.test', 'thread-to-2@example.test'], 'cc' => ['thread-cc@example.test'], 'bcc' => ['thread-bcc@example.test']]);
$insertThread($restrictedTicket, \App\Thread::STATE_DRAFT, ['to' => ['draft-to@example.test'], 'cc' => ['draft-cc@example.test'], 'bcc' => ['draft-bcc@example.test']]);
$insertThread($ticketA, \App\Thread::STATE_PUBLISHED, ['to' => ['other-ticket@example.test'], 'cc' => [], 'bcc' => []]);
// Stored values the accessors must also decode: mixed-case JSON, a bare address, an empty list and NULL.
\DB::table('threads')->insert(['conversation_id' => $restrictedTicket, 'type' => \App\Thread::TYPE_CUSTOMER, 'state' => \App\Thread::STATE_PUBLISHED, 'to' => json_encode(['Mixed-Case@Example.TEST']), 'cc' => 'bare-address@example.test', 'bcc' => '[]']);
\DB::table('threads')->insert(['conversation_id' => $restrictedTicket, 'type' => \App\Thread::TYPE_CUSTOMER, 'state' => \App\Thread::STATE_PUBLISHED, 'to' => null, 'cc' => null, 'bcc' => null]);
$restrictionKey = 0;
$draftTo = static function (array $recipients) use ($mutationTools, $restrictedTicket, &$restrictionKey) {
    $result = $mutationTools->createDraftReply(['ticket_id' => $restrictedTicket, 'body' => 'Restricted draft', 'idempotency_key' => 'restrict-integration-'.++$restrictionKey] + $recipients);
    return \App\Thread::findOrFail($result['thread_id']);
};
$assertRestricted = static function (callable $operation, string $message, string $case) use (&$sendEvents) {
    $count = static function () { return [\DB::table('threads')->count(), \DB::table('conversations')->count(), \DB::table('customers')->count()]; };
    $before = $count(); $eventsBefore = $sendEvents;
    try {
        $operation();
    } catch (\Mcp\Exception\ToolCallException $exception) {
        if ($message !== $exception->getMessage()) { throw $exception; }
        if ($before !== $count() || $eventsBefore !== $sendEvents) { throw new \RuntimeException('A restricted call changed data: '.$case.'.'); }
        return;
    }
    throw new \RuntimeException('Recipient restriction accepted '.$case.'.');
};
$accessors = ['to' => 'getToArray', 'cc' => 'getCcArray', 'bcc' => 'getBccArray'];
$offTicket = \Modules\McpServer\Support\RecipientRestriction::NOT_ON_TICKET;
$unknownCustomer = \Modules\McpServer\Support\RecipientRestriction::UNKNOWN_CUSTOMER;
$rejectedAddresses = ['draft-to@example.test', 'draft-cc@example.test', 'draft-bcc@example.test', 'other-ticket@example.test', 'unknown@example.test'];

\Queue::fake(); // Accepted replies below queue a delivery job; nothing may run it.
config(['mcpserver.restrict_recipients' => true]);
foreach (['ticket-customer', 'customer-alias', 'ticket-cc', 'ticket-bcc', 'thread-to', 'thread-to-2', 'thread-cc', 'thread-bcc', 'mixed-case', 'bare-address'] as $local) {
    $address = $local.'@example.test';
    foreach ($accessors as $field => $accessor) {
        if ([$address] !== $draftTo([$field => [$address]])->{$accessor}()) { throw new \RuntimeException('Known recipient was not stored: '.$field.' '.$local.'.'); }
    }
}
foreach ($rejectedAddresses as $address) {
    foreach (array_keys($accessors) as $field) {
        $assertRestricted(static function () use ($draftTo, $field, $address) { $draftTo([$field => ['thread-to@example.test', $address]]); }, $offTicket, $field.' '.$address);
    }
    foreach (['cc', 'bcc'] as $field) {
        $assertRestricted(static function () use ($mutationTools, $restrictedTicket, $field, $address) {
            $mutationTools->sendReply(['ticket_id' => $restrictedTicket, 'body' => 'Restricted reply', $field => [$address], 'confirm_send' => true, 'idempotency_key' => 'restrict-send-'.$field.'-'.md5($address)]);
        }, $offTicket, 'reply '.$field.' '.$address);
    }
}
// secret@example.test belongs to a customer this user cannot see; it must look the same as an unknown address.
foreach (['unknown@example.test', 'secret@example.test'] as $address) {
    $assertRestricted(static function () use ($mutationTools, $mailboxA, $address) {
        $mutationTools->createTicket(['mailbox_id' => $mailboxA, 'subject' => 'Restricted', 'body' => 'Restricted ticket', 'customer_email' => $address, 'draft' => true, 'idempotency_key' => 'restrict-ticket-'.md5($address)]);
    }, $unknownCustomer, 'ticket customer '.$address);
}
// Legacy schema: without conversation CC/BCC columns, thread recipients still count and unknown ones are still rejected.
foreach (['cc', 'bcc'] as $column) { \DB::statement('ALTER TABLE conversations RENAME COLUMN '.$column.' TO legacy_'.$column); }
if (\Schema::hasColumn('conversations', 'cc') || \Schema::hasColumn('conversations', 'bcc')) { throw new \RuntimeException('Legacy schema fixture still has conversation CC/BCC columns.'); }
if (['thread-cc@example.test'] !== $draftTo(['cc' => ['thread-cc@example.test'], 'bcc' => []])->getCcArray()) { throw new \RuntimeException('Restriction failed without conversation CC/BCC columns.'); }
foreach (['ticket-cc@example.test', 'draft-cc@example.test'] as $address) {
    $assertRestricted(static function () use ($draftTo, $address) { $draftTo(['cc' => [$address]]); }, $offTicket, 'legacy cc '.$address);
}
foreach (['cc', 'bcc'] as $column) { \DB::statement('ALTER TABLE conversations RENAME COLUMN legacy_'.$column.' TO '.$column); }
// Off (the default): the same addresses are accepted.
config(['mcpserver.restrict_recipients' => false]);
foreach ($rejectedAddresses as $address) {
    foreach ($accessors as $field => $accessor) {
        if ([$address] !== $draftTo([$field => [$address]])->{$accessor}()) { throw new \RuntimeException('Recipient handling changed while the restriction is off.'); }
    }
}
if ($sendEvents) { throw new \RuntimeException('Recipient restriction checks scheduled a customer-visible send.'); }
// Replies share the lookup.
foreach ([[true, 'thread-cc@example.test'], [false, 'unknown@example.test']] as [$restricted, $address]) {
    config(['mcpserver.restrict_recipients' => $restricted]);
    $reply = $mutationTools->sendReply(['ticket_id' => $restrictedTicket, 'body' => 'Allowed reply', 'cc' => [$address], 'confirm_send' => true, 'idempotency_key' => 'restrict-reply-allowed-'.(int) $restricted]);
    if ([$address] !== \App\Thread::findOrFail($reply['thread_id'])->getCcArray()) { throw new \RuntimeException('Allowed reply recipient was not stored.'); }
}

$setUser($limited);

$provider = new \Modules\McpServer\Providers\McpServerServiceProvider($app);
$provider->register();
config(['mcpserver.mutations_enabled' => true]);
\App\Option::set('mcpserver.mutations_enabled', true);
$protocol = $app->make(\Modules\McpServer\Services\McpServerFactory::class)->build();
$listPayload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => [
    \Mcp\Server\Stateless\RequestMeta::PROTOCOL_VERSION => '2026-07-28',
    \Mcp\Server\Stateless\RequestMeta::CLIENT_CAPABILITIES => new \stdClass(),
]]], JSON_THROW_ON_ERROR);
$listed = $protocol->handle($listPayload, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list']);
$toolNames = array_column(json_decode($listed->toJson(), true, 512, JSON_THROW_ON_ERROR)['result']['tools'], 'name');
foreach (['freescout_add_note', 'freescout_update_ticket', 'freescout_create_draft_reply'] as $toolName) {
    if (!in_array($toolName, $toolNames, true)) {
        throw new \RuntimeException('Enabled mutation catalogue is missing '.$toolName.'.');
    }
}
// Visibility scans spanning several batches must agree with direct ticket authorization.
$scanCustomer = \DB::table('customers')->insertGetId(['first_name' => 'Scan', 'last_name' => 'Customer', 'company' => null, 'created_at' => $now, 'updated_at' => $now]);
$scanTickets = [];
for ($i = 0; $i < 450; ++$i) {
    $scanTickets[] = \DB::table('conversations')->insertGetId(['number' => 5000 + $i, 'subject' => 'Scan '.$i, 'customer_email' => 'scan@example.test', 'preview' => '', 'mailbox_id' => $mailboxA, 'user_id' => $i % 2 ? $userA : $limited, 'customer_id' => $scanCustomer, 'created_by_user_id' => $userA, 'last_reply_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
}
// The policy allows at most the two oldest tickets, so every newer batch is scanned and denied first.
$scanAllowed = [];
\Gate::before(function ($user, $ability, $arguments) use ($scanTickets, &$scanAllowed) {
    $id = isset($arguments[0]->id) && $arguments[0] instanceof \App\Conversation ? (int) $arguments[0]->id : 0;
    return in_array($id, $scanTickets, true) && !in_array($id, $scanAllowed, true) ? false : null;
});
$scanTags = [];
foreach (['every' => $scanTickets, 'denied' => array_slice($scanTickets, 2), 'oldest' => [$scanTickets[0]], 'second' => [$scanTickets[1]], 'other-mailbox' => [$ticketB]] as $name => $tickets) {
    $scanTags[$name] = \DB::table('tags')->insertGetId(['name' => 'scan-'.$name, 'counter' => 0]);
    foreach ($tickets as $ticket) { \DB::table('conversation_tag')->insert(['conversation_id' => $ticket, 'tag_id' => $scanTags[$name]]); }
}
$call = static function ($object, string $method, ...$arguments) {
    $reflection = new \ReflectionMethod($object, $method); $reflection->setAccessible(true);
    return $reflection->invoke($object, ...$arguments);
};
$scanHydrated = 0;
\Event::listen('eloquent.retrieved: App\Conversation', function () use (&$scanHydrated) { ++$scanHydrated; });
foreach ([$userA, $limited, $noAccess, $admin] as $scanUser) {
    foreach ([array_slice($scanTickets, 0, 2), []] as $scanAllowed) {
        $setUser($scanUser);
        $expected = [];
        foreach ($scanTags as $tagId) {
            foreach (\DB::table('conversation_tag')->where('tag_id', $tagId)->pluck('conversation_id') as $ticket) {
                if (null !== $repository->ticket((int) $ticket)) { $expected[$tagId] = true; break; }
            }
        }
        foreach ([$repository, $mutationRepository] as $scanRepository) {
            $actual = $call($scanRepository, 'visibleTagIds', array_values($scanTags)); ksort($actual);
            if ($expected !== $actual) { throw new \RuntimeException('Batched tag visibility differs from ticket authorization.'); }
        }
        foreach ($scanTags as $tagId) {
            if (isset($expected[$tagId]) !== $call($mutationRepository, 'tagVisibleToUser', $tagId)) { throw new \RuntimeException('Single tag visibility differs from ticket authorization.'); }
        }
        $customerVisible = isset($expected[$scanTags['every']]);
        if ($customerVisible !== (null !== $call($mutationRepository, 'authorizedCustomer', $scanCustomer))) { throw new \RuntimeException('Customer visibility differs from ticket authorization.'); }
    }
}
// A visible newest ticket must end the scan within its first batch.
$setUser($userA); $scanAllowed = $scanTickets; $scanHydrated = 0;
if (!$call($mutationRepository, 'tagVisibleToUser', $scanTags['every'])) { throw new \RuntimeException('Visible tag was not found.'); }
if ($scanHydrated < 1 || $scanHydrated > 200) { throw new \RuntimeException('Visibility scan loaded '.$scanHydrated.' tickets instead of one batch.'); }
$app['blade.compiler']->compile(dirname(__DIR__).'/Resources/views/settings.blade.php');

fwrite(STDOUT, "FreeScout role isolation, enumeration resistance, scope enforcement, mutations, recipient restriction, and audit redaction passed.\n");
