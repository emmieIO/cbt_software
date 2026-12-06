<?php

namespace Database\Factories;

use App\Models\AcademicSession;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AcademicSession>
 */
class AcademicSessionFactory extends Factory
{
    public function definition(): array
    {
        do {
            $startYear = fake()->unique()->numberBetween(2000, 2090);
            $name = "{$startYear}/".($startYear + 1);
        } while (AcademicSession::query()->where('name', $name)->exists());

        return [
            'name' => $name,
            'starts_at' => "{$startYear}-09-01",
            'ends_at' => ($startYear + 1).'-08-31',
            'is_active' => false,
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['is_active' => true]);
    }
}
