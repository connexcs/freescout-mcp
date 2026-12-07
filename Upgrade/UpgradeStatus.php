<?php

namespace Modules\McpServer\Upgrade;

/**
 * Where an update stands, as a small JSON file under storage/ (outside Modules/, so it
 * survives the directory swap). One writer at a time: the queued job, or the click that
 * queues it (guarded by tryQueue()).
 */
final class UpgradeStatus
{
    public const STALE_AFTER_SECONDS = 1800;

    private const STATES = ['idle', 'queued', 'running', 'succeeded', 'failed'];
    private const MAX_LOG_LINES = 30;
    private const MAX_TEXT = 800;

    private $path;
    private $jobId;
    private $queuedId;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    /** @return array{state: string, since: int, by: string, message: string, from: string, to: string, log: list<string>} */
    public function read(): array
    {
        $data = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : null;
        $data = is_array($data) ? $data : [];
        $state = in_array($data['state'] ?? null, self::STATES, true) ? $data['state'] : 'idle';

        return [
            'state' => $state,
            'job_id' => (string) ($data['job_id'] ?? ''),
            'worker_pid' => (int) ($data['worker_pid'] ?? 0),
            'since' => (int) ($data['since'] ?? 0),
            'by' => (string) ($data['by'] ?? ''),
            'message' => (string) ($data['message'] ?? ''),
            'from' => (string) ($data['from'] ?? ''),
            'to' => (string) ($data['to'] ?? ''),
            'log' => array_values(array_map('strval', (array) ($data['log'] ?? []))),
        ];
    }

    /** Requests expire after the worker timeout; identities fence off their late deliveries. */
    public function isBusy(?int $now = null): bool
    {
        $status = $this->read();

        return in_array($status['state'], ['queued', 'running'], true)
            && (($now ?? time()) - $status['since']) < self::STALE_AFTER_SECONDS;
    }

    /** Atomically checks that nothing is in flight and records the request. */
    public function tryQueue(string $requestedBy, ?int $now = null): bool
    {
        $guard = $this->guard();
        if ($guard === null) {
            throw new UpgradeException('Cannot lock the upgrade status; check storage permissions.');
        }

        try {
            if ($this->isBusy($now)) {
                return false;
            }
            $this->queuedId = bin2hex(random_bytes(16));
            $this->write(['state' => 'queued', 'since' => $now ?? time(), 'by' => $requestedBy, 'job_id' => $this->queuedId, 'log' => []]);

            return true;
        } finally {
            flock($guard, LOCK_UN);
            fclose($guard);
        }
    }

    public function queuedId(): string { return (string) $this->queuedId; }

    public function forJob(string $id): self
    {
        $copy = clone $this;
        $copy->jobId = $id;
        return $copy;
    }

    /** Exactly one delivery can claim a queued request; late deliveries cannot revive it. */
    public function claim(string $id, ?int $now = null, ?int $workerPid = null): bool
    {
        $guard = $this->guard();
        if ($guard === null) { throw new UpgradeException('Cannot lock the upgrade status.'); }
        try {
            $current = $this->read();
            if ('' === $id || $current['job_id'] !== $id || 'queued' !== $current['state'] || !$this->isBusy($now)) { return false; }
            $current['worker_pid'] = $workerPid ?? (int) getmypid();
            $current['state'] = 'running'; $current['since'] = $now ?? time();
            $this->write($current);
            return true;
        } finally { flock($guard, LOCK_UN); fclose($guard); }
    }

    /** An enqueue acknowledgement can fail after delivery; never cancel a claimed job. */
    public function failQueuedDispatch(string $id, string $message): bool
    {
        $guard = $this->guard();
        if ($guard === null) { throw new UpgradeException('Cannot lock the upgrade status.'); }
        try {
            $current = $this->read();
            if ('' === $id || $current['job_id'] !== $id || 'queued' !== $current['state']) { return false; }
            $current['state'] = 'failed'; $current['since'] = time(); $current['message'] = $message;
            $this->persist($current);
            return true;
        } finally { flock($guard, LOCK_UN); fclose($guard); }
    }

    /** Only the owning worker may report an aborted running delivery. */
    public function failAborted(string $id, int $workerPid, string $message): bool
    {
        $guard = $this->guard();
        if ($guard === null) { throw new UpgradeException('Cannot lock the upgrade status.'); }
        try {
            $current = $this->read();
            if ('' === $id || $current['job_id'] !== $id || 'running' !== $current['state']) { return false; }
            if ($current['worker_pid'] !== $workerPid) { return false; }
            $current['state'] = 'failed'; $current['since'] = time(); $current['message'] = $message;
            $this->persist($current);
            return true;
        } finally { flock($guard, LOCK_UN); fclose($guard); }
    }

    public function running(?int $now = null): void
    {
        $current = $this->read();
        $this->write(['state' => 'running', 'since' => $now ?? time(), 'by' => $current['by'], 'log' => []]);
    }

    public function log(string $line): void
    {
        $current = $this->read();
        $current['log'][] = $line;
        $this->write($current);
    }

    public function succeeded(string $from, string $to, string $message = '', ?int $now = null): void
    {
        $current = $this->read();
        $this->write([
            'state' => 'succeeded', 'since' => $now ?? time(), 'by' => $current['by'], 'from' => $from, 'to' => $to,
            'message' => $message, 'log' => $current['log'],
        ]);
    }

    public function failed(string $message, ?int $now = null): void
    {
        $current = $this->read();
        $this->write([
            'state' => 'failed', 'since' => $now ?? time(), 'by' => $current['by'],
            'message' => $message, 'log' => $current['log'],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function write(array $data): void
    {
        if ($this->jobId !== null) {
            $guard = $this->guard();
            if ($guard === null) { throw new UpgradeException('Cannot lock the upgrade status.'); }
            try {
                $current = $this->read();
                if ($current['job_id'] !== $this->jobId || !in_array($current['state'], ['queued', 'running'], true)) { return; }
                $data['job_id'] = $this->jobId;
                $this->persist($data);
            } finally { flock($guard, LOCK_UN); fclose($guard); }
            return;
        }
        $data['job_id'] = $data['job_id'] ?? $this->read()['job_id'];
        $this->persist($data);
    }

    private function persist(array $data): void
    {
        $data['by'] = $this->clip((string) ($data['by'] ?? ''), 100);
        $data['message'] = $this->clip((string) ($data['message'] ?? ''), self::MAX_TEXT);
        $data['log'] = array_map(function ($line) {
            return $this->clip((string) $line, 300);
        }, array_slice(array_values((array) ($data['log'] ?? [])), -self::MAX_LOG_LINES));

        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new UpgradeException('Cannot create the upgrade status directory.');
        }

        $tmp = $this->path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $this->path)) {
            @unlink($tmp);
            throw new UpgradeException('Cannot persist the upgrade status.');
        }
    }

    /** @return resource|null */
    private function guard()
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        $handle = @fopen($this->path.'.guard', 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private function clip(string $text, int $max): string
    {
        return strlen($text) > $max ? substr($text, 0, $max).'...' : $text;
    }
}
