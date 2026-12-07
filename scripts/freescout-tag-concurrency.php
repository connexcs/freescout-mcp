<?php

// Run only against a disposable, initially empty MySQL/MariaDB or PostgreSQL test database.
$root = isset($argv[1]) ? realpath($argv[1]) : false;
if (!$root || !is_file($root.'/bootstrap/app.php')) { fwrite(STDERR, "Supply a FreeScout checkout.\n"); exit(2); }
require $root.'/vendor/autoload.php';
require dirname(__DIR__).'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_exception_handler(function ($exception) { fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n"); exit(1); });
$driver = config('database.default');
if (!$app->environment('testing') || !in_array($driver, ['mysql', 'pgsql'], true) || 'mcpserver_tag_concurrency_test' !== config('database.connections.'.$driver.'.database')) {
    fwrite(STDERR, "Requires APP_ENV=testing, DB_CONNECTION=mysql|pgsql, DB_DATABASE=mcpserver_tag_concurrency_test. Use an empty disposable database.\n"); exit(2);
}
if ('pgsql' === $driver) {
    \DB::statement("SET lock_timeout TO '10s'");
} else { \DB::statement('SET SESSION innodb_lock_wait_timeout = 10'); }
config(['mcpserver.tag_creation_enabled' => true]);

$repository = static function () {
    $context = new \Modules\McpServer\Security\McpRequestContext();
    $user = \App\User::findOrFail(1); \Auth::setUser($user);
    $context->set(new \Modules\McpServer\Security\AuthenticatedPrincipal($user, (object) ['id' => 1]));
    $repo = new \Modules\McpServer\Repositories\FreeScoutMutationRepository($context);
    $executor = new \Modules\McpServer\Mutations\MutationExecutor($context, new \Modules\McpServer\Mutations\AuditLogger($context), new \Modules\McpServer\Security\TokenCodec('concurrency-test-pepper'));
    return [$repo, new \Modules\McpServer\Mutations\MutationToolService($repo, $executor)];
};

trait McpTagLockAttemptObserver
{
    private $observe;
    public function __construct(callable $observe) { $this->observe = $observe; }
    public function compileSelect(\Illuminate\Database\Query\Builder $query)
    {
        ($this->observe)($query);
        return parent::compileSelect($query);
    }
}

if ('--worker' === ($argv[2] ?? null)) {
    try {
        [$ticket, $namesJson, $create, $action, $directory, $label, $lockTable] = array_slice($argv, 3);
        if ('pgsql' === $driver) {
            // Reproduce installations whose session default would establish a stale
            // snapshot at the real executor's earlier idempotency lookup.
            \DB::statement('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $components = $repository(); $tools = $components[1];
        $recordAttempt = function ($query) use ($directory, $label, $lockTable, $driver) {
            if ($query->from === $lockTable && !is_file($directory.'/'.$label.'-attempt')) {
                if ('pgsql' === $driver && 'read committed' !== \DB::selectOne('SHOW transaction_isolation')->transaction_isolation) {
                    throw new \RuntimeException('Tag transaction did not override the stale session isolation.');
                }
                file_put_contents($directory.'/'.$label.'-attempt.tmp', true === $query->lock ? 'for_update' : 'missing_lock');
                rename($directory.'/'.$label.'-attempt.tmp', $directory.'/'.$label.'-attempt');
            }
        };
        // Observe compilation before PDO executes the SELECT; query listeners fire only
        // after a blocked query returns and cannot synchronize the actual lock attempt.
        $grammar = 'pgsql' === $driver
            ? new class($recordAttempt) extends \Illuminate\Database\Query\Grammars\PostgresGrammar { use McpTagLockAttemptObserver; }
            : new class($recordAttempt) extends \Illuminate\Database\Query\Grammars\MySqlGrammar { use McpTagLockAttemptObserver; };
        $grammar->setTablePrefix(\DB::connection()->getTablePrefix());
        \DB::connection()->setQueryGrammar($grammar);
        \DB::listen(function ($query) use ($directory, $label, $lockTable, $driver) {
            $quotedTable = 'pgsql' === $driver ? '"'.$lockTable.'"' : '`'.$lockTable.'`';
            if (str_contains($query->sql, 'for update') && str_contains($query->sql, 'from '.$quotedTable)) {
                file_put_contents($directory.'/'.$label.'-acquired', '1');
            }
        });
        file_put_contents($directory.'/'.$label.'-ready', '1');
        $deadline = microtime(true) + 10;
        while (!is_file($directory.'/go')) {
            if (microtime(true) > $deadline) { throw new \RuntimeException('Worker start timeout.'); }
            usleep(10000);
        }
        $arguments = ['ticket_id' => (int) $ticket, 'tags' => json_decode($namesJson, true, 512, JSON_THROW_ON_ERROR), 'action' => $action, 'create_missing' => '1' === $create, 'idempotency_key' => 'tag-race-'.basename($directory).'-'.$label.'-m'];
        $result = $tools->setTicketTags($arguments);
        $replay = $tools->setTicketTags($arguments);
        if (!$replay['replayed'] || $result['tags'] !== $replay['tags']) { throw new \RuntimeException('Concurrent mutation retry did not replay its result.'); }
        exit(0);
    } catch (\Throwable $exception) { fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n"); exit(1); }
}

$tables = 'pgsql' === $driver ? \DB::select('SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = current_schema()') : \DB::select('SHOW TABLES');
if ($tables) { throw new \RuntimeException('Refusing to modify a nonempty test database.'); }
$schema = \Schema::connection($driver);
$schema->create('users', function ($t) { $t->increments('id'); $t->string('first_name'); $t->string('last_name'); $t->string('email'); $t->integer('role'); $t->integer('type'); $t->integer('status'); $t->text('permissions')->nullable(); $t->timestamps(); });
$schema->create('mailboxes', function ($t) { $t->increments('id'); $t->string('name'); $t->string('email'); $t->timestamps(); });
$schema->create('customers', function ($t) { $t->increments('id'); });
$schema->create('emails', function ($t) { $t->increments('id'); $t->integer('customer_id'); $t->string('email'); });
$schema->create('conversations', function ($t) { $t->increments('id'); $t->integer('mailbox_id'); $t->integer('customer_id')->nullable(); $t->integer('user_id')->nullable(); $t->integer('created_by_user_id')->nullable(); $t->timestamps(); });
$schema->create('tags', function ($t) { $t->increments('id'); $t->string('name')->unique(); $t->integer('counter')->default(0); $t->timestamps(); });
$schema->create('conversation_tag', function ($t) { $t->integer('conversation_id'); $t->integer('tag_id'); $t->unique(['conversation_id', 'tag_id']); });
require dirname(__DIR__).'/Database/Migrations/2026_12_07_000000_create_mcpserver_tag_locks_table.php';
(new \CreateMcpserverTagLocksTable())->up();
require dirname(__DIR__).'/Database/Migrations/2026_08_31_000000_create_mcpserver_mutation_tables.php';
(new \CreateMcpserverMutationTables())->up();
\DB::table('users')->insert(['id' => 1, 'first_name' => 'Test', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'role' => \App\User::ROLE_ADMIN, 'type' => \App\User::TYPE_USER, 'status' => \App\User::STATUS_ACTIVE]);
\DB::table('mailboxes')->insert(['id' => 1, 'name' => 'Test', 'email' => 'support@example.test']);
\DB::table('customers')->insert(['id' => 1]);
foreach ([1, 2] as $id) { \DB::table('conversations')->insert(['id' => $id, 'mailbox_id' => 1, 'customer_id' => 1]); }
foreach (['alpha', 'beta', 'gamma', 'delta', 'anchor'] as $name) {
    $tagId = \DB::table('tags')->insertGetId(['name' => $name, 'counter' => 1]);
    \DB::table('conversation_tag')->insert(['conversation_id' => 2, 'tag_id' => $tagId]);
}

$race = static function (array $operations, string $lockTable) {
    $directory = sys_get_temp_dir().'/mcp-tags-'.bin2hex(random_bytes(6)); mkdir($directory);
    $processes = []; $pipes = [];
    // Place each missing operation key in its own index gap. MariaDB's default
    // REPEATABLE READ otherwise serializes absent-key idempotency lookups before
    // both workers can reach the tag lock that this barrier is meant to exercise.
    foreach (array_keys($operations) as $index) {
        foreach (['a', 'z'] as $boundary) {
            \DB::table('mcpserver_idempotency')->insert([
                'token_id' => 1, 'tool' => 'freescout_set_ticket_tags',
                'idempotency_key' => 'tag-race-'.basename($directory).'-'.$index.'-'.$boundary,
                'request_hash' => str_repeat('0', 64), 'response_json' => '{}',
            ]);
        }
    }
    // Hold the relevant row until both independent PHP/DB connections are ready.
    \DB::beginTransaction();
    \DB::table($lockTable)->where('id', 1)->lockForUpdate()->first();
    try {
        foreach ($operations as $index => $operation) {
            $command = [PHP_BINARY, __FILE__, $GLOBALS['root'], '--worker', (string) $operation[0], json_encode($operation[1], JSON_THROW_ON_ERROR), (string) $operation[2], $operation[3], $directory, (string) $index, $lockTable];
            $processes[$index] = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$index]);
            if (!is_resource($processes[$index])) { throw new \RuntimeException('Could not start worker.'); }
            fclose($pipes[$index][0]);
        }
        $deadline = microtime(true) + 10;
        while (!is_file($directory.'/0-ready') || !is_file($directory.'/1-ready')) {
            if (microtime(true) > $deadline) { throw new \RuntimeException('Workers failed to become ready.'); }
            usleep(10000);
        }
        file_put_contents($directory.'/go', '1');
        $deadline = microtime(true) + 5;
        while (!is_file($directory.'/0-attempt') || !is_file($directory.'/1-attempt')) {
            if (microtime(true) > $deadline) { throw new \RuntimeException('Workers did not reach the expected lock attempt.'); }
            usleep(10000);
        }
        foreach ([0, 1] as $index) {
            if ('for_update' !== file_get_contents($directory.'/'.$index.'-attempt')) {
                throw new \RuntimeException('Worker did not request SELECT FOR UPDATE on '.$lockTable.'.');
            }
        }
        // Both workers have now reached the precise lock query. Neither may finish it
        // while the parent holds the same row (conversation or catalogue singleton).
        usleep(500000);
        if (is_file($directory.'/0-acquired') || is_file($directory.'/1-acquired')) {
            throw new \RuntimeException('Worker acquired '.$lockTable.' before the parent released it.');
        }
    } finally { \DB::commit(); }
    foreach ($processes as $index => $process) {
        $output = stream_get_contents($pipes[$index][1]); $error = stream_get_contents($pipes[$index][2]);
        fclose($pipes[$index][1]); fclose($pipes[$index][2]);
        if (0 !== proc_close($process)) { throw new \RuntimeException('Concurrent tag worker failed: '.$output.$error); }
    }
    foreach (glob($directory.'/*') as $path) { unlink($path); } rmdir($directory);
};

$race([[1, ['alpha'], 0, 'add'], [1, ['beta'], 0, 'add']], 'conversations');
if (2 !== \DB::table('conversation_tag')->where('conversation_id', 1)->count()) { throw new \RuntimeException('Concurrent incremental edits lost an assignment.'); }
// Conflicting replacements must produce one complete requested set, never a union.
$components = $repository();
$components[0]->setTicketTags(1, ['anchor'], 'replace');
$race([[1, ['alpha', 'gamma'], 0, 'replace'], [1, ['beta', 'delta'], 0, 'replace']], 'conversations');
$finalNames = \DB::table('tags')->join('conversation_tag', 'conversation_tag.tag_id', '=', 'tags.id')
    ->where('conversation_tag.conversation_id', 1)->orderBy('tags.name')->pluck('tags.name')->all();
if (!in_array($finalNames, [['alpha', 'gamma'], ['beta', 'delta']], true)) {
    throw new \RuntimeException('Concurrent replacements produced a partial or mixed final set.');
}
$race([[1, ['Älpha concurrent'], 1, 'add'], [2, ['älPHA CONCURRENT'], 1, 'add']], 'mcpserver_tag_locks');
$created = \DB::table('tags')->whereIn('name', ['Älpha concurrent', 'älPHA CONCURRENT'])->get();
if (1 !== count($created) || 2 !== (int) $created[0]->counter || 2 !== \DB::table('conversation_tag')->where('tag_id', $created[0]->id)->count()) {
    throw new \RuntimeException('Concurrent global creation duplicated a tag or lost an assignment.');
}
if ('mysql' === $driver) {
    foreach ([0, 1] as $entry) {
        \DB::transaction(function () use ($repository, $entry) {
            // Pin the caller's default REPEATABLE READ snapshot before tag entry.
            \DB::table('tags')->count();
            $components = $repository();
            try {
                if (0 === $entry) {
                    $components[0]->setTicketTags(1, ['Unsafe MySQL snapshot'], 'add', true);
                } else {
                    $components[1]->setTicketTags(['ticket_id' => 1, 'tags' => ['Unsafe MySQL snapshot'], 'create_missing' => true, 'idempotency_key' => 'unsafe-mysql-001']);
                }
                throw new \RuntimeException('A caller-owned MySQL snapshot was allowed.');
            } catch (\Mcp\Exception\ToolCallException $exception) {
                if (\Modules\McpServer\Support\TagEdit::OWN_TRANSACTION_REQUIRED !== $exception->getMessage()) { throw $exception; }
            }
        });
    }
    if (1 !== \DB::table('mcpserver_audit_logs')->where('idempotency_key', 'unsafe-mysql-001')->where('outcome', 'denied')->count()) { throw new \RuntimeException('Rejected MySQL transaction did not produce one denied audit.'); }
    if (\DB::table('tags')->where('name', 'Unsafe MySQL snapshot')->exists()) { throw new \RuntimeException('A rejected MySQL transaction created a tag.'); }
}
$components = $repository();
$components[1]->setTicketTags(['ticket_id' => 1, 'tags' => ['Σ', 'ς'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'unicode-fold-001']);
$components[1]->setTicketTags(['ticket_id' => 2, 'tags' => ['σ'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'unicode-fold-002']);
if (1 !== \DB::table('tags')->whereIn('name', ['Σ', 'ς', 'σ'])->count()) { throw new \RuntimeException('Full Unicode folding duplicated a tag.'); }
if ('pgsql' === $driver) {
    \DB::transaction(function () use ($repository) {
        \DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        \DB::table('mcpserver_idempotency')->count();
        $components = $repository();
        try {
            $components[1]->setTicketTags(['ticket_id' => 1, 'tags' => ['Unsafe ambient snapshot'], 'create_missing' => true, 'idempotency_key' => 'unsafe-snapshot-001']);
            throw new \RuntimeException('A caller-owned stale snapshot was allowed.');
        } catch (\Mcp\Exception\ToolCallException $exception) {
            if (\Modules\McpServer\Support\TagEdit::READ_COMMITTED_REQUIRED !== $exception->getMessage()) { throw $exception; }
        }
    });
    if (1 !== \DB::table('mcpserver_audit_logs')->where('idempotency_key', 'unsafe-snapshot-001')->count()) { throw new \RuntimeException('Rejected ambient transaction produced duplicate audits.'); }
    if (\DB::table('tags')->where('name', 'Unsafe ambient snapshot')->exists()) { throw new \RuntimeException('A rejected transaction created a tag.'); }
}
fwrite(STDOUT, "Two-connection lock attempts, conflicting replacements, incremental edits, and case-insensitive global creation passed.\n");
