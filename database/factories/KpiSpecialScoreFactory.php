<?php

namespace Database\Factories;

use App\Models\KpiPeriod;
use App\Models\KpiSpecialScore;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KpiSpecialScore>
 */
class KpiSpecialScoreFactory extends Factory
{
    /**
     * A deputy's category-12 score for the month.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kpi_period_id' => KpiPeriod::factory(),
            'user_id' => User::factory(),
            'points' => fake()->numberBetween(5, 50),
            'given_by' => User::factory(),
        ];
    }
}
