<?php

namespace Tests\Feature;

use App\Jobs\BuildExportXlsx;
use App\Models\DatasetExport;
use App\Models\MasterDatasetProcess;
use App\Support\MasterDatasetExportCoordinator;
use App\Support\MasterDatasetExportService;
use App\Support\MasterDatasetProcessStatus;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** Uses its own in-memory database; see ReportResponsesDownloadTest. */
class AssignmentXlsxDownloadTest extends TestCase
{
    private const DIRECTORY = 'exports/t/downloads';

    private const CSV = self::DIRECTORY.'/region_billing_centre.csv';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.xlsx_download_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'xlsx_download_test',
            'filesystems.default' => 'local',
            'cache.default' => 'array',
        ]);
        Storage::fake('local');
        Queue::fake();

        Schema::create('master_dataset_processes', function (Blueprint $table) {
            $table->id();
            foreach ((new MasterDatasetProcess)->getFillable() as $column) {
                $table->text($column)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('dataset_exports', function (Blueprint $table) {
            $table->id();
            foreach ((new DatasetExport)->getFillable() as $column) {
                $table->text($column)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('system');
            $table->boolean('status');
            $table->boolean('admin_prev');
        });
        DB::table('users')->insert(['id' => 1, 'system' => 'cc', 'status' => true, 'admin_prev' => true]);
        Schema::create('call_center_reports', function (Blueprint $table) {
            $table->id();
            $table->string('report_type');
            $table->string('token');
            $table->text('row_ids')->nullable();
            $table->timestamps();
        });

        $process = MasterDatasetProcess::create(['token' => 't', 'dataset_month' => '202612', 'storage_disk' => 'local', 'status' => MasterDatasetProcessStatus::READY]);
        $this->withSession([
            'user' => ['id' => 1, 'username' => '000001', 'system' => 'cc', 'assignment' => 'segment_cc', 'is_admin' => true],
            'master.dataset.process_id' => $process->id,
        ]);
    }

    public function test_small_export_is_converted_immediately_and_formulas_stay_text(): void
    {
        $this->export("ACCOUNT_NUM,NOTE\n0012345678,=1+1\n");

        [$rows, $sheetXml] = $this->readXlsx($this->xlsx()->assertOk()->streamedContent());

        $this->assertSame([['ACCOUNT_NUM', 'NOTE'], ['0012345678', '=1+1']], $rows);
        $this->assertStringContainsString('=1+1', $sheetXml);
        $this->assertStringNotContainsString('<f>', $sheetXml);
        Queue::assertNothingPushed();
    }

    public function test_large_export_is_queued_once_then_downloads(): void
    {
        $export = $this->export($this->largeCsv('A'));

        $this->xlsx()->assertRedirect(route('process.assignments.index'))
            ->assertSessionHas('status', 'The XLSX file is being prepared. Try again in a few minutes, or download the CSV now.');
        $this->xlsx()->assertRedirect(route('process.assignments.index'));
        Queue::assertPushedOn('exports', BuildExportXlsx::class);
        Queue::assertPushed(BuildExportXlsx::class, 1);

        $this->build($export);

        $response = $this->xlsx()->assertOk()->assertDownload('region_billing_centre.xlsx');
        [$rows] = $this->readXlsx($response->streamedContent());
        $this->assertCount(4, $rows);
        $this->assertSame('0012345678', $rows[1][0]);
        $this->assertCount(2, Storage::disk('local')->files(self::DIRECTORY), 'Only the CSV and one XLSX remain.');
    }

    public function test_regenerated_csv_never_serves_the_old_workbook(): void
    {
        $export = $this->export($this->largeCsv('A'));
        $this->build($export);
        $staleJob = $this->job($export);
        $old = $this->preparedFiles();

        Storage::disk('local')->put(self::CSV, $this->largeCsv('B'));
        $export->update(['file_hash' => hash('sha256', 'B')]);

        $this->xlsx()->assertRedirect(route('process.assignments.index'));
        $staleJob->handle(app(MasterDatasetExportService::class));
        $this->assertSame($old, $this->preparedFiles(), 'An outdated job must not build anything.');

        // A similarly named bucket must survive the cleanup.
        Storage::disk('local')->put(self::DIRECTORY.'/region_billing_centre_other-0123456789ab.xlsx', 'x');
        $this->build($export);

        $this->assertCount(2, $this->preparedFiles());
        $this->assertEmpty(array_intersect($old, $this->preparedFiles()));
        [$rows] = $this->readXlsx($this->xlsx()->assertOk()->streamedContent());
        $this->assertStringStartsWith('B', $rows[1][1]);
    }

    public function test_export_deleted_during_the_build_is_not_recreated(): void
    {
        $export = $this->export("ACCOUNT_NUM\n1\n");
        DatasetExport::whereKey($export->id)->delete();

        app(MasterDatasetExportService::class)->storeXlsx($export);
        $this->build($export);

        $this->assertSame([], $this->preparedFiles());
    }

    public function test_failed_build_is_reported_and_retried_without_failing_the_dataset(): void
    {
        $export = $this->export($this->largeCsv('A'));

        $this->job($export)->failed(new RuntimeException('disk full'));

        $this->assertSame('disk full', $export->fresh()->meta['xlsx_error']);
        $this->assertSame('ready', $export->fresh()->status);
        $this->assertSame(MasterDatasetProcessStatus::READY, MasterDatasetProcess::first()->status);
        $this->xlsx()->assertSessionHas('status', fn (string $message) => str_contains($message, 'failed'));
        Queue::assertPushed(BuildExportXlsx::class, 1);

        $this->build($export);
        $this->assertArrayNotHasKey('xlsx_error', $export->fresh()->meta);
        $this->xlsx()->assertOk();
    }

    public function test_finished_exports_queue_only_large_workbooks(): void
    {
        $large = $this->export($this->largeCsv('A'));
        $this->export("ACCOUNT_NUM\n1\n", 'sme', self::DIRECTORY.'/sme.csv');

        app(MasterDatasetExportCoordinator::class)->generateExports(MasterDatasetProcess::first());

        Queue::assertPushed(BuildExportXlsx::class, 1);
        Queue::assertPushed(BuildExportXlsx::class, fn ($job) => str_starts_with($job->uniqueId(), $large->id.'-'));
        $this->assertSame(MasterDatasetProcessStatus::READY, MasterDatasetProcess::first()->status);
    }

    public function test_csv_download_is_unchanged(): void
    {
        $csv = $this->largeCsv('A');
        $this->export($csv);

        $response = $this->get($this->url('csv'))->assertOk()->assertDownload('region_billing_centre.csv');

        $this->assertSame($csv, $response->streamedContent());
        Queue::assertNothingPushed();
    }

    public function test_call_center_report_download_uses_the_same_workbook(): void
    {
        DB::table('call_center_reports')->insert(['id' => 5, 'report_type' => 'call-center', 'token' => 't', 'row_ids' => '[]']);
        $export = $this->export($this->largeCsv('A'), 'call-center', self::DIRECTORY.'/call_center.csv');

        $this->get(route('cc.reports.download', 5))
            ->assertRedirect(route('cc.reports', ['report' => 5]))
            ->assertSessionHasErrors('download');

        $this->build($export);
        $this->get(route('cc.reports.download', 5))->assertOk()->assertDownload('call_center.xlsx');
    }

    private function export(string $csv, string $bucket = 'region-billing', string $path = self::CSV): DatasetExport
    {
        Storage::disk('local')->put($path, $csv);

        return DatasetExport::create([
            'token' => 't', 'group' => 'region', 'bucket' => $bucket, 'filename' => basename($path), 'file_path' => $path,
            'file_disk' => 'local', 'file_hash' => hash('sha256', $csv), 'status' => 'ready', 'generated_at' => now(), 'meta' => [],
        ]);
    }

    /** Over the 2 MB inline limit in few rows, so the conversion stays quick. */
    private function largeCsv(string $marker): string
    {
        $columns = 30;
        $line = '0012345678'.str_repeat(','.str_repeat($marker, 30000), $columns)."\n";

        return 'ACCOUNT_NUM'.str_repeat(',NOTE', $columns)."\n".str_repeat($line, 3);
    }

    private function job(DatasetExport $export): BuildExportXlsx
    {
        return new BuildExportXlsx($export->id, app(MasterDatasetExportService::class)->xlsxVersion($export));
    }

    private function build(DatasetExport $export): void
    {
        $this->job($export)->handle(app(MasterDatasetExportService::class));
    }

    private function url(string $format): string
    {
        return route('process.assignments.download', ['group' => 'region', 'bucket' => 'region-billing', 'format' => $format]);
    }

    private function xlsx()
    {
        return $this->get($this->url('xlsx'));
    }

    private function preparedFiles(): array
    {
        return array_values(array_filter(Storage::disk('local')->allFiles(), fn ($file) => str_ends_with($file, '.xlsx')));
    }

    /** @return array{0: array<int, array>, 1: string} every row, and the raw XML of the first sheet */
    private function readXlsx(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx_test_');
        file_put_contents($path, $content);
        $reader = new Reader;
        $rows = [];

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
            }
        } finally {
            $reader->close();
            @unlink($path);
        }

        return [$rows, $xml];
    }
}
