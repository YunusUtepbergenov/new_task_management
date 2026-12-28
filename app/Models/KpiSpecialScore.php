<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An employee's category-12 score for a KPI month: the deputy's score for all the especially
 * important assignments and complex tasks of the month together, given before it closes, with a
 * note of what it was given for.
 */
class KpiSpecialScore extends Model
{
    /** @use HasFactory<\Database\Factories\KpiSpecialScoreFactory> */
    use HasFactory;

    /** The longest note, in characters. */
    public const NOTE_MAX_LENGTH = 500;

    protected $fillable = [
        'kpi_period_id',
        'user_id',
        'points',
        'note',
        'given_by',
    ];

    protected function casts(): array
    {
        return [
            'points' => 'float',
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

    public function givenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by');
    }
}
