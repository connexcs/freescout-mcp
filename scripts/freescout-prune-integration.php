<?php

if (!isset($argv[1])) {
    fwrite(STDERR, "Usage: APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: php scripts/freescout-prune-integration.php /path/to/freescout\n");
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
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
// FreeScout's own handler prints the exception but exits with status 0.
set_exception_handler(static function ($exception) { fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n"); exit(1); });

if (!$app->environment('testing') || 'sqlite' !== config('database.default') || ':memory:' !== config('database.connections.sqlite.database')) {
    fwrite(STDERR, "Refusing to run unless an in-memory SQLite testing database is configured.\n");
    exit(2);
}

// SQLite serializes writers and ignores FOR UPDATE, so this script cannot cover a
// client being used while the command runs.
\Schema::create('users', function ($table) {
    $table->increments('id');
});
require dirname(__DIR__).'/Database/Migrations/2026_08_31_000000_create_mcpserver_mutation_tables.php';
require dirname(__DIR__).'/Database/Migrations/2026_09_01_000000_create_mcpserver_oauth_tables.php';
require dirname(__DIR__).'/Database/Migrations/2026_12_24_000001_add_client_indexes_to_mcpserver_oauth_tables.php';
(new \CreateMcpserverMutationTables())->up();
(new \CreateMcpserverOauthTables())->up();
(new \AddClientIndexesToMcpserverOauthTables())->up();
\DB::statement('PRAGMA foreign_keys = ON');
\DB::table('users')->insert(['id' => 1]);

// A fixed clock makes the rows exactly at a cut-off and one second past it exact.
\Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2030, 6, 15, 12, 0, 0));
$ago = static function (int $days, int $seconds = 0): string {
    return \Carbon\Carbon::now()->subDays($days)->subSeconds($seconds)->format('Y-m-d H:i:s');
};
$future = $ago(-1);

$tables = ['mcpserver_oauth_clients', 'mcpserver_oauth_codes', 'mcpserver_oauth_tokens', 'mcpserver_idempotency', 'mcpserver_audit_logs'];
$snapshot = static function () use ($tables): array {
    $rows = [];
    foreach ($tables as $table) {
        $rows[$table] = \DB::table($table)->orderBy('id')->get()->toJson();
    }

    return $rows;
};
$same = static function ($expected, $actual, string $what): void {
    if ($expected !== $actual) {
        throw new \RuntimeException($what.' Expected '.json_encode($expected).', got '.json_encode($actual).'.');
    }
};
$insert = static function (string $table, array $rows): void {
    foreach (array_chunk($rows, 50) as $chunk) {
        \DB::table($table)->insert($chunk);
    }
};
$sequence = 0;
$client = static function (string $name, string $createdAt, string $source = 'dcr'): array {
    return ['client_id' => $name, 'client_id_hash' => hash('sha256', $name), 'client_name' => $name, 'redirect_uris' => '[]', 'source' => $source, 'created_at' => $createdAt];
};
$addClient = static function (string $name, string $createdAt, string $source = 'dcr') use ($client): int {
    return \DB::table('mcpserver_oauth_clients')->insertGetId($client($name, $createdAt, $source));
};
$code = static function (int $clientId, string $label, string $expiresAt) use (&$sequence): array {
    return ['user_id' => 1, 'client_record_id' => $clientId, 'selector' => 'c'.++$sequence, 'secret_hash' => $label, 'redirect_uri' => 'r', 'resource' => 'r', 'scopes' => 's', 'code_challenge' => 'c', 'expires_at' => $expiresAt];
};
$token = static function (int $clientId, string $family, string $expiresAt, ?string $revokedAt = null) use (&$sequence): array {
    return ['user_id' => 1, 'client_record_id' => $clientId, 'type' => 'refresh', 'selector' => 't'.++$sequence, 'secret_hash' => 'h', 'family_id' => $family, 'resource' => 'r', 'scopes' => 's', 'expires_at' => $expiresAt, 'revoked_at' => $revokedAt];
};
$idempotency = static function (string $key, ?string $completedAt, string $createdAt): array {
    return ['token_id' => 1, 'tool' => 't', 'idempotency_key' => $key, 'request_hash' => 'h', 'completed_at' => $completedAt, 'created_at' => $createdAt];
};
$audit = static function (string $key, string $createdAt): array {
    return ['tool' => 't', 'target_type' => 'ticket', 'outcome' => 'success', 'idempotency_key' => $key, 'created_at' => $createdAt];
};
$families = static function (): array {
    return \DB::table('mcpserver_oauth_tokens')->selectRaw('family_id, count(*) as total')->groupBy('family_id')->orderBy('family_id')
        ->pluck('total', 'family_id')->map(static function ($total) { return (int) $total; })->all();
};
$names = static function (string $table, string $column): array {
    return \DB::table($table)->orderBy($column)->pluck($column)->all();
};

$deletes = [];
\DB::listen(static function ($query) use (&$deletes) {
    if (preg_match('/^delete from "(\w+)"/', $query->sql, $match)) {
        $deletes[$match[1]][] = count($query->bindings);
    }
});
\Artisan::registerCommand(new \Modules\McpServer\Console\PruneCommand());
$prune = static function (array $retention, bool $dryRun = false) use (&$deletes): array {
    config(['mcpserver.retention' => $retention]);
    $deletes = [];
    if (0 !== \Artisan::call('mcpserver:prune', $dryRun ? ['--dry-run' => true] : [])) {
        throw new \RuntimeException('Prune did not exit successfully.');
    }

    return explode("\n", trim(\Artisan::output()));
};
$report = static function (string $verb, array $counts): array {
    return array_map(static function (int $count, string $label) use ($verb): string {
        return $verb.' '.$count.' '.$label.'.';
    }, $counts, ['OAuth authorization codes', 'OAuth tokens', 'unused OAuth clients', 'idempotency rows', 'audit rows']);
};
$keptAudit = 'Keeping all audit rows (retention is 0, empty or not a whole number).';

// Boundaries: a row exactly at its cut-off stays, one second older goes.
$addClient('unused-old', $ago(7, 1));
$addClient('unused-at-cutoff', $ago(7));
$addClient('unused-new', $ago(0));
$addClient('unused-cimd', $ago(400), 'cimd');
$expiredOnly = $addClient('only-old-code', $ago(400));
$codeUser = $addClient('has-code', $ago(400));
$tokenUser = $addClient('has-token', $ago(400));
$insert('mcpserver_oauth_codes', [
    $code($expiredOnly, 'past-cutoff', $ago(30, 1)),
    $code($codeUser, 'at-cutoff', $ago(30)),
    $code($codeUser, 'unexpired', $future),
]);
$insert('mcpserver_oauth_tokens', [
    $token($tokenUser, 'dead-expired', $ago(30, 1)),
    $token($tokenUser, 'dead-expired', $ago(90)),
    $token($tokenUser, 'dead-revoked', $future, $ago(30, 1)),
    $token($tokenUser, 'dead-mixed', $ago(30, 1)),
    $token($tokenUser, 'dead-mixed', $future, $ago(30, 1)),
    $token($tokenUser, 'expired-at-cutoff', $ago(90), $ago(90)),
    $token($tokenUser, 'expired-at-cutoff', $ago(30)),
    $token($tokenUser, 'revoked-at-cutoff', $ago(90), $ago(90)),
    $token($tokenUser, 'revoked-at-cutoff', $future, $ago(30)),
    $token($tokenUser, 'live', $ago(90), $ago(90)),
    $token($tokenUser, 'live', $future, $ago(90)),
    $token($tokenUser, 'live', $future),
    $token($tokenUser, 'newest-dead', $ago(90)),
    $token($tokenUser, 'newest-dead', $ago(90), $ago(90)),
]);
$insert('mcpserver_idempotency', [
    $idempotency('past-cutoff', $ago(30, 1), $ago(30, 1)),
    $idempotency('at-cutoff', $ago(30), $ago(31)),
    $idempotency('never-completed', null, $ago(400)),
]);
$insert('mcpserver_audit_logs', [$audit('past-cutoff', $ago(365, 1)), $audit('at-cutoff', $ago(365)), $audit('recent', $ago(1))]);

$keepAudit = ['oauth_days' => '30', 'unused_client_days' => 7, 'idempotency_days' => '30', 'audit_days' => '0'];
$withAudit = ['audit_days' => 365] + $keepAudit;

$before = $snapshot();
foreach (['0', 0, '', null, '-1', -1, '3.5', 3.5, ' 30', '030', '30days', true] as $value) {
    $lines = $prune(array_fill_keys(array_keys($keepAudit), $value));
    $same(5, count(preg_grep('/^Keeping all /', $lines)), 'Retention '.json_encode($value).' did not report keeping every kind of row.');
    $same($before, $snapshot(), 'Retention '.json_encode($value).' changed rows.');
}
$same(5, count(preg_grep('/^Keeping all /', $prune([]))), 'Missing retention settings did not keep every kind of row.');
$same($before, $snapshot(), 'Missing retention settings changed rows.');

// A dry run cannot count the client that becomes unused once its old code is deleted.
$same($report('Would delete', [1, 5, 1, 1, 1]), $prune($withAudit, true), 'Dry run reported the wrong counts.');
$same($before, $snapshot(), 'Dry run changed rows.');
$same([], $deletes, 'Dry run issued a delete.');

$same(array_merge(array_slice($report('Deleted', [1, 5, 2, 1, 0]), 0, 4), [$keptAudit]), $prune($keepAudit), 'Prune reported the wrong counts.');
$same(['has-code', 'has-token', 'unused-at-cutoff', 'unused-cimd', 'unused-new'], $names('mcpserver_oauth_clients', 'client_id'), 'Prune kept the wrong clients.');
$same(['at-cutoff', 'unexpired'], $names('mcpserver_oauth_codes', 'secret_hash'), 'Prune kept the wrong codes.');
$same(['expired-at-cutoff' => 2, 'live' => 3, 'newest-dead' => 2, 'revoked-at-cutoff' => 2], $families(), 'Prune kept the wrong token families.');
$same(['at-cutoff', 'never-completed'], $names('mcpserver_idempotency', 'idempotency_key'), 'Prune kept the wrong idempotency rows.');
$same($before['mcpserver_audit_logs'], $snapshot()['mcpserver_audit_logs'], 'Audit rows changed without an audit retention.');

$same($report('Deleted', [0, 0, 0, 0, 1]), $prune($withAudit), 'A second run with an audit retention deleted the wrong rows.');
$same(['at-cutoff', 'recent'], $names('mcpserver_audit_logs', 'idempotency_key'), 'Prune kept the wrong audit rows.');

// The formerly newest family goes once a newer one exists.
$insert('mcpserver_oauth_tokens', [$token($tokenUser, 'newer', $future)]);
$same($report('Deleted', [0, 2, 0, 0, 0]), $prune($withAudit), 'Prune did not release the formerly newest family.');

// Rows to delete span several chunks, with rows to keep in between.
$bulk = array_fill_keys($tables, []);
$chunkClient = $addClient('chunk-user', $ago(400));
for ($i = 0; $i < 1201; $i++) {
    $bulk['mcpserver_oauth_clients'][] = $client('chunk-'.$i, $ago(8));
    $bulk['mcpserver_oauth_tokens'][] = $token($chunkClient, 'chunk-dead', $ago(31));
    $bulk['mcpserver_idempotency'][] = $idempotency('chunk-'.$i, $ago(31), $ago(31));
    $bulk['mcpserver_audit_logs'][] = $audit('chunk-'.$i, $ago(366));
    if ($i < 1000) {
        $bulk['mcpserver_oauth_codes'][] = $code($chunkClient, 'chunk', $ago(31));
    }
    if (0 === $i % 400) {
        $bulk['mcpserver_oauth_clients'][] = $client('keep-'.$i, $ago(6));
        $bulk['mcpserver_oauth_tokens'][] = $token($chunkClient, 'keep', $future);
        $bulk['mcpserver_idempotency'][] = $idempotency('keep-'.$i, $ago(29), $ago(29));
        $bulk['mcpserver_audit_logs'][] = $audit('keep-'.$i, $ago(364));
        $bulk['mcpserver_oauth_codes'][] = $code($chunkClient, 'keep', $future);
    }
}
$expected = [];
foreach ($bulk as $table => $rows) {
    $expected[$table] = \DB::table($table)->count() + 4;
    $insert($table, $rows);
}
$same($report('Would delete', [1000, 1201, 1201, 1201, 1201]), $prune($withAudit, true), 'Dry run reported the wrong counts for several chunks.');
$same($report('Deleted', [1000, 1201, 1201, 1201, 1201]), $prune($withAudit), 'Prune did not delete every chunk.');
foreach ($expected as $table => $count) {
    $same($count, \DB::table($table)->count(), 'Prune left the wrong number of rows in '.$table.'.');
    $same('mcpserver_oauth_codes' === $table ? 2 : 3, count($deletes[$table]), 'Prune used the wrong number of deletes on '.$table.'.');
}
$same([500, 500, 201], $deletes['mcpserver_idempotency'], 'Prune deleted chunks of the wrong size.');

// Deleting a client does cascade here, so a client deleted by mistake above would
// have taken its codes and tokens with it.
$cascade = $addClient('cascade', $ago(0));
$insert('mcpserver_oauth_codes', [$code($cascade, 'cascade', $future)]);
$insert('mcpserver_oauth_tokens', [$token($cascade, 'cascade', $future)]);
\DB::table('mcpserver_oauth_clients')->where('id', $cascade)->delete();
$same([0, 0], [
    \DB::table('mcpserver_oauth_codes')->where('client_record_id', $cascade)->count(),
    \DB::table('mcpserver_oauth_tokens')->where('client_record_id', $cascade)->count(),
], 'Deleting a client did not cascade to its codes and tokens.');

fwrite(STDOUT, "FreeScout MCP prune dry-run, cut-off, token-family, client, cascade, audit, retention, and chunking checks passed on SQLite.\n");
