<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Points a KPI month takes from an employee: for a late task, or given by a deputy.
 */
class KpiPenalty extends Model
{
    use HasFactory;

    /** For a task not done by its deadline, recorded when the month closes. */
    public const LATE = 'late';

    /** Given by a deputy at the end of the month. */
    public const MANUAL = 'manual';

    protected $fillable = [
        'kpi_period_id',
        'user_id',
        'task_id',
        'type',
        'points',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'points' => 'integer',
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

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
