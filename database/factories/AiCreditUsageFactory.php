<?php

namespace Database\Factories;

use App\Models\AiCreditPeriod;
use App\Models\AiCreditUsage;
use App\Models\QuestionGenerationRun;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AiCreditUsage>
 */
class AiCreditUsageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ai_credit_period_id' => AiCreditPeriod::factory(),
            'question_generation_run_id' => QuestionGenerationRun::factory(),
            'queue_job_id' => (string) Str::uuid(),
            'status' => AiCreditUsage::STATUS_RELEASED,
            'requested_credits' => 3,
            'charged_credits' => 0,
            'resolved_at' => now(),
        ];
    }
}
