<?php

namespace Tests\Feature;

use App\Models\CallCenterReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CallCenterReportSortTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Choose the database here: CI environment variables override phpunit.xml.
        config([
            'database.connections.report_sort_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'report_sort_test',
        ]);

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('username')->nullable();
            $t->string('name')->nullable();
            $t->string('system')->nullable();
            $t->string('assignment')->nullable();
            $t->integer('admin_prev')->default(0);
            $t->integer('status')->default(1);
            $t->integer('supervisor')->nullable();
            $t->timestamps();
        });
        Schema::create('configurations', function (Blueprint $t) {
            $t->id();
            $t->string('config_name');
            $t->string('value')->nullable();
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
        Schema::create('call_center_row_assignments', function (Blueprint $t) {
            $t->id();
            $t->integer('call_center_report_id');
            $t->integer('master_dataset_row_id');
        });
        Schema::create('master_dataset_rows', function (Blueprint $t) {
            $t->id();
            $t->string('region')->nullable();
        });
    }

    public function test_region_dashboard_does_not_sort_row_ids(): void
    {
        DB::table('users')->insert([
            'id' => 3, 'username' => '000003', 'system' => 'rb', 'assignment' => 'METRO', 'admin_prev' => 1, 'status' => 1,
        ]);
        DB::table('master_dataset_rows')->insert(['id' => 1, 'region' => 'METRO']);
        foreach ([1 => 'older-report', 2 => 'newer-report'] as $id => $token) {
            DB::table('call_center_reports')->insert([
                'id' => $id, 'master_dataset_process_id' => $id, 'token' => $token,
                'report_type' => CallCenterReport::REPORT_TYPE_REGIONAL_BILLING,
                'row_count' => 1, 'row_ids' => '[1]', 'created_at' => "2026-0{$id}-01 00:00:00",
            ]);
            DB::table('call_center_row_assignments')->insert(['call_center_report_id' => $id, 'master_dataset_row_id' => 1]);
        }

        DB::enableQueryLog();
        $this->withoutVite()
            ->withSession(['user' => ['id' => 3, 'system' => 'rb', 'assignment' => 'METRO', 'is_admin' => true]])
            ->get(route('rb.region.dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['newer-report', 'older-report']);

        $sorted = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn ($sql) => str_contains($sql, 'from "call_center_reports"') && str_contains($sql, 'order by'));
        $this->assertCount(1, $sorted);
        $this->assertStringStartsNotWith('select *', $sorted->first());
        $this->assertStringNotContainsString('row_ids', $sorted->first());

        $thresholdQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "configurations"'));
        $this->assertCount(1, $thresholdQueries, 'The threshold should be read once per request.');
    }

    public function test_refresh_loads_row_ids_after_a_light_select(): void
    {
        DB::table('call_center_reports')->insert([
            'master_dataset_process_id' => 1, 'token' => 't', 'report_type' => 'call-center', 'row_ids' => '[4,5]',
        ]);

        $report = CallCenterReport::callCenter()->withoutRowIds()->first();

        $this->assertNull($report->row_ids);
        $this->assertSame([4, 5], $report->refresh()->row_ids);
    }
}
