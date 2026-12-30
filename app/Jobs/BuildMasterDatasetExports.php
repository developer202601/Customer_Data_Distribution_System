<?php

namespace App\Jobs;

use App\Jobs\Middleware\TrackDatasetJob;
use App\Models\MasterDatasetProcess;
use App\Support\DatasetJobTracker;
use App\Support\MasterDatasetExportCoordinator;
use App\Support\MasterDatasetProcessStatus;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class BuildMasterDatasetExports implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** A crashed job may be restarted, but an ordinary error fails it immediately. */
    public int $tries = 3;

    public int $maxExceptions = 1;

    public $timeout = 1200;

    public function __construct(private readonly int $processId) {}

    public function middleware(): array
    {
        return [new TrackDatasetJob($this->processId, DatasetJobTracker::EXPORTS)];
    }

    public function handle(MasterDatasetExportCoordinator $coordinator): void
    {
        $process = MasterDatasetProcess::find($this->processId);

        if (! $process) {
            return;
        }

        if ($process->status === MasterDatasetProcessStatus::CANCELED) {
            return;
        }

        $coordinator->generateExports($process);
    }
}
