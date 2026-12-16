<?php

namespace App\Models;

use App\Services\TaskService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Scores extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(fn () => TaskService::clearScoresCache());
        static::deleted(fn () => TaskService::clearScoresCache());
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * The category's name in the interface language: the Uzbek name under the "uz" locale
     * when one is stored, otherwise the Russian name kept in "name".
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (?string $value, array $attributes): ?string => app()->getLocale() === 'uz' && ! empty($attributes['name_uz'] ?? null)
            ? $attributes['name_uz']
            : $value);
    }

    public function tasks(){
        return $this->hasMany(Task::class, 'score_id', 'id');
    }

    /**
     * The 2026 methodology category of this item; null for the categories it replaced and for
     * support-staff categories.
     */
    public function kpiCategory(): BelongsTo
    {
        return $this->belongsTo(KpiCategory::class);
    }
}
