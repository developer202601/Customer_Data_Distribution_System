<?php

namespace Tests\Feature;

use App\Models\CallCenterReport;
use App\Models\MasterDatasetRow;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class RegionalExclusionFileTest extends TestCase
{
    private array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Choose the database here: CI environment variables override phpunit.xml.
        config([
            'database.connections.regional_exclusion_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'regional_exclusion_test',
        ]);
        $this->createTables();
        $this->withoutVite();

        foreach ([3, 4] as $id) {
            DB::table('users')->insert([
                'id' => $id, 'username' => "00000{$id}", 'system' => 'rb', 'assignment' => 'METRO', 'admin_prev' => 1, 'status' => 1,
                'enable_regional_review' => 1, 'enable_regional_review_enabled_at' => '2026-01-01 00:00:00',
            ]);
        }

        // Report 1: rows 1-3 METRO, row 4 another region. Report 2: the same accounts a month later.
        foreach ([1, 2] as $report) {
            $first = ($report - 1) * 10;
            $rows = [
                [$first + 1, '0012345678', 'METRO', 'KX'],
                [$first + 2, '0098765432', 'METRO', 'KX'],
                [$first + 3, '0011111111', 'METRO', 'MD'],
                [$first + 4, '0022222222', 'NORTH', 'JA'],
            ];
            foreach ($rows as [$id, $account, $region, $rtom]) {
                DB::table('master_dataset_rows')->insert([
                    'id' => $id, 'process_id' => $report, 'account_num' => $account, 'region' => $region, 'rtom' => $rtom,
                ]);
            }
            DB::table('call_center_reports')->insert([
                'id' => $report, 'master_dataset_process_id' => $report, 'token' => "t{$report}", 'dataset_month' => "20260{$report}",
                'report_type' => CallCenterReport::REPORT_TYPE_REGIONAL_BILLING, 'row_count' => 4,
                'row_ids' => json_encode(array_column($rows, 0)), 'created_at' => "2026-0{$report}-10 00:00:00",
            ]);
        }

        $this->loginAs(3);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function createTables(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            foreach (['username', 'name', 'system', 'assignment'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['admin_prev', 'status', 'supervisor', 'enable_regional_review'] as $c) {
                $t->integer($c)->nullable();
            }
            $t->timestamp('enable_regional_review_enabled_at')->nullable();
            $t->timestamps();
        });
        Schema::create('configurations', function (Blueprint $t) {
            $t->id();
            $t->string('config_name');
            $t->string('value')->nullable();
        });
        Schema::create('master_dataset_processes', function (Blueprint $t) {
            $t->id();
            $t->timestamps();
        });
        Schema::create('master_dataset_rows', function (Blueprint $t) {
            $t->id();
            foreach ((new MasterDatasetRow)->getFillable() as $c) {
                $c === 'process_id' ? $t->integer($c)->nullable() : $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        Schema::create('call_center_reports', function (Blueprint $t) {
            $t->id();
            $t->integer('master_dataset_process_id');
            $t->string('report_type');
            $t->string('token');
            $t->string('dataset_month')->nullable();
            $t->integer('row_count')->default(0);
            $t->json('row_ids')->nullable();
            $t->timestamps();
        });
        Schema::create('call_center_report_hidden_rows', function (Blueprint $t) {
            $t->id();
            $t->integer('call_center_report_id');
            $t->string('report_type');
            $t->integer('master_dataset_row_id');
            $t->integer('hidden_by_user_id')->nullable();
            $t->timestamp('hidden_at')->nullable();
            $t->timestamps();
        });
        Schema::create('call_center_report_row_actions', function (Blueprint $t) {
            $t->id();
            $t->integer('call_center_report_id');
            $t->string('report_type');
            $t->integer('master_dataset_row_id');
            $t->string('action');
            $t->integer('acted_by_user_id')->nullable();
            $t->timestamp('acted_at')->nullable();
            $t->timestamps();
        });
        Schema::create('call_center_report_region_reviews', function (Blueprint $t) {
            $t->id();
            $t->integer('call_center_report_id');
            $t->string('report_type')->nullable();
            $t->string('region_name');
            $t->integer('reviewed_by_user_id')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_07_14_000000_create_call_center_report_rtom_passes_table.php'))->up();
        (require database_path('migrations/2026_12_31_000001_create_call_center_report_draft_hidden_rows_table.php'))->up();
    }

    private function loginAs(int $id): void
    {
        $this->flushSession();
        $this->withSession(['user' => ['id' => $id, 'system' => 'rb', 'assignment' => 'METRO', 'is_admin' => true]]);
    }

    private function xlsx(array ...$sheets): UploadedFile
    {
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        foreach ($sheets as $i => $rows) {
            $sheet = $book->createSheet()->setTitle('S'.($i + 1));
            foreach ($rows as $r => $cells) {
                foreach ($cells as $c => $value) {
                    if ($value !== null) {
                        $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, DataType::TYPE_STRING);
                    }
                }
            }
        }
        $file = tempnam(sys_get_temp_dir(), 'rbx');
        $this->tmp[] = $file;
        IOFactory::createWriter($book, 'Xlsx')->save($file);

        return new UploadedFile($file, 'rows.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function exclude(UploadedFile $file, int $report = 1)
    {
        return $this->post(route('rb.reports.exclude_file', $report), ['exclude_file' => $file], ['Accept' => 'application/json']);
    }

    private function pass(string $rtom, int $report = 1)
    {
        return $this->post(route('rb.reports.pass', $report), ['rtom' => $rtom]);
    }

    private function drafts(int $report = 1): array
    {
        return DB::table('call_center_report_draft_hidden_rows')->where('call_center_report_id', $report)
            ->orderBy('master_dataset_row_id')->pluck('master_dataset_row_id')->map(fn ($id) => (int) $id)->all();
    }

    private function committed(int $report = 1): array
    {
        return DB::table('call_center_report_hidden_rows')->where('call_center_report_id', $report)
            ->orderBy('master_dataset_row_id')->pluck('master_dataset_row_id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_exclude_hides_only_matching_rows_of_the_region_and_report(): void
    {
        // Row 4's account belongs to another region; the last account does not exist.
        $response = $this->exclude($this->xlsx([['Account Num'], ['0012345678'], ['0022222222'], ['999']], []), 2)
            ->assertOk()->assertJson(['matched_rows' => 1, 'unmatched_accounts' => 2]);

        $this->assertStringContainsString('Use Pass to make it permanent', $response->json('message'));
        $this->assertSame([11], $this->drafts(2));
        $this->assertSame([], $this->drafts(1));
    }

    public function test_bad_files_are_refused_and_keep_existing_drafts(): void
    {
        $this->exclude($this->xlsx([['ACCOUNT_NUM'], ['0011111111']]))->assertOk();

        $this->exclude($this->xlsx([['Name'], ['0012345678']]))->assertStatus(422)->assertJsonValidationErrors('exclude_file');
        $blank = $this->exclude($this->xlsx([['ACCOUNT_NUM', 'Reason'], ['0012345678', 'x'], [null, 'legal']]))->assertStatus(422);
        $this->assertStringContainsString('S1 row 3', $blank->json('message'));

        // A real xlsx whose worksheet XML is damaged.
        $broken = $this->xlsx([['ACCOUNT_NUM'], ['0012345678']]);
        $zip = new \ZipArchive;
        $zip->open($broken->getRealPath());
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet><broken');
        $zip->close();
        $this->exclude($broken)->assertStatus(422);

        $this->assertSame([3], $this->drafts());
    }

    public function test_inclusion_works_when_reference_columns_are_empty(): void
    {
        $this->exclude($this->xlsx([['ACCOUNT_NUM'], ['0012345678']]))->assertOk();

        // customer_ref and product_label are null on every row.
        $this->post(route('rb.reports.include_file', 1), ['include_file' => $this->xlsx([['ACCOUNT_NUM'], ['0012345678']])], ['Accept' => 'application/json'])
            ->assertOk()->assertJson(['matched_rows' => 1]);

        $this->assertSame([2, 3], $this->drafts());
    }

    public function test_draft_survives_logout_and_another_admins_pass_applies_it(): void
    {
        $this->exclude($this->xlsx([['ACCOUNT_NUM'], ['0012345678'], ['0011111111']]))->assertOk();

        $this->loginAs(4);
        $this->pass('KX')->assertSessionHasNoErrors();

        $this->assertSame([1], $this->committed());
        $this->assertSame([3], $this->drafts());
        $this->assertSame(1, DB::table('call_center_report_row_actions')->count());
    }

    public function test_pass_refuses_repeats_and_unknown_rtoms(): void
    {
        $this->pass('JA')->assertSessionHasErrors('review');
        $this->pass('KX')->assertSessionHasNoErrors();
        $this->pass('KX')->assertSessionHasErrors('review');

        $this->assertSame(1, DB::table('call_center_report_rtom_passes')->count());
    }

    public function test_passed_rtom_rows_stay_untouched_until_unlocked(): void
    {
        $this->exclude($this->xlsx([['ACCOUNT_NUM'], ['0012345678']]))->assertOk();
        $this->pass('KX')->assertSessionHasNoErrors();

        // Row 2 belongs to the passed RTOM, row 3 does not.
        $this->exclude($this->xlsx([['ACCOUNT_NUM'], ['0098765432'], ['0011111111']]))->assertOk();
        $this->assertSame([1], $this->committed());
        $this->assertSame([3], $this->drafts());

        $this->post(route('rb.reports.unlock', 1), ['rtom' => 'KX'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->committed());
        $this->assertSame([1, 3], $this->drafts());
        $this->assertSame(0, DB::table('call_center_report_rtom_passes')->count());
    }

    public function test_rows_can_be_hidden_and_unhidden_by_hand(): void
    {
        $hide = fn (string $action) => $this->postJson(route('rb.reports.hide_rows', 1), ['row_ids' => [1, 3, 4], 'action' => $action])->assertOk();

        $hide('hide');
        $this->assertSame([1, 3], $this->drafts());
        $hide('unhide');
        $this->assertSame([], $this->drafts());
    }

    public function test_large_reports_do_not_send_row_ids_as_parameters(): void
    {
        DB::table('call_center_reports')->where('id', 1)->update(['row_ids' => json_encode(range(1, 3000))]);
        DB::enableQueryLog();

        $this->exclude($this->xlsx([['ACCOUNT_NUM'], ['0012345678']]))->assertOk();
        $this->get(route('rb.reports', ['report' => 1]))->assertOk();
        $this->pass('KX')->assertSessionHasNoErrors();
        $this->get(route('rb.reports', ['report' => 1]))->assertOk();

        $this->assertLessThan(100, max(array_map(fn ($q) => count($q['bindings']), DB::getQueryLog())));
    }

    public function test_upload_targets_follow_the_shown_report(): void
    {
        $this->get(route('rb.reports'))->assertOk()
            ->assertSee('data-report-url="'.route('rb.reports.exclude_file', '__REPORT__').'"', false)
            ->assertSee('data-report-id="2"', false);

        $table = $this->getJson(route('rb.reports', ['report' => 1]))->assertOk()->json('table_html');
        $this->assertStringContainsString('data-report-id="1"', $table);
    }
}
