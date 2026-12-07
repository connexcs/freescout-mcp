<?php

// Run only against a disposable, initially empty MySQL/MariaDB test database.
$root = isset($argv[1]) ? realpath($argv[1]) : false;
if (!$root || !is_file($root.'/bootstrap/app.php')) { fwrite(STDERR, "Supply a FreeScout checkout.\n"); exit(2); }
require $root.'/vendor/autoload.php';
require dirname(__DIR__).'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_exception_handler(function ($exception) { fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n"); exit(1); });
if (!$app->environment('testing') || 'mysql' !== config('database.default') || 'mcpserver_tag_concurrency_test' !== config('database.connections.mysql.database')) {
    fwrite(STDERR, "Requires APP_ENV=testing, DB_CONNECTION=mysql, DB_DATABASE=mcpserver_tag_concurrency_test. Use an empty disposable database.\n"); exit(2);
}
\DB::statement('SET SESSION innodb_lock_wait_timeout = 10');
config(['mcpserver.tag_creation_enabled' => true]);

$repository = static function () {
    $context = new \Modules\McpServer\Security\McpRequestContext();
    $user = \App\User::findOrFail(1); \Auth::setUser($user);
    $context->set(new \Modules\McpServer\Security\AuthenticatedPrincipal($user, (object) ['id' => 1]));
    return new \Modules\McpServer\Repositories\FreeScoutMutationRepository($context);
};

if ('--worker' === ($argv[2] ?? null)) {
    try {
        [$ticket, $namesJson, $create, $action, $directory, $label, $lockTable] = array_slice($argv, 3);
        $repo = $repository();
        $recordAttempt = function ($query) use ($directory, $label, $lockTable) {
            if ($query->from === $lockTable && !is_file($directory.'/'.$label.'-attempt')) {
                file_put_contents($directory.'/'.$label.'-attempt.tmp', true === $query->lock ? 'for_update' : 'missing_lock');
                rename($directory.'/'.$label.'-attempt.tmp', $directory.'/'.$label.'-attempt');
            }
        };
        // Observe compilation before PDO executes the SELECT; query listeners fire only
        // after a blocked query returns and cannot synchronize the actual lock attempt.
        $grammar = new class($recordAttempt) extends \Illuminate\Database\Query\Grammars\MySqlGrammar {
            private $observe;
            public function __construct(callable $observe) { $this->observe = $observe; }
            public function compileSelect(\Illuminate\Database\Query\Builder $query)
            {
                ($this->observe)($query);
                return parent::compileSelect($query);
            }
        };
        $grammar->setTablePrefix(\DB::connection()->getTablePrefix());
        \DB::connection()->setQueryGrammar($grammar);
        \DB::listen(function ($query) use ($directory, $label) {
            if (str_contains($query->sql, 'for update')) {
                file_put_contents($directory.'/'.$label.'-acquired', '1');
            }
        });
        file_put_contents($directory.'/'.$label.'-ready', '1');
        $deadline = microtime(true) + 10;
        while (!is_file($directory.'/go')) {
            if (microtime(true) > $deadline) { throw new \RuntimeException('Worker start timeout.'); }
            usleep(10000);
        }
        $repo->setTicketTags((int) $ticket, json_decode($namesJson, true, 512, JSON_THROW_ON_ERROR), $action, '1' === $create);
        exit(0);
    } catch (\Throwable $exception) { fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n"); exit(1); }
}

if (\DB::select('SHOW TABLES')) { throw new \RuntimeException('Refusing to modify a nonempty test database.'); }
$schema = \Schema::connection('mysql');
$schema->create('users', function ($t) { $t->increments('id'); $t->string('first_name'); $t->string('last_name'); $t->string('email'); $t->integer('role'); $t->integer('type'); $t->integer('status'); $t->text('permissions')->nullable(); $t->timestamps(); });
$schema->create('mailboxes', function ($t) { $t->increments('id'); $t->string('name'); $t->string('email'); $t->timestamps(); });
$schema->create('customers', function ($t) { $t->increments('id'); });
$schema->create('emails', function ($t) { $t->increments('id'); $t->integer('customer_id'); $t->string('email'); });
$schema->create('conversations', function ($t) { $t->increments('id'); $t->integer('mailbox_id'); $t->integer('customer_id')->nullable(); $t->integer('user_id')->nullable(); $t->integer('created_by_user_id')->nullable(); $t->timestamps(); });
$schema->create('tags', function ($t) { $t->increments('id'); $t->string('name')->unique(); $t->integer('counter')->default(0); $t->timestamps(); });
$schema->create('conversation_tag', function ($t) { $t->integer('conversation_id'); $t->integer('tag_id'); $t->unique(['conversation_id', 'tag_id']); });
require dirname(__DIR__).'/Database/Migrations/2026_12_07_000000_create_mcpserver_tag_locks_table.php';
(new \CreateMcpserverTagLocksTable())->up();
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
$repository()->setTicketTags(1, ['anchor'], 'replace');
$race([[1, ['alpha', 'gamma'], 0, 'replace'], [1, ['beta', 'delta'], 0, 'replace']], 'conversations');
$finalNames = \DB::table('tags')->join('conversation_tag', 'conversation_tag.tag_id', '=', 'tags.id')
    ->where('conversation_tag.conversation_id', 1)->orderBy('tags.name')->pluck('tags.name')->all();
if (!in_array($finalNames, [['alpha', 'gamma'], ['beta', 'delta']], true)) {
    throw new \RuntimeException('Concurrent replacements produced a partial or mixed final set.');
}
$race([[1, ['Älpha concurrent'], 1, 'add'], [2, ['älPHA CONCURRENT'], 1, 'add']], 'mcpserver_tag_locks');
$created = \DB::table('tags')->whereRaw('LOWER(name) = ?', ['älpha concurrent'])->get();
if (1 !== count($created) || 2 !== (int) $created[0]->counter || 2 !== \DB::table('conversation_tag')->where('tag_id', $created[0]->id)->count()) {
    throw new \RuntimeException('Concurrent global creation duplicated a tag or lost an assignment.');
}
fwrite(STDOUT, "Two-connection lock attempts, conflicting replacements, incremental edits, and case-insensitive global creation passed.\n");
