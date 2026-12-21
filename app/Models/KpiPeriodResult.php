<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An employee's KPI for a month: saved when the month closes, or worked out on the fly while
 * it is open.
 */
class KpiPeriodResult extends Model
{
    protected $fillable = [
        'kpi_period_id',
        'user_id',
        'done_tasks',
        'points',
        'special_points',
        'late_tasks',
        'penalty',
        'score',
        'bonus_percent',
    ];

    protected function casts(): array
    {
        return [
            'done_tasks' => 'integer',
            'points' => 'float',
            'special_points' => 'float',
            'late_tasks' => 'integer',
            'penalty' => 'integer',
            'score' => 'float',
            'bonus_percent' => 'float',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(KpiPeriod::class, 'kpi_period_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
