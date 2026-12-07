<?php

// Dispatch only into an isolated in-memory queue. Never consumes a job or upgrades files.
$root = isset($argv[1]) ? realpath($argv[1]) : false;
$module = isset($argv[2]) ? realpath($argv[2]) : dirname(__DIR__);
if (!$root || !$module || !is_file($root.'/bootstrap/app.php')) { fwrite(STDERR, "Supply FreeScout and module roots.\n"); exit(2); }
require $root.'/vendor/autoload.php';
require $module.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_exception_handler(function ($exception) { fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n"); exit(1); });
if (!$app->environment('testing') || 'sqlite' !== config('database.default') || ':memory:' !== config('database.connections.sqlite.database')) {
    fwrite(STDERR, "Requires APP_ENV=testing, DB_CONNECTION=sqlite and DB_DATABASE=:memory:.\n"); exit(2);
}
\Schema::create('jobs', function ($table) {
    $table->increments('id'); $table->string('queue'); $table->longText('payload');
    $table->unsignedTinyInteger('attempts'); $table->unsignedInteger('reserved_at')->nullable();
    $table->unsignedInteger('available_at'); $table->unsignedInteger('created_at');
});
config(['queue.default' => 'database', 'queue.connections.database' => [
    'driver' => 'database', 'table' => 'jobs', 'queue' => 'custom-module-updates', 'retry_after' => 1600,
]]);
config(['mcpserver.upgrade_traffic_gate_ready' => true, 'queue.default' => 'background', 'queue.connections.background' => ['driver' => 'sync']]);
$blocked = \Modules\McpServer\Upgrade\UpgraderFactory::panel()->startBlockedReason();
if (!is_string($blocked) || false === strpos($blocked, 'queue driver is "sync"')) {
    throw new \RuntimeException('A custom-named synchronous connection was not rejected.');
}
config(['queue.default' => 'database']);
$app->make(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch(new \Modules\McpServer\Jobs\UpgradeModuleJob('queue-routing-test'));
$queued = \DB::table('jobs')->first();
if (!$queued || 'custom-module-updates' !== $queued->queue || 1 !== \DB::table('jobs')->count()) {
    throw new \RuntimeException('Upgrade dispatch did not inherit the configured connection queue.');
}
// Consume only a harmless probe; the real upgrade payload above is never executed.
\DB::table('jobs')->delete();
class McpUpgradeWorkerRetirementProbe implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Bus\Queueable;
    public function handle() { \Modules\McpServer\Upgrade\UpgraderFactory::retireWorker(); }
}
$app->make(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch(new McpUpgradeWorkerRetirementProbe());
$worker = $app->make('queue.worker');
$worker->runNextJob('database', 'custom-module-updates', new \Illuminate\Queue\WorkerOptions());
if (!$worker->shouldQuit || 0 !== \DB::table('jobs')->count()) {
    throw new \RuntimeException('Worker retirement did not allow acknowledgement before exit.');
}
fwrite(STDOUT, "Configured queue routing and acknowledged worker retirement passed; no upgrade executed.\n");
