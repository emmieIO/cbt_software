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
        Schema::create('ai_credit_periods', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->date('starts_on')->unique();
            $table->date('ends_on');
            $table->unsignedInteger('credit_limit')->default(5000);
            $table->unsignedInteger('used_credits')->default(0);
            $table->unsignedInteger('reserved_credits')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_credit_periods');
    }
};
