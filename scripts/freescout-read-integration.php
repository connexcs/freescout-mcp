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
$audits = \DB::table('mcpserver_audit_logs')->get();
if (!$audits->contains('outcome', 'succeeded') || !$audits->contains('outcome', 'replayed') || !$audits->contains('outcome', 'denied') || !$audits->contains('outcome', 'validation_failed')) {
    throw new \RuntimeException('Mutation audit outcomes are incomplete.');
}
if (!$audits->contains('error_code', 'insufficient_scope')) {
    throw new \RuntimeException('Scope denial was not audited.');
}
$auditDump = json_encode($audits, JSON_THROW_ON_ERROR);
foreach (['fsmcp_AUDIT-BEARER-TOKEN', 'AUDIT-NOTE-BODY', 'AUDIT-DRAFT-BODY', 'AUDIT-FORBIDDEN-BODY', 'SCOPE-DENIED-BODY', 'AUDIT-RECIPIENT@example.test'] as $sensitiveValue) {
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
$app['blade.compiler']->compile(dirname(__DIR__).'/Resources/views/settings.blade.php');

fwrite(STDOUT, "FreeScout role isolation, enumeration resistance, scope enforcement, mutations, and audit redaction passed.\n");
