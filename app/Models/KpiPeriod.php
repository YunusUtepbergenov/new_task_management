<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A month of the 2026 KPI methodology, scored while open and closed by a deputy.
 */
class KpiPeriod extends Model
{
    use HasFactory;

    protected $fillable = [
        'month',
        'closed_at',
        'closed_by',
    ];

    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
        ];
    }

    /**
     * The month's first day, stored as a plain date on every database, so a lookup by date
     * string finds it.
     */
    protected function month(): Attribute
    {
        return Attribute::make(
            get: fn (string $value): Carbon => Carbon::parse($value)->startOfDay(),
            set: fn (mixed $value): string => Carbon::parse($value)->toDateString(),
        );
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /**
     * The month's name in the interface language, such as "Декабрь 2026".
     */
    public function label(): string
    {
        return Str::ucfirst($this->month->copy()->locale(app()->getLocale())->translatedFormat('F Y'));
    }

    /**
     * The first day after the month: the tasks it counts are due before it.
     */
    public function end(): Carbon
    {
        return $this->month->copy()->addMonth();
    }

    public function results(): HasMany
    {
        return $this->hasMany(KpiPeriodResult::class);
    }

    public function penalties(): HasMany
    {
        return $this->hasMany(KpiPenalty::class);
    }

    /**
     * The category-12 scores deputies gave in the month.
     */
    public function specialScores(): HasMany
    {
        return $this->hasMany(KpiSpecialScore::class);
    }

    /**
     * The tasks whose scores the month counted, once it is closed.
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
