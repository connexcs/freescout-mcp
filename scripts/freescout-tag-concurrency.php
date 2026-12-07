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
        [$ticket, $name, $create, $directory, $label] = array_slice($argv, 3);
        $repo = $repository();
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
        $repo->setTicketTags((int) $ticket, [$name], 'add', '1' === $create);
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
foreach (['alpha', 'beta'] as $name) {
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
            $command = array_merge([PHP_BINARY, __FILE__, $GLOBALS['root'], '--worker'], array_map('strval', $operation), [$directory, (string) $index]);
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
        // Both same-ticket workers must still be blocked by the conversation lock.
        // Cross-ticket workers may acquire their conversation but not the catalogue.
        usleep(500000);
        if ('conversations' === $lockTable && (is_file($directory.'/0-acquired') || is_file($directory.'/1-acquired'))) {
            throw new \RuntimeException('Conversation row was not locked before tag editing.');
        }
    } finally { \DB::commit(); }
    foreach ($processes as $index => $process) {
        $output = stream_get_contents($pipes[$index][1]); $error = stream_get_contents($pipes[$index][2]);
        fclose($pipes[$index][1]); fclose($pipes[$index][2]);
        if (0 !== proc_close($process)) { throw new \RuntimeException('Concurrent tag worker failed: '.$output.$error); }
    }
    foreach (glob($directory.'/*') as $path) { unlink($path); } rmdir($directory);
};

$race([[1, 'alpha', 0], [1, 'beta', 0]], 'conversations');
if (2 !== \DB::table('conversation_tag')->where('conversation_id', 1)->count()) { throw new \RuntimeException('Concurrent incremental edits lost an assignment.'); }
$race([[1, 'Älpha concurrent', 1], [2, 'älPHA CONCURRENT', 1]], 'mcpserver_tag_locks');
$created = \DB::table('tags')->whereRaw('LOWER(name) = ?', ['älpha concurrent'])->get();
if (1 !== count($created) || 2 !== (int) $created[0]->counter || 2 !== \DB::table('conversation_tag')->where('tag_id', $created[0]->id)->count()) {
    throw new \RuntimeException('Concurrent global creation duplicated a tag or lost an assignment.');
}
fwrite(STDOUT, "Two-connection concurrent tag edits and case-insensitive global creation passed.\n");
