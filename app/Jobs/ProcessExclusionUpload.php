<?php

namespace App\Jobs;

use App\Exceptions\ProcessCanceledException;
use App\Jobs\Middleware\TrackDatasetJob;
use App\Models\MasterDatasetProcess;
use App\Support\DatasetJobTracker;
use App\Support\MasterDatasetExportCoordinator;
use App\Support\MasterDatasetProcessStatus;
use App\Support\MasterDatasetWorkflowService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile as IlluminateUploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProcessExclusionUpload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const MAX_REPORTED_ERRORS = 20;
    private const QUEUE_STATUS_CACHE_PREFIX = 'master:ingest:queue:';
    private const DURATION_CACHE_KEY = 'master:ingest:durations';
    private const DURATION_CACHE_MAX = 20;
    private const MAX_CONCURRENT_INGESTS = 2;
    private const QUEUE_RETRY_DELAY = 30;
    private const LOCK_TTL_SECONDS = 10800;
    public int $timeout = 3600;
    public int $tries = 10;

    /**
     * @param array<int, array{name: string, path: string, mime: string|null}> $files
     */
    public function __construct(
        private int $processId,
        private array $files,
        private array $userContext,
    ) {}

    public function middleware(): array
    {
        return [new TrackDatasetJob($this->processId, DatasetJobTracker::EXCLUSIONS)];
    }

    public function handle(MasterDatasetWorkflowService $workflowService, MasterDatasetExportCoordinator $exportCoordinator): void
    {
        // Increase limits for large workbooks processed in this queued job.
        ini_set('memory_limit', '1536M');
        ini_set('max_execution_time', 0);
        $process = MasterDatasetProcess::find($this->processId);

        $queueName = $this->queue ?: config('queue.exports_queue', 'exports');
        $lock = null;
        $startedAt = null;
        $shouldCleanup = true;

        if (! $process) {
            Log::warning("Process {$this->processId} no longer exists when running exclusions job.");
            $this->cleanup();

            return;
        }

        // The worker died after the exclusions were saved; only the last step is left.
        if ($process->status === MasterDatasetProcessStatus::EXCLUSIONS_APPLIED) {
            MasterDatasetProcessStatus::set($process, MasterDatasetProcessStatus::WAITING_CONFIRMATION);
            $this->cleanup();

            return;
        }

        // A repeated or late job must never re-run a dataset that has already moved on.
        if (! in_array($process->status, [
            MasterDatasetProcessStatus::AWAITING_EXCLUSIONS,
            MasterDatasetProcessStatus::EXCLUSIONS_APPLYING,
        ], true)) {
            Log::warning('Exclusion job skipped; dataset is not awaiting exclusions.', [
                'process_id' => $process->id,
                'status' => $process->status,
            ]);
            $this->clearQueueStatus($process->id);
            $this->cleanup();

            return;
        }

        $slot = $this->acquireIngestLock();
        if (! $slot) {
            $this->publishQueueStatus($process->id, $queueName);
            $shouldCleanup = false;
            $this->release(self::QUEUE_RETRY_DELAY);
            return;
        }

        [$lock] = $slot;
        $this->clearQueueStatus($process->id);
        $startedAt = microtime(true);

        $uploadedFiles = [];

        foreach ($this->files as $file) {
            $fullPath = Storage::disk('local')->path($file['path']);

            if (! is_readable($fullPath)) {
                Log::warning("Stored exclusion file not accessible: {$fullPath}");
                continue;
            }

            $uploadedFiles[] = new IlluminateUploadedFile(
                $fullPath,
                $file['name'],
                $file['mime'],
                null,
                true // test mode: treat as local file, not HTTP upload
            );
        }

        Log::info('Prepared exclusion uploads for job', [
            'process_id' => $this->processId,
            'count' => count($uploadedFiles),
            'files' => array_map(static fn($file) => $file->getClientOriginalName(), $uploadedFiles),
        ]);

        try {
            // Never continue without exclusions the user actually submitted.
            if (count($uploadedFiles) !== count($this->files)) {
                throw ValidationException::withMessages([
                    'exclusions' => 'The uploaded exclusion files are no longer available. Please upload them again.',
                ]);
            }

            if (! empty($uploadedFiles)) {
                $workflowService->ingestAndApplyExclusions($process, $uploadedFiles, $this->userContext);
            } else {
                Log::info('No exclusion files provided; proceeding without exclusions.', [
                    'process_id' => $this->processId,
                ]);
                $workflowService->finalizeWithoutExclusions($process, $this->userContext);
            }
        } catch (ProcessCanceledException $exception) {
            Log::info('Exclusion job canceled by user.', [
                'process_id' => $this->processId,
                'message' => $exception->getMessage(),
            ]);

            if ($process) {
                MasterDatasetProcessStatus::set($process, MasterDatasetProcessStatus::CANCELED);
                $process->update([
                    'failure_reason' => $exception->getMessage() ?: 'Dataset processing canceled by user.',
                ]);
            }
        } catch (Throwable $exception) {
            Log::error('Exclusion job failed: ' . $exception->getMessage(), [
                'process_id' => $this->processId,
                'exception' => $exception,
            ]);

            // Fail without automatic retries: the user corrects the files and resubmits.
            $this->fail($exception);
        } finally {
            if ($lock) {
                $lock->release();
                app(DatasetJobTracker::class)->forgetSlot($this->processId);
            }

            if ($startedAt !== null) {
                $this->recordIngestDuration($startedAt);
            }

            if ($shouldCleanup) {
                $this->cleanup();
            }
        }
    }

    private function acquireIngestLock(): ?array
    {
        for ($slot = 1; $slot <= self::MAX_CONCURRENT_INGESTS; $slot++) {
            $lock = Cache::lock('master:ingest:slot:' . $slot, self::LOCK_TTL_SECONDS);
            if ($lock->get()) {
                app(DatasetJobTracker::class)->rememberSlot($this->processId, 'master:ingest:slot:' . $slot, $lock->owner(), self::LOCK_TTL_SECONDS);

                return [$lock, $slot];
            }
        }

        return null;
    }

    private function publishQueueStatus(int $processId, string $queueName): void
    {
        $pending = DB::table('jobs')
            ->where('queue', $queueName)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', time())
            ->where('payload', 'like', '%ProcessExclusionUpload%')
            ->count();

        $position = max(1, (int) $pending + 1);
        $avgDuration = $this->averageIngestDuration();
        $etaSeconds = $avgDuration ? (int) (ceil($position / self::MAX_CONCURRENT_INGESTS) * $avgDuration) : null;

        Cache::put(self::QUEUE_STATUS_CACHE_PREFIX . $processId, [
            'position' => $position,
            'eta_seconds' => $etaSeconds,
            'updated_at' => now()->toIso8601String(),
        ], now()->addMinutes(30));
    }

    private function clearQueueStatus(int $processId): void
    {
        Cache::forget(self::QUEUE_STATUS_CACHE_PREFIX . $processId);
    }

    private function averageIngestDuration(): ?int
    {
        $durations = Cache::get(self::DURATION_CACHE_KEY, []);
        if (! is_array($durations) || empty($durations)) {
            return null;
        }

        $values = array_filter($durations, static fn($value) => is_numeric($value) && (int) $value > 0);
        if (empty($values)) {
            return null;
        }

        return (int) round(array_sum($values) / count($values));
    }

    private function recordIngestDuration(float $startedAt): void
    {
        $duration = (int) round(microtime(true) - $startedAt);
        if ($duration <= 0) {
            return;
        }

        $durations = Cache::get(self::DURATION_CACHE_KEY, []);
        if (! is_array($durations)) {
            $durations = [];
        }

        $durations[] = $duration;
        if (count($durations) > self::DURATION_CACHE_MAX) {
            $durations = array_slice($durations, -self::DURATION_CACHE_MAX);
        }

        Cache::put(self::DURATION_CACHE_KEY, $durations, now()->addDays(7));
    }

    private function cleanup(): void
    {
        foreach ($this->files as $file) {
            Storage::disk('local')->delete($file['path']);
        }
    }

    /**
     * Keep the ingested dataset and reopen the exclusions step so the user can retry.
     */
    public function failed(?Throwable $exception): void
    {
        $this->clearQueueStatus($this->processId);

        MasterDatasetProcess::query()
            ->whereKey($this->processId)
            ->whereIn('status', [
                MasterDatasetProcessStatus::AWAITING_EXCLUSIONS,
                MasterDatasetProcessStatus::EXCLUSIONS_APPLYING,
                MasterDatasetProcessStatus::EXCLUSIONS_APPLIED,
            ])
            ->update([
                'status' => MasterDatasetProcessStatus::AWAITING_EXCLUSIONS,
                'failure_reason' => $this->failureReason($exception),
            ]);

        $this->cleanup();
    }

    private function failureReason(?Throwable $exception): string
    {
        $messages = $exception instanceof ValidationException
            ? collect($exception->errors())->flatten()->filter()->take(self::MAX_REPORTED_ERRORS)->implode("\n")
            : trim((string) $exception?->getMessage());

        return Str::limit($messages !== '' ? $messages : 'Exclusion processing failed.', 4000);
    }
}
