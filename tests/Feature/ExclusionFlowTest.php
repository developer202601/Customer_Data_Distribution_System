<?php

namespace Tests\Feature;

use App\Jobs\ProcessExclusionUpload;
use App\Models\DatasetExport;
use App\Models\MasterDatasetProcess;
use App\Models\MasterDatasetRow;
use App\Support\DatasetJobTracker;
use App\Support\MasterDatasetWorkflowService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class ExclusionFlowTest extends TestCase
{
    private array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Choose the database here: CI environment variables override phpunit.xml.
        config([
            'database.connections.exclusion_flow_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'database.default' => 'exclusion_flow_test',
        ]);
        Storage::fake('local');
        config(['filesystems.default' => 'local']);
        $dec = ['latest_bill_mny', 'new_arrears_value', 'payments_value', 'new_arrears_secondary_value', 'credit_score', 'last_payment_amount', 'outstanding_balance'];
        Schema::create('master_dataset_processes', function (Blueprint $t) {
            $t->id();
            foreach ((new MasterDatasetProcess)->getFillable() as $c) {
                str_ends_with($c, '_count') || $c === 'user_id' ? $t->integer($c)->nullable() : $t->text($c)->nullable();
            } $t->timestamps();
        });
        Schema::create('master_dataset_rows', function (Blueprint $t) use ($dec) {
            $t->id();
            foreach ((new MasterDatasetRow)->getFillable() as $c) {
                if ($c === 'excluded') {
                    $t->boolean($c)->default(false);
                } elseif (in_array($c, $dec)) {
                    $t->decimal($c, 18, 2)->nullable();
                } elseif (in_array($c, ['process_id', 'exclusion_priority'])) {
                    $t->integer($c)->nullable();
                } else {
                    $t->string($c)->nullable();
                }
            } $t->timestamps();
        });
        Schema::create('configurations', function (Blueprint $t) {
            $t->id();
            $t->string('config_name');
            $t->string('value')->nullable();
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('username')->nullable();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('dataset_exports', function (Blueprint $t) {
            $t->id();
            foreach ((new DatasetExport)->getFillable() as $c) {
                $t->text($c)->nullable();
            } $t->timestamps();
        });
        $this->withSession(['user' => ['id' => 1, 'username' => '000001', 'system' => 'master', 'is_admin' => true]]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        } parent::tearDown();
    }

    private function process(string $status = 'awaiting_exclusions'): MasterDatasetProcess
    {
        $p = MasterDatasetProcess::create(['token' => (string) Str::uuid(), 'dataset_month' => '202612', 'master_archive_path' => 'm/a.xlsx', 'master_workbook_path' => 'm/a.xlsx', 'storage_disk' => 'local', 'user_id' => 1, 'status' => $status]);
        Storage::disk('local')->put('m/a.xlsx', 'x');
        foreach (['0012345678', '0098765432', '1111111111', '2222222222'] as $a) {
            MasterDatasetRow::create(['process_id' => $p->id, 'account_num' => $a, 'customer_ref' => 'CR'.$a, 'medium' => 'FTTH', 'slt_gl_sub_segment' => 'Retail', 'latest_bill_mny' => 3000, 'new_arrears_value' => 4000, 'call_reminder' => 'CALL', 'excluded' => false]);
        }

        return $p;
    }

    private function xlsx(array ...$sheets): UploadedFile
    {
        $b = new Spreadsheet;
        $b->removeSheetByIndex(0);
        foreach ($sheets as $i => $rows) {
            $s = $b->createSheet();
            $s->setTitle('S'.$i);
            foreach ($rows as $r => $cols) {
                foreach ($cols as $c => $v) {
                    if ($v !== null) {
                        $s->setCellValueExplicit([$c + 1, $r + 1], $v, is_string($v) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                    }
                }
            }
        }
        $f = tempnam(sys_get_temp_dir(), 'exc');
        $this->tmp[] = $f;
        IOFactory::createWriter($b, 'Xlsx')->save($f);

        return new UploadedFile($f, 'legal.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function select($p)
    {
        $this->get(route('process.assignments.report', $p))->assertRedirect(route('process.exclusions.create'));
    }

    private function apply($f)
    {
        return $this->post(route('process.exclusions.store'), ['exclusions' => [$f]]);
    }

    private function confirm()
    {
        return $this->post(route('process.confirm.store'), ['upper_range' => 10000, 'lower_range' => 3000, 'call_center_staff_quota' => 1, 'call_center_quota' => 1, 'staff_quota' => 1, 'mediums' => ['FTTH']]);
    }

    public function test_page_text()
    {
        $p = $this->process();
        $this->select($p);
        $this->get(route('process.exclusions.create'))->assertOk()->assertDontSee('CUSTOMER_REF')->assertDontSee('master-sample')->assertSee('is the only required column')->assertSee('exclusion-skip-button')->assertSee('exclusion-apply-button')->assertSee('exclusion-files');
    }

    public function test_full_flow()
    {
        $p = $this->process();
        $this->select($p);
        $this->apply($this->xlsx([['Account Num', 'Reason'], ['0012345678', 'Legal dispute'], [null, null], ['9999999999', 'x']], [['ACCOUNT_NUM'], ['0098765432']]))->assertSessionHasNoErrors()->assertRedirect(route('process.confirm.create'));
        $this->assertSame('waiting_confirmation', $p->fresh()->status);
        $r = MasterDatasetRow::where('excluded', true)->orderBy('id')->pluck('exclusion_reason', 'account_num')->all();
        $this->assertSame(['0012345678' => 'Excluded via legal.xlsx (Legal dispute)', '0098765432' => 'Excluded via legal.xlsx'], $r);
        $this->get(route('process.confirm.create'))->assertOk();
        $this->confirm()->assertRedirect(route('process.running.show'));
        $this->assertSame('ready', $p->fresh()->status);
        $this->assertSame(12, DB::table('dataset_exports')->where('status', 'ready')->count());
        $x = DB::table('dataset_exports')->where('bucket', 'excluded')->first();
        $csv = Storage::disk('local')->get($x->file_path);
        $this->assertStringContainsString('0012345678', $csv);
        $this->assertStringNotContainsString('1111111111', $csv);
        $this->assertSame(0, MasterDatasetRow::whereNull('assigned_to')->count());
    }

    public function test_skip()
    {
        $p = $this->process();
        $this->select($p);
        $this->post(route('process.exclusions.skip'))->assertRedirect(route('process.confirm.create'));
        $this->assertSame('waiting_confirmation', $p->fresh()->status);
        $this->assertSame(0, MasterDatasetRow::where('excluded', true)->count());
    }

    private function assertReopenedWithError(MasterDatasetProcess $p, string $error): void
    {
        $this->assertSame('awaiting_exclusions', $p->fresh()->status);
        $this->assertSame(4, MasterDatasetRow::where('process_id', $p->id)->count());
        $this->assertSame(0, MasterDatasetRow::where('excluded', true)->count());
        Storage::disk('local')->assertExists('m/a.xlsx');
        $this->getJson(route('process.status.current'))->assertOk()->assertJson(['redirect_url' => route('process.exclusions.create')]);
        $this->get(route('process.confirm.create'))->assertRedirect(route('process.exclusions.create'));
        $this->get(route('process.exclusions.create'))->assertOk()->assertSee($error);
    }

    public function test_failed_exclusions_keep_dataset_and_can_be_retried()
    {
        $p = $this->process();
        $this->select($p);
        $this->apply($this->xlsx([['CUSTOMER_REF'], ['CR0012345678']]));
        $this->assertReopenedWithError($p, 'required column ACCOUNT_NUM is missing');

        $this->apply($this->xlsx([['ACCOUNT_NUM'], ['0012345678']]))->assertRedirect(route('process.confirm.create'));
        $this->assertSame('waiting_confirmation', $p->fresh()->status);
        $this->assertNull($p->fresh()->failure_reason);
        $this->assertSame(['0012345678'], MasterDatasetRow::where('excluded', true)->pluck('account_num')->all());
    }

    public function test_blank_account_keeps_dataset()
    {
        $p = $this->process();
        $this->select($p);
        $this->apply($this->xlsx([['ACCOUNT_NUM', 'REASON'], ['0012345678', 'a'], [null, 'no account']]));
        $this->assertReopenedWithError($p, 'File legal.xlsx, row 3, column ACCOUNT_NUM: value is required.');
    }

    public function test_missing_files_never_continue_without_exclusions()
    {
        $p = $this->process();
        $this->select($p);
        ProcessExclusionUpload::dispatch($p->id, [['path' => 'gone.xlsx', 'name' => 'gone.xlsx', 'mime' => null]], ['id' => 1]);
        $this->assertReopenedWithError($p, 'no longer available');
    }

    public function test_second_submission_is_refused()
    {
        Queue::fake();
        $p = $this->process();
        $this->select($p);
        $file = fn () => $this->xlsx([['ACCOUNT_NUM'], ['0012345678']]);
        $this->apply($file())->assertRedirect(route('process.confirm.create'));
        $this->assertSame('exclusions_applying', $p->fresh()->status);

        $this->get(route('process.exclusions.create'))->assertRedirect(route('process.confirm.create'));
        $this->apply($file())->assertRedirect(route('process.confirm.create'));
        $this->post(route('process.exclusions.skip'))->assertRedirect(route('process.confirm.create'));
        $this->postJson(route('process.exclusions.store'))->assertOk()->assertJson(['redirect_url' => route('process.confirm.create')]);
        $this->postJson(route('process.exclusions.upload.single'))->assertStatus(409);
        Queue::assertPushed(ProcessExclusionUpload::class, 1);
    }

    public function test_repeated_job_does_not_touch_finished_dataset()
    {
        $p = $this->process('waiting_confirmation');
        ProcessExclusionUpload::dispatch($p->id, [], ['id' => 1]);
        $this->assertSame('waiting_confirmation', $p->fresh()->status);
        $this->assertSame(4, MasterDatasetRow::where('process_id', $p->id)->count());
    }

    public function test_submission_during_ingestion_is_refused()
    {
        Queue::fake();
        $p = $this->process('records_inserting');
        $this->withSession(['master.dataset.process_id' => $p->id]);
        $this->post(route('process.exclusions.skip'))->assertSessionHasErrors('exclusions');
        $this->assertSame('records_inserting', $p->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_older_dataset_stays_selected_through_confirmation()
    {
        $old = $this->process();
        $new = $this->process('waiting_confirmation');
        $this->select($old);
        $this->post(route('process.exclusions.skip'));
        $this->getJson(route('process.status.current'))->assertOk();
        $this->assertSame($old->id, session('master.dataset.process_id'));
        $this->get(route('process.confirm.create'))->assertOk()->assertViewHas('process', fn ($p) => $p->id === $old->id);
        $this->confirm();
        $this->assertSame('ready', $old->fresh()->status);
        $this->assertSame('waiting_confirmation', $new->fresh()->status);
        $this->assertNull($new->fresh()->assignment_config_set_at);
    }

    public function test_latest_dataset_is_used_when_none_is_selected()
    {
        $this->process('waiting_confirmation');
        $new = $this->process('waiting_confirmation');
        $this->get(route('process.confirm.create'))->assertOk()->assertViewHas('process', fn ($p) => $p->id === $new->id);
        session()->forget('master.dataset.process_id');
        $this->getJson(route('process.status.current'))->assertOk();
        $this->assertSame($new->id, session('master.dataset.process_id'));
    }

    private function useDatabaseQueue(): void
    {
        Schema::create('jobs', function (Blueprint $t) {
            $t->id();
            $t->string('queue');
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        $dir = sys_get_temp_dir().'/dataset-jobs-'.uniqid();
        mkdir($dir);
        config(['queue.default' => 'database', 'queue.dataset_job_path' => $dir]);
        $this->beforeApplicationDestroyed(function () use ($dir) {
            array_map('unlink', glob($dir.'/*'));
            rmdir($dir);
        });
    }

    /** Reserve the queued job like a worker would, holding its marker in a real child process. */
    private function startWorkerProcess(MasterDatasetProcess $p, int $attempts)
    {
        DB::table('jobs')->update(['reserved_at' => time(), 'attempts' => $attempts]);
        $path = config('queue.dataset_job_path')."/{$p->id}-exclusions.lock";
        file_put_contents($path, json_encode(['job_id' => DB::table('jobs')->value('id'), 'attempts' => $attempts, 'connection' => 'database']));
        touch($path, time() - 60);
        $code = '$h = fopen($argv[1], "r"); flock($h, LOCK_EX); echo "locked\n"; sleep(30);';
        $worker = proc_open([PHP_BINARY, '-r', $code, '--', $path], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame('locked', trim(fgets($pipes[1])));

        return $worker;
    }

    private function kill($worker): void
    {
        proc_terminate($worker, 9);
        proc_close($worker);
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'exports', '--once' => true, '--sleep' => 0]);
    }

    public function test_crashed_exclusion_job_is_restarted()
    {
        $this->useDatabaseQueue();
        $p = $this->process();
        $this->select($p);
        $this->apply($this->xlsx([['ACCOUNT_NUM'], ['0012345678']]));
        $worker = $this->startWorkerProcess($p, 1);
        Cache::lock('master:ingest:slot:1', 100, 'dead')->get();
        app(DatasetJobTracker::class)->rememberSlot($p->id, 'master:ingest:slot:1', 'dead', 100);

        // Alive: polling must leave the running job alone.
        $this->getJson(route('process.status.current'))->assertOk();
        $this->assertNotNull(DB::table('jobs')->value('reserved_at'));

        $this->kill($worker);
        $this->getJson(route('process.status.current'))->assertJson(['status' => 'exclusions_applying']);
        $this->assertNull(DB::table('jobs')->value('reserved_at'));
        $this->assertTrue(Cache::lock('master:ingest:slot:1', 1)->get());
        Cache::lock('master:ingest:slot:1')->forceRelease();

        $this->work();
        $this->assertSame('waiting_confirmation', $p->fresh()->status);
        $this->assertSame(['0012345678'], MasterDatasetRow::where('excluded', true)->pluck('account_num')->all());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame([], glob(config('queue.dataset_job_path').'/*'));
    }

    public function test_repeatedly_crashing_job_reopens_exclusions()
    {
        $this->useDatabaseQueue();
        $p = $this->process();
        $this->select($p);
        $this->post(route('process.exclusions.skip'));
        $this->kill($this->startWorkerProcess($p, 3));
        $this->getJson(route('process.status.current'))->assertOk();
        $this->assertReopenedWithError($p, 'stopped unexpectedly');
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_assignment_and_exports_run_through_database_queue()
    {
        $this->useDatabaseQueue();
        $p = $this->process('waiting_confirmation');
        $this->withSession(['master.dataset.process_id' => $p->id]);
        $this->confirm();
        $this->work();
        $this->assertSame('exports_pending', $p->fresh()->status);
        $this->work();
        $this->assertSame('ready', $p->fresh()->status);
        $this->assertSame([], glob(config('queue.dataset_job_path').'/*'));
    }

    public function test_new_master_upload_keeps_previous_unfinished_dataset()
    {
        Queue::fake();
        $old = $this->process();
        $this->mock(MasterDatasetWorkflowService::class)->shouldReceive('queueMasterArchive')->once()->andReturnUsing(fn () => $this->process('validating'));
        Storage::disk('local')->put('staged.xlsx', 'x');
        $this->withSession([
            'master.dataset.process_id' => $old->id,
            'master.dataset.staged_upload' => ['token' => 't', 'relative_path' => 'staged.xlsx', 'original_name' => 'new.xlsx'],
        ]);
        $this->postJson(route('master.upload.chunks.submit'), ['staged_upload_token' => 't'])->assertOk();

        $this->assertSame('awaiting_exclusions', $old->fresh()?->status);
        $this->assertSame(4, MasterDatasetRow::where('process_id', $old->id)->count());
        Storage::disk('local')->assertExists('m/a.xlsx');
        $this->assertNotSame($old->id, session('master.dataset.process_id'));
    }
}
