<?php

if (!isset($argv[1])) {
    fwrite(STDERR, "Usage: APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: php scripts/freescout-migration-smoke.php /path/to/freescout\n");
    exit(2);
}

$root = realpath($argv[1]);
if (false === $root || !is_file($root.'/bootstrap/app.php')) {
    fwrite(STDERR, "The supplied directory is not a FreeScout checkout.\n");
    exit(2);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

if (!$app->environment('testing') || 'sqlite' !== config('database.default') || ':memory:' !== config('database.connections.sqlite.database')) {
    fwrite(STDERR, "Refusing to run unless an in-memory SQLite testing database is configured.\n");
    exit(2);
}

\Schema::create('users', function ($table) {
    $table->increments('id');
});

require dirname(__DIR__).'/Database/Migrations/2026_08_30_000000_create_mcpserver_tokens_table.php';
require dirname(__DIR__).'/Database/Migrations/2026_08_31_000000_create_mcpserver_mutation_tables.php';
require dirname(__DIR__).'/Database/Migrations/2026_09_01_000000_create_mcpserver_oauth_tables.php';
require dirname(__DIR__).'/Database/Migrations/2026_12_24_000000_add_family_id_to_mcpserver_oauth_codes_table.php';

$tokens = new \CreateMcpserverTokensTable();
$mutations = new \CreateMcpserverMutationTables();
$oauth = new \CreateMcpserverOauthTables();
$codeFamily = new \AddFamilyIdToMcpserverOauthCodesTable();
$tokens->up();
$mutations->up();
$oauth->up();
$codeFamily->up();
$codeFamily->up();

foreach (['mcpserver_tokens', 'mcpserver_audit_logs', 'mcpserver_idempotency', 'mcpserver_oauth_clients', 'mcpserver_oauth_codes', 'mcpserver_oauth_tokens'] as $table) {
    if (!\Schema::hasTable($table)) {
        throw new \RuntimeException('Migration did not create '.$table.'.');
    }
}
require dirname(__DIR__).'/Database/Migrations/2026_12_24_000001_add_client_indexes_to_mcpserver_oauth_tables.php';
$clientIndexes = new \AddClientIndexesToMcpserverOauthTables();
$countClientIndexes = static function (string $table): int {
    return count(array_filter(\Schema::getConnection()->getDoctrineSchemaManager()->listTableIndexes($table), static function ($index) {
        return ['client_record_id'] === $index->getColumns();
    }));
};
foreach (['up' => 1, 'down' => 0] as $direction => $expected) {
    $clientIndexes->$direction();
    $clientIndexes->$direction();
    foreach (['mcpserver_oauth_codes', 'mcpserver_oauth_tokens'] as $table) {
        if ($expected !== $countClientIndexes($table)) {
            throw new \RuntimeException('OAuth client index migration '.$direction.' left the wrong indexes on '.$table.'.');
        }
    }
}
$clientIndexes->up();
foreach (['tool', 'outcome', 'argument_meta', 'error_code'] as $column) {
    if (!\Schema::hasColumn('mcpserver_audit_logs', $column)) {
        throw new \RuntimeException('Audit migration is missing '.$column.'.');
    }
}
if (!\Schema::hasColumn('mcpserver_oauth_codes', 'family_id')) {
    throw new \RuntimeException('OAuth code migration is missing family_id.');
}

$codeFamily->down();
$codeFamily->down();
if (\Schema::hasColumn('mcpserver_oauth_codes', 'family_id') || !\Schema::hasColumn('mcpserver_oauth_codes', 'consumed_at')) {
    throw new \RuntimeException('OAuth code migration rollback did not remove only family_id.');
}
$oauth->down();
$mutations->down();
$tokens->down();
if (\Schema::hasTable('mcpserver_audit_logs') || \Schema::hasTable('mcpserver_idempotency') || \Schema::hasTable('mcpserver_tokens') || \Schema::hasTable('mcpserver_oauth_clients')) {
    throw new \RuntimeException('Migration rollback did not remove module tables.');
}

fwrite(STDOUT, "FreeScout OAuth, mutation, and token migrations passed on SQLite.\n");
