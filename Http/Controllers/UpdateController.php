<?php

namespace Modules\McpServer\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\McpServer\Jobs\UpgradeModuleJob;
use Modules\McpServer\Upgrade\UpgraderFactory;

/**
 * Administrator-only update actions for the settings page. They answer in FreeScout's
 * own ajax shape ({status, msg, msg_success}) so fsAjax() and its floating alerts work.
 */
final class UpdateController extends Controller
{
    public function check()
    {
        $this->authorizeAdmin();

        $state = UpgraderFactory::checker()->state(true);

        if ($state['error'] !== null && $state['latest'] === null) {
            return $this->error(__('Could not check for updates: :error', ['error' => $state['error']]));
        }
        if ($state['error'] !== null) {
            return $this->error(__('The check failed (:error). Showing the last known result.', ['error' => $state['error']]));
        }

        return $this->success($state['update_available']
            ? __('A newer module version is available')
            : __('You have the latest version installed'), [
            'new_version_available' => $state['update_available'],
        ]);
    }

    public function start(Request $request)
    {
        $this->authorizeAdmin();

        if (!$request->input('confirm_backup')) {
            return $this->error(__('Please confirm that you have a database backup before updating.'));
        }

        $reason = UpgraderFactory::panel()->startBlockedReason();
        if ($reason !== null) {
            return $this->error($reason);
        }

        $user = auth()->user();
        $name = trim($user->first_name.' '.$user->last_name) ?: (string) $user->email;
        $status = UpgraderFactory::status();
        try {
            $queued = $status->tryQueue($name);
        } catch (\Modules\McpServer\Upgrade\UpgradeException $exception) {
            return $this->error(__('Cannot save the update request. Check upgrade storage permissions.'));
        }
        if (!$queued) {
            return $this->error(__('An update is already queued or running.'));
        }

        try {
            UpgradeModuleJob::dispatch($status->queuedId());
        } catch (\Throwable $e) {
            if (!$status->failQueuedDispatch($status->queuedId(), 'Could not queue the update job ('.get_class($e).').')) {
                return $this->success(__('Dispatch confirmation failed after the request changed state. Refreshing the update status.'));
            }

            return $this->error(__('Could not queue the update job. Check the queue configuration.'));
        }

        return $this->success(__('Update queued. The configured background queue worker must be running to process it.'));
    }

    public function status()
    {
        $this->authorizeAdmin();

        return response()->json(UpgraderFactory::panel()->statusPayload())->header('Cache-Control', 'no-store');
    }

    private function authorizeAdmin(): void
    {
        $user = auth()->user();
        if (!$user || !$user->isAdmin()) {
            abort(403);
        }
    }

    /** @param array<string, mixed> $extra */
    private function success(string $message, array $extra = [])
    {
        return response()->json(array_merge(['status' => 'success', 'msg_success' => $message], $extra));
    }

    private function error(string $message)
    {
        return response()->json(['status' => 'error', 'msg' => $message]);
    }
}
