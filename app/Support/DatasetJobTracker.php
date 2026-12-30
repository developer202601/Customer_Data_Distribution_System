<?php

namespace App\Support;

use App\Models\MasterDatasetProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Detects dataset jobs whose worker died (server restart, kill, out of memory).
 *
 * A running job holds an OS lock on its marker file. The OS drops that lock when
 * the worker dies, so "marker exists but is not locked" means the job crashed.
 */
class DatasetJobTracker
{
    public const EXCLUSIONS = 'exclusions';

    public const ASSIGNMENT = 'assignment';

    public const EXPORTS = 'exports';

    /** Stop restarting a job that keeps killing its worker (e.g. out of memory). */
    private const MAX_ATTEMPTS = 3;

    /** Covers the moment between creating the marker and locking it. */
    private const GRACE_SECONDS = 5;

    private const CRASH_MESSAGE = 'Processing stopped unexpectedly on the server. Please try again.';

    private const ACTIVE_STATUSES = [
        self::EXCLUSIONS => [
            MasterDatasetProcessStatus::AWAITING_EXCLUSIONS,
            MasterDatasetProcessStatus::EXCLUSIONS_APPLYING,
            MasterDatasetProcessStatus::EXCLUSIONS_APPLIED,
        ],
        self::ASSIGNMENT => [
            MasterDatasetProcessStatus::VIP_CHECKING,
            MasterDatasetProcessStatus::VIP_READY,
            MasterDatasetProcessStatus::RETAIL_MICRO_CHECKING,
            MasterDatasetProcessStatus::RETAIL_MICRO_READY,
            MasterDatasetProcessStatus::EXPORTS_PENDING,
        ],
        self::EXPORTS => [
            MasterDatasetProcessStatus::EXPORTS_PENDING,
        ],
    ];

    /**
     * @return resource|false False when another worker is already running this job.
     */
    public function acquire(int $processId, string $stage, string|int $jobId, int $attempts, string $connection)
    {
        $path = $this->path($processId, $stage);

        if (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0775, true) && ! is_dir(dirname($path))) {
            throw new RuntimeException('Unable to create the dataset job directory.');
        }

        $handle = fopen($path, 'c+');

        if ($handle === false) {
            throw new RuntimeException('Unable to create the dataset job marker.');
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        ftruncate($handle, 0);
        fwrite($handle, json_encode(['job_id' => $jobId, 'attempts' => $attempts, 'connection' => $connection]));
        fflush($handle);

        return $handle;
    }

    /**
     * @param  resource  $handle
     */
    public function release($handle, int $processId, string $stage): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
        @unlink($this->path($processId, $stage));
    }

    /**
     * Remember which ingest slot a job holds, so it can be freed if the worker dies.
     */
    public function rememberSlot(int $processId, string $name, string $owner, int $ttl): void
    {
        Cache::put($this->slotKey($processId), ['name' => $name, 'owner' => $owner], $ttl);
    }

    public function forgetSlot(int $processId): void
    {
        Cache::forget($this->slotKey($processId));
    }

    /**
     * Restart (or, after repeated crashes, give up on) dead jobs of this dataset.
     */
    public function recover(MasterDatasetProcess $process): void
    {
        foreach (array_keys(self::ACTIVE_STATUSES) as $stage) {
            $this->recoverStage($process, $stage);
        }
    }

    private function recoverStage(MasterDatasetProcess $process, string $stage): void
    {
        $path = $this->path((int) $process->id, $stage);
        clearstatcache(true, $path);

        if (! is_file($path) || time() - (int) @filemtime($path) < self::GRACE_SECONDS) {
            return;
        }

        $handle = @fopen($path, 'r');

        if ($handle === false) {
            return;
        }

        // Cannot lock it: the worker is alive and still busy.
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return;
        }

        try {
            $marker = json_decode((string) stream_get_contents($handle), true);

            if (is_array($marker)) {
                $this->handleCrash($process, $stage, $marker);
            }
        } finally {
            $this->release($handle, (int) $process->id, $stage);
        }
    }

    private function handleCrash(MasterDatasetProcess $process, string $stage, array $marker): void
    {
        $config = config('queue.connections.'.$marker['connection']);
        $job = DB::connection($config['connection'] ?? null)
            ->table($config['table'] ?? 'jobs')
            ->where('id', $marker['job_id']);

        // Already handed to another worker, or waiting to be.
        if ((clone $job)->where(function ($query) use ($marker) {
            $query->where('attempts', '!=', $marker['attempts'])->orWhereNull('reserved_at');
        })->exists()) {
            return;
        }

        if ($stage === self::EXCLUSIONS) {
            $this->freeSlot((int) $process->id);
        }

        $active = in_array($process->status, self::ACTIVE_STATUSES[$stage], true);

        if ($active && $marker['attempts'] < self::MAX_ATTEMPTS
            && (clone $job)->update(['reserved_at' => null, 'available_at' => time()]) === 1) {
            Log::warning('Dataset job crashed; restarting it.', ['process_id' => $process->id, 'stage' => $stage] + $marker);

            return;
        }

        (clone $job)->delete();

        if (! $active) {
            return;
        }

        Log::error('Dataset job crashed and will not be restarted.', ['process_id' => $process->id, 'stage' => $stage] + $marker);

        // Exclusions can simply be resubmitted; later stages have no retry step.
        MasterDatasetProcess::query()
            ->whereKey($process->id)
            ->whereIn('status', self::ACTIVE_STATUSES[$stage])
            ->update([
                'status' => $stage === self::EXCLUSIONS
                    ? MasterDatasetProcessStatus::AWAITING_EXCLUSIONS
                    : MasterDatasetProcessStatus::FAILED,
                'failure_reason' => self::CRASH_MESSAGE,
            ]);

        $process->refresh();
    }

    private function freeSlot(int $processId): void
    {
        $slot = Cache::pull($this->slotKey($processId));

        if (is_array($slot)) {
            Cache::restoreLock($slot['name'], $slot['owner'])->release();
        }
    }

    private function slotKey(int $processId): string
    {
        return 'master:ingest:slot-owner:'.$processId;
    }

    private function path(int $processId, string $stage): string
    {
        return config('queue.dataset_job_path').DIRECTORY_SEPARATOR.$processId.'-'.$stage.'.lock';
    }
}
