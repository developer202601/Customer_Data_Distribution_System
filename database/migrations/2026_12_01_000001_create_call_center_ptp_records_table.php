<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_center_ptp_records', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('assignment_id')->unique();
            $table->unsignedBigInteger('agent_id')->nullable()->index();
            $table->string('account_number', 100)->nullable()->index();
            $table->string('report_type', 32)->nullable()->index();

            $table->unsignedTinyInteger('current_round')->default(1);
            $table->date('latest_ptp_date')->nullable()->index();
            $table->string('status', 20)->default('pending')->index();

            for ($round = 1; $round <= 5; $round++) {
                $table->date("ptp_date_{$round}")->nullable();
                $table->string("ptp_reason_{$round}", 150)->nullable();
                $table->text("ptp_note_{$round}")->nullable();
                $table->timestamp("ptp_logged_at_{$round}")->nullable();
                $table->unsignedBigInteger("ptp_interaction_id_{$round}")->nullable();
            }

            $table->timestamps();

            $table->foreign('assignment_id')
                ->references('id')->on('call_center_row_assignments')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_center_ptp_records');
    }
};
