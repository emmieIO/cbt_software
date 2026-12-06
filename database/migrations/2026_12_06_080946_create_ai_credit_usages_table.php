<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ai_credit_usages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ai_credit_period_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('question_generation_run_id')->nullable()->unique()
                ->constrained()->nullOnDelete();
            $table->uuid('queue_job_id')->unique();
            $table->string('status', 16)->default('reserved');
            $table->unsignedInteger('requested_credits');
            $table->unsignedInteger('charged_credits')->default(0);
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_credit_usages');
    }
};
