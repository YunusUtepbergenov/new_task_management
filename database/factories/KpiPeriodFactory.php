<?php

namespace Database\Factories;

use App\Models\KpiPeriod;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KpiPeriod>
 */
class KpiPeriodFactory extends Factory
{
    /**
     * An open month after the methodology's first one, which the migration creates.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'month' => now()->startOfMonth()->addMonths(fake()->unique()->numberBetween(1, 600))->toDateString(),
        ];
    }

    public function closed(): static
    {
        return $this->state(fn (): array => [
            'closed_at' => now(),
            'closed_by' => User::factory(),
        ]);
    }
}
