<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_center_report_draft_hidden_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('call_center_report_id')
                ->constrained('call_center_reports', 'id', 'cc_draft_hidden_report_fk')
                ->cascadeOnDelete();
            $table->string('region_name', 255);
            $table->foreignId('master_dataset_row_id')
                ->constrained('master_dataset_rows', 'id', 'cc_draft_hidden_row_fk')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('hidden_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['call_center_report_id', 'master_dataset_row_id'], 'cc_draft_hidden_rows_unique');
            $table->index(['call_center_report_id', 'region_name'], 'cc_draft_hidden_region_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_center_report_draft_hidden_rows');
    }
};
