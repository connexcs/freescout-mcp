<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting an OAuth client cascades to its codes and tokens. MySQL and MariaDB
 * index a foreign key automatically; PostgreSQL and SQLite do not, and would
 * scan both tables once for every deleted client.
 */
class AddClientIndexesToMcpserverOauthTables extends Migration
{
    private const TABLES = ['mcpserver_oauth_codes', 'mcpserver_oauth_tokens'];

    public function up()
    {
        foreach (self::TABLES as $name) {
            foreach ($this->indexes($name) as $index) {
                if ('client_record_id' === $index->getColumns()[0]) {
                    continue 2;
                }
            }
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->index('client_record_id', $name.'_client_record_id_index');
            });
        }
    }

    public function down()
    {
        foreach (self::TABLES as $name) {
            if (!isset($this->indexes($name)[$name.'_client_record_id_index'])) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex($name.'_client_record_id_index');
            });
        }
    }

    /** @return array<string, \Doctrine\DBAL\Schema\Index> keyed by lower-case index name */
    private function indexes(string $table): array
    {
        $connection = Schema::getConnection();

        return $connection->getDoctrineSchemaManager()->listTableIndexes($connection->getTablePrefix().$table);
    }
}
