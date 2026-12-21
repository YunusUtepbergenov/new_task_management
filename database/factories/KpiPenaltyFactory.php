<?php

namespace Database\Factories;

use App\Models\KpiPenalty;
use App\Models\KpiPeriod;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KpiPenalty>
 */
class KpiPenaltyFactory extends Factory
{
    /**
     * A deputy's 10 points off.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kpi_period_id' => KpiPeriod::factory(),
            'user_id' => User::factory(),
            'type' => KpiPenalty::MANUAL,
            'points' => 10,
            'created_by' => User::factory(),
        ];
    }
}
