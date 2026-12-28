<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MasterUploadSizeLimitTest extends TestCase
{
    private const LIMIT = 150 * 1024 * 1024;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Storage::fake('local');
    }

    public function test_accepts_a_workbook_up_to_the_limit(): void
    {
        $this->startUpload(self::LIMIT)->assertOk()->assertJsonStructure(['upload_token', 'chunk_size']);
    }

    public function test_rejects_a_larger_workbook_with_a_readable_message(): void
    {
        $this->startUpload(self::LIMIT + 1)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file_size' => 'The master workbook must not be larger than 150 MB.']);
    }

    private function startUpload(int $bytes): TestResponse
    {
        return $this->withSession(['user' => ['id' => 1, 'system' => 'master', 'assignment' => null, 'is_admin' => true]])
            ->postJson(route('master.upload.chunks.start'), ['file_name' => 'master.xlsx', 'file_size' => $bytes]);
    }
}
