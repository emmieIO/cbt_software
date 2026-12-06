<?php

namespace Database\Factories;

use App\Models\AiCreditPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiCreditPeriod>
 */
class AiCreditPeriodFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'starts_on' => now()->startOfMonth()->toDateString(),
            'ends_on' => now()->startOfMonth()->addMonth()->toDateString(),
            'credit_limit' => 5000,
            'used_credits' => 0,
            'reserved_credits' => 0,
        ];
    }
}
