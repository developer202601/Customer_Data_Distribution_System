<?php

namespace App\Jobs;

use App\Models\DatasetExport;
use App\Support\MasterDatasetExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Converts one stored CSV export to XLSX. Large files take minutes, which is
 * longer than a web request may run.
 */
class BuildExportXlsx implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Must stay below the queue connection's retry_after. */
    public int $timeout = 3500;

    /** Frees the lock if the worker is killed before it can release it. */
    public int $uniqueFor = 3600;

    public function __construct(private readonly int $exportId, private readonly string $version)
    {
        $this->onQueue(config('queue.exports_queue', 'exports'));
    }

    public function uniqueId(): string
    {
        return $this->exportId.'-'.$this->version;
    }

    public function handle(MasterDatasetExportService $exportService): void
    {
        $export = DatasetExport::find($this->exportId);

        // The CSV was deleted or regenerated while this job was waiting.
        if (! $export || $export->status !== 'ready' || $exportService->xlsxVersion($export) !== $this->version) {
            return;
        }

        $this->recordError($export, null);
        $exportService->storeXlsx($export);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('XLSX export build failed.', [
            'export_id' => $this->exportId,
            'exception' => $exception,
        ]);

        $export = DatasetExport::find($this->exportId);

        if ($export && app(MasterDatasetExportService::class)->xlsxVersion($export) === $this->version) {
            $this->recordError($export, $exception?->getMessage() ?: 'Unknown error');
        }
    }

    private function recordError(DatasetExport $export, ?string $message): void
    {
        $meta = $export->meta ?? [];
        unset($meta['xlsx_error']);

        if ($message !== null) {
            $meta['xlsx_error'] = $message;
        }

        if ($meta !== ($export->meta ?? [])) {
            $export->update(['meta' => $meta]);
        }
    }
}
