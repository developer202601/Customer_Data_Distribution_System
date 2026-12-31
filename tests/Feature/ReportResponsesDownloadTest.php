<?php

namespace Tests\Feature;

use App\Support\MasterDatasetExportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Builds only the tables it needs: some migrations are MySQL-only and cannot
 * run on SQLite. The connection is pinned to its own in-memory database because
 * CI overrides phpunit.xml with an already migrated MySQL one, and these tables
 * must never be created in whichever database happens to be configured.
 */
class ReportResponsesDownloadTest extends TestCase
{
    private const RB_REPORT = 1;

    private const CC_REPORT = 2;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.report_responses_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'database.default' => 'report_responses_test',
        ]);

        $this->createTables();
        $this->seedData();
    }

    public function test_downloads_require_a_session(): void
    {
        $this->get(route('rb.reports.download_responses', self::RB_REPORT))->assertRedirect(route('login'));
        $this->get(route('cc.reports.download_responses', self::CC_REPORT))->assertRedirect(route('login'));
    }

    #[DataProvider('nonAdminAssignments')]
    public function test_non_admins_cannot_download_regional_reports(int $userId, string $assignment): void
    {
        $this->loginAs($userId, 'rb', $assignment);

        $this->get(route('rb.reports.download', self::RB_REPORT))->assertForbidden();
        $this->get(route('rb.reports.download_responses', self::RB_REPORT))->assertForbidden();
    }

    public static function nonAdminAssignments(): array
    {
        return [
            'caller' => [3, 'caller_kx'],
            'supervisor' => [6, 'supervisor_kx'],
            'no assignment' => [7, ''],
        ];
    }

    public function test_rtom_admin_gets_only_their_rtom_with_responses(): void
    {
        $this->loginAs(2, 'rb', 'rtom_kx');
        $sheets = $this->download('rb.reports.download_responses', self::RB_REPORT);

        $this->assertSame(['ACC1', 'ACC2'], array_column($sheets['Accounts'], 'ACCOUNT_NUM'));

        [$called, $uncalled] = $sheets['Accounts'];
        $this->assertEquals(2, $called['RESPONSE_COUNT']);
        $this->assertSame('agreed to pay within 3 days', $called['LATEST_OUTCOME']);
        $this->assertSame('=1+1', $called['LATEST_NOTE']);
        $this->assertSame('Second Caller', $called['LATEST_RESPONSE_BY']);
        $this->assertSame('2026-12-05', $called['PAYMENT_EXPECTED_AT']);
        $this->assertEquals(0, $uncalled['RESPONSE_COUNT']);
        $this->assertSame('', (string) $uncalled['LATEST_OUTCOME']);

        // Includes the response made before the row was reassigned, but not
        // the one logged for the same row under a different report.
        $this->assertSame(['first call', '=1+1'], array_column($sheets['Responses'], 'NOTE'));
        $this->assertSame(['First Caller', 'Second Caller'], array_column($sheets['Responses'], 'RESPONSE_BY'));
    }

    public function test_region_admin_gets_every_rtom_in_their_region_only(): void
    {
        $this->loginAs(1, 'rb', 'Metro');
        $sheets = $this->download('rb.reports.download_responses', self::RB_REPORT);

        $this->assertSame(['ACC1', 'ACC2', 'ACC3'], array_column($sheets['Accounts'], 'ACCOUNT_NUM'));
        $this->assertSame(['ACC1', 'ACC1', 'ACC3'], array_column($sheets['Responses'], 'ACCOUNT_NUM'));
    }

    public function test_existing_regional_download_keeps_its_columns_and_scope(): void
    {
        $this->loginAs(2, 'rb', 'rtom_kx');
        $rows = array_values($this->download('rb.reports.download', self::RB_REPORT))[0];

        $this->assertSame(['ACC1', 'ACC2'], array_column($rows, 'ACCOUNT_NUM'));
        $this->assertArrayNotHasKey('RESPONSE_COUNT', $rows[0]);
    }

    public function test_segment_admin_gets_only_their_segment(): void
    {
        $this->loginAs(10, 'cc', 'segment_cc');
        $sheets = $this->download('cc.reports.download_responses', self::CC_REPORT);

        $this->assertSame(['ACC5'], array_column($sheets['Accounts'], 'ACCOUNT_NUM'));
        $this->assertSame(['cc call'], array_column($sheets['Responses'], 'NOTE'));
    }

    public function test_call_center_super_admin_cannot_download_responses(): void
    {
        $this->loginAs(11, 'cc', 'super');

        $this->get(route('cc.reports.download_responses', self::CC_REPORT))->assertForbidden();
    }

    private function loginAs(int $id, string $system, string $assignment): void
    {
        $this->withSession(['user' => ['id' => $id, 'system' => $system, 'assignment' => $assignment, 'is_admin' => true]]);
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function download(string $route, int $reportId): array
    {
        $content = $this->get(route($route, $reportId))->assertOk()->streamedContent();
        $path = tempnam(sys_get_temp_dir(), 'responses_');
        file_put_contents($path, $content);

        $sheets = [];
        $reader = new Reader;
        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                $headers = null;
                $sheets[$sheet->getName()] = [];
                foreach ($sheet->getRowIterator() as $row) {
                    $values = $row->toArray();
                    if ($headers === null) {
                        $headers = $values;

                        continue;
                    }
                    $sheets[$sheet->getName()][] = array_combine($headers, array_pad($values, count($headers), ''));
                }
            }
        } finally {
            $reader->close();
            @unlink($path);
        }

        return $sheets;
    }

    private function createTables(): void
    {
        // Read by the layout that renders the 403 page.
        Schema::create('configurations', function (Blueprint $table) {
            $table->id();
            $table->string('config_name');
            $table->string('value')->nullable();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('name')->nullable();
            $table->string('system');
            $table->string('assignment')->nullable();
            $table->integer('supervisor')->nullable();
            $table->boolean('admin_prev')->default(false);
            $table->boolean('status')->default(true);
        });

        Schema::create('master_dataset_processes', function (Blueprint $table) {
            $table->id();
            $table->string('dataset_month')->nullable();
            $table->timestamps();
        });

        Schema::create('master_dataset_rows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('process_id');
            $table->string('assigned_to')->nullable();
            $table->boolean('excluded')->default(false);
            foreach (['payments_column', 'new_arrears_column', 'new_arrears_secondary_column'] as $column) {
                $table->string($column)->nullable();
            }
            $exported = (new ReflectionClassConstant(MasterDatasetExportService::class, 'EXPORT_COLUMNS'))->getValue();
            foreach (array_diff(array_keys($exported), ['dataset_month']) as $column) {
                $table->string($column)->nullable();
            }
        });

        Schema::create('call_center_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_dataset_process_id');
            $table->string('report_type');
            $table->text('row_ids');
            $table->timestamps();
        });

        (require database_path('migrations/2026_12_31_000001_create_call_center_report_draft_hidden_rows_table.php'))->up();

        Schema::create('call_center_report_hidden_rows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('call_center_report_id');
            $table->string('report_type');
            $table->unsignedBigInteger('master_dataset_row_id');
        });

        Schema::create('call_center_row_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('call_center_report_id');
            $table->string('report_type');
            $table->unsignedBigInteger('master_dataset_row_id');
        });

        Schema::create('call_center_interactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assignment_id');
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->string('outcome')->nullable();
            $table->string('outcome_detail')->nullable();
            $table->text('note')->nullable();
            $table->date('payment_expected_at')->nullable();
            $table->boolean('paid')->default(false);
            $table->date('payment_date')->nullable();
            $table->decimal('paid_amount', 12, 2)->nullable();
            $table->timestamps();
        });
    }

    private function seedData(): void
    {
        foreach ([
            [1, 'rb', 'Metro', null, 'Region Admin', 1],
            [2, 'rb', 'rtom_kx', 1, 'Rtom Admin', 1],
            [3, 'rb', 'caller_kx', 2, 'First Caller', 0],
            [4, 'rb', 'caller_kx', 2, 'Second Caller', 0],
            [6, 'rb', 'supervisor_kx', 2, 'Supervisor', 0],
            [7, 'rb', null, null, 'Unassigned', 0],
            [10, 'cc', 'segment_cc', null, 'Segment Admin', 1],
            [11, 'cc', 'super', null, 'Super Admin', 1],
        ] as [$id, $system, $assignment, $supervisor, $name, $admin]) {
            DB::table('users')->insert([
                'id' => $id, 'username' => sprintf('%06d', $id), 'name' => $name, 'system' => $system,
                'assignment' => $assignment, 'supervisor' => $supervisor, 'admin_prev' => $admin,
            ]);
        }

        DB::table('master_dataset_processes')->insert(['id' => 1, 'dataset_month' => '202612']);

        foreach ([
            [1, 'Metro', 'KX', 'regional billing center'],
            [2, 'Metro', 'KX', 'regional billing center'],
            [3, 'Metro', 'MD', 'regional billing center'],
            [4, 'North', 'JA', 'regional billing center'],
            [5, 'Metro', 'KX', 'call center'],
            [6, 'Metro', 'KX', 'staff'],
        ] as [$id, $region, $rtom, $assignedTo]) {
            DB::table('master_dataset_rows')->insert([
                'id' => $id, 'process_id' => 1, 'account_num' => 'ACC'.$id,
                'region' => $region, 'rtom' => $rtom, 'assigned_to' => $assignedTo,
            ]);
        }

        foreach ([
            [self::RB_REPORT, 'regional-billing', [1, 2, 3, 4]],
            [self::CC_REPORT, 'call-center', [5, 6]],
            [3, 'regional-billing', [1]],
        ] as [$id, $type, $rowIds]) {
            DB::table('call_center_reports')->insert([
                'id' => $id, 'master_dataset_process_id' => 1, 'report_type' => $type, 'row_ids' => json_encode($rowIds),
            ]);
        }

        // Assignments 1 and 2 are the same row before and after reassignment.
        foreach ([
            [1, self::RB_REPORT, 'regional-billing', 1],
            [2, self::RB_REPORT, 'regional-billing', 1],
            [3, self::RB_REPORT, 'regional-billing', 3],
            [4, self::RB_REPORT, 'regional-billing', 4],
            [5, self::CC_REPORT, 'call-center', 5],
            [6, self::CC_REPORT, 'call-center', 6],
            [7, 3, 'regional-billing', 1],
        ] as [$id, $reportId, $type, $rowId]) {
            DB::table('call_center_row_assignments')->insert([
                'id' => $id, 'call_center_report_id' => $reportId, 'report_type' => $type, 'master_dataset_row_id' => $rowId,
            ]);
        }

        foreach ([
            // Inserted newest first to prove ordering is by date, not id.
            [2, 4, 'agreed to pay within 3 days', '=1+1', '2026-12-05', '2026-12-02 10:00:00'],
            [1, 3, 'Not answered', 'first call', null, '2026-12-01 10:00:00'],
            [3, 3, 'Not answered', 'other rtom', null, '2026-12-01 11:00:00'],
            [4, 3, 'Not answered', 'other region', null, '2026-12-01 12:00:00'],
            [5, 3, 'Not answered', 'cc call', null, '2026-12-01 13:00:00'],
            [6, 3, 'Not answered', 'staff call', null, '2026-12-01 14:00:00'],
            [7, 3, 'Not answered', 'other report', null, '2026-12-20 10:00:00'],
        ] as [$assignmentId, $agentId, $outcome, $note, $expected, $createdAt]) {
            DB::table('call_center_interactions')->insert([
                'assignment_id' => $assignmentId, 'agent_id' => $agentId, 'outcome' => $outcome,
                'note' => $note, 'payment_expected_at' => $expected, 'created_at' => $createdAt,
            ]);
        }
    }
}
