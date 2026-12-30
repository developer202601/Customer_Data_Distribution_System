<?php

namespace App\Jobs\Middleware;

use App\Support\DatasetJobTracker;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Marks a dataset job as running so a killed worker is noticed within seconds.
 */
class TrackDatasetJob
{
    public function __construct(private int $processId, private string $stage) {}

    public function handle(object $job, Closure $next): void
    {
        $jobId = $job->job?->getJobId();

        // Only the database queue stores rows that can be handed back to a worker.
        if (! $jobId || config("queue.connections.{$job->job->getConnectionName()}.driver") !== 'database') {
            $next($job);

            return;
        }

        $tracker = app(DatasetJobTracker::class);
        $handle = $tracker->acquire($this->processId, $this->stage, $jobId, $job->attempts(), $job->job->getConnectionName());

        if ($handle === false) {
            Log::warning('Dataset job skipped; the same job is already running.', [
                'process_id' => $this->processId,
                'stage' => $this->stage,
            ]);

            return;
        }

        try {
            $next($job);
        } finally {
            $tracker->release($handle, $this->processId, $this->stage);
        }
    }
}
