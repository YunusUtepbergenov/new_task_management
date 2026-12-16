<?php

namespace App\Models;

use App\Services\TaskService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A category of the 2026 KPI methodology; its items are rows of "scores".
 */
class KpiCategory extends Model
{
    protected static function booted(): void
    {
        static::saved(fn () => TaskService::clearKpiCategoriesCache());
        static::deleted(fn () => TaskService::clearKpiCategoriesCache());
    }

    /**
     * The category's name in the interface language: the Uzbek name under the "uz" locale,
     * otherwise the Russian name kept in "name".
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (?string $value, array $attributes): ?string => app()->getLocale() === 'uz' && ! empty($attributes['name_uz'] ?? null)
            ? $attributes['name_uz']
            : $value);
    }

    public function scores(): HasMany
    {
        return $this->hasMany(Scores::class);
    }
}
