<?php

namespace Modules\McpServer\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Modules\McpServer\Entities\McpAuditLog;
use Modules\McpServer\Entities\McpIdempotency;
use Modules\McpServer\Entities\McpOAuthClient;
use Modules\McpServer\Entities\McpOAuthCode;
use Modules\McpServer\Entities\McpOAuthToken;
use Modules\McpServer\Support\RetentionPolicy;

final class PruneCommand extends Command
{
    private const CHUNK_SIZE = 500;

    protected $signature = 'mcpserver:prune
        {--dry-run : Only report how many rows would be deleted}';

    protected $description = 'Delete expired OAuth data, unused OAuth clients, and old idempotency and audit rows of the FreeScout MCP module';

    public function handle()
    {
        $policy = new RetentionPolicy((array) config('mcpserver.retention', []), Carbon::now());

        // Clients come after codes and tokens so that a client whose last code
        // or token was just removed can go in the same run.
        $this->prune('OAuth authorization codes', $policy->oauthCutoff(), function (string $cutoff) {
            return McpOAuthCode::where('expires_at', '<', $cutoff);
        });
        $this->prune('OAuth tokens', $policy->oauthCutoff(), function (string $cutoff) {
            return $this->deadFamilyTokens($cutoff);
        });
        $this->prune('unused OAuth clients', $policy->unusedClientCutoff(), function (string $cutoff) {
            return $this->unusedClients($cutoff);
        }, true);
        $this->prune('idempotency rows', $policy->idempotencyCutoff(), function (string $cutoff) {
            return McpIdempotency::where('completed_at', '<', $cutoff);
        });
        $this->prune('audit rows', $policy->auditCutoff(), function (string $cutoff) {
            return McpAuditLog::where('created_at', '<', $cutoff);
        });

        return 0;
    }

    /**
     * @param callable(string): \Illuminate\Database\Eloquent\Builder $query
     * @param bool $recheck Lock the rows and check the conditions again before deleting, for rows that can come back into use.
     */
    private function prune(string $label, ?string $cutoff, callable $query, bool $recheck = false): void
    {
        if (null === $cutoff) {
            $this->line('Keeping all '.$label.' (retention is 0, empty or not a whole number).');

            return;
        }
        if ($this->option('dry-run')) {
            $this->line('Would delete '.$query($cutoff)->count().' '.$label.'.');

            return;
        }

        $deleted = 0;
        $lastId = 0;
        do {
            $ids = $query($cutoff)->where('id', '>', $lastId)->orderBy('id')->limit(self::CHUNK_SIZE)->pluck('id')->all();
            if ([] === $ids) {
                break;
            }
            $lastId = end($ids);
            $deleted += $recheck
                ? $this->deleteLocked($query, $cutoff, $ids)
                : $query($cutoff)->getModel()->newQuery()->whereIn('id', $ids)->delete();
        } while (count($ids) === self::CHUNK_SIZE);

        $this->line('Deleted '.$deleted.' '.$label.'.');
    }

    /**
     * Inserting a code or token takes a shared lock on its client row, so once
     * the clients are locked none can be added until this transaction ends. The
     * conditions have to be checked in a later statement than the one that waits
     * for the lock: PostgreSQL does not re-evaluate a DELETE that waited for a
     * row which was only locked, and would cascade to a code committed meanwhile.
     *
     * @param callable(string): \Illuminate\Database\Eloquent\Builder $query
     * @param int[] $ids
     */
    private function deleteLocked(callable $query, string $cutoff, array $ids): int
    {
        return (int) \DB::transaction(function () use ($query, $cutoff, $ids) {
            $query($cutoff)->getModel()->newQuery()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');

            return $query($cutoff)->whereIn('id', $ids)->delete();
        }, 3);
    }

    /**
     * Tokens are removed by whole family. While one token of a family is live or
     * only recently dead, its rotated refresh tokens are still needed to detect
     * reuse, and its first row identifies the connection.
     */
    private function deadFamilyTokens(string $cutoff)
    {
        $query = McpOAuthToken::whereNotExists(function ($live) use ($cutoff) {
            $live->selectRaw('1')
                ->from('mcpserver_oauth_tokens as live')
                ->whereColumn('live.family_id', 'mcpserver_oauth_tokens.family_id')
                ->where('live.expires_at', '>=', $cutoff)
                ->where(function ($revoked) use ($cutoff) {
                    $revoked->whereNull('live.revoked_at')->orWhere('live.revoked_at', '>=', $cutoff);
                });
        });

        // Older MySQL and MariaDB versions restart AUTO_INCREMENT from the highest
        // remaining id. Token ids scope idempotency and audit rows, so keep the
        // newest family to stop an id from being issued twice.
        $newest = McpOAuthToken::orderBy('id', 'desc')->value('family_id');

        return null === $newest ? $query : $query->where('family_id', '!=', $newest);
    }

    private function unusedClients(string $cutoff)
    {
        $query = McpOAuthClient::where('source', 'dcr')->where('created_at', '<', $cutoff);
        foreach (['mcpserver_oauth_codes', 'mcpserver_oauth_tokens'] as $table) {
            $query->whereNotExists(function ($used) use ($table) {
                $used->selectRaw('1')->from($table)->whereColumn($table.'.client_record_id', 'mcpserver_oauth_clients.id');
            });
        }

        return $query;
    }
}
