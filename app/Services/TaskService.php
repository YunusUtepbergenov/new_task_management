<?php

namespace App\Services;

use App\Models\KpiCategory;
use App\Models\Project;
use App\Models\Role;
use App\Models\Scores;
use App\Models\Sector;
use App\Models\Task;
use App\Models\Type;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class TaskService
{
    /** Cache TTL: 24 hours for static lookup data */
    private const STATIC_TTL = 86400;

    /** Cache TTL: 1 hour for user-related data */
    private const USER_TTL = 3600;

    /** Prefix of a 2026 methodology category's value in the task category select. */
    public const KPI_CATEGORY_PREFIX = 'kpi-';

    // ──────────────────────────────────────────
    // Cached static data
    // ──────────────────────────────────────────

    public static function cachedScores(): \Illuminate\Database\Eloquent\Collection
    {
        return Cache::remember('scores:all', self::STATIC_TTL, function () {
            return Scores::all();
        });
    }

    public static function cachedSectors(): \Illuminate\Database\Eloquent\Collection
    {
        return Cache::remember('sectors:all', self::STATIC_TTL, function () {
            return Sector::all();
        });
    }

    public static function cachedSectorsWithUsers(): \Illuminate\Database\Eloquent\Collection
    {
        return Cache::remember('sectors:with_users', self::USER_TTL, function () {
            return Sector::with(['users' => function ($query) {
                $query->select(['id', 'name', 'email', 'sector_id', 'role_id', 'leave', 'avatar', 'phone', 'birth_date', 'internal'])
                      ->where('leave', 0)
                      ->orderBy('role_id');
            }])->get();
        });
    }

    public static function cachedRoles(): \Illuminate\Database\Eloquent\Collection
    {
        return Cache::remember('roles:all', self::STATIC_TTL, function () {
            return Role::all();
        });
    }

    public static function cachedKpiCategories(): \Illuminate\Database\Eloquent\Collection
    {
        return Cache::remember('kpi_categories:all', self::STATIC_TTL, function () {
            return KpiCategory::orderBy('id')->get();
        });
    }

    // ──────────────────────────────────────────
    // Cache invalidation
    // ──────────────────────────────────────────

    public static function clearScoresCache(): void
    {
        Cache::forget('scores:all');
    }

    public static function clearSectorsCache(): void
    {
        Cache::forget('sectors:all');
        Cache::forget('sectors:with_users');
    }

    public static function clearRolesCache(): void
    {
        Cache::forget('roles:all');
    }

    public static function clearKpiCategoriesCache(): void
    {
        Cache::forget('kpi_categories:all');
    }

    public static function clearUsersCache(): void
    {
        Cache::forget('sectors:with_users');
    }

    // ──────────────────────────────────────────
    // Score lists (cached)
    // ──────────────────────────────────────────

    /**
     * The active items of the 2026 KPI methodology, the subcategories research tasks are scored
     * under, in the methodology's order.
     */
    public function scoresList(): \Illuminate\Database\Eloquent\Collection
    {
        return self::cachedScores()
            ->whereNotNull('kpi_category_id')
            ->where('is_active', true)
            ->sortBy([['kpi_category_id', 'asc'], ['id', 'asc']])
            ->values();
    }

    /**
     * The subcategories a task of the given 2026 methodology category can be scored under.
     */
    public function subcategoriesOf(int $kpiCategoryId): \Illuminate\Database\Eloquent\Collection
    {
        return $this->scoresList()->where('kpi_category_id', $kpiCategoryId)->values();
    }

    /**
     * The options of the task category select, grouped for its option groups: the 2026
     * methodology categories, then, for those who also give tasks to support staff, the
     * support-staff categories with their maximum scores.
     *
     * @return array<string, list<array{value: string, name: string, max_score: ?int}>>
     */
    public function categoryOptions(bool $withSupportStaff = false): array
    {
        $kpiCategories = self::cachedKpiCategories()->map(fn (KpiCategory $category): array => [
            'value' => self::KPI_CATEGORY_PREFIX . $category->id,
            'name' => $category->name,
            'max_score' => null,
        ])->values()->all();

        if (! $withSupportStaff) {
            return [__('tasks.categories.default') => $kpiCategories];
        }

        $toOptions = fn (\Illuminate\Database\Eloquent\Collection $scores): array => $scores->map(fn (Scores $score): array => [
            'value' => (string) $score->id,
            'name' => $score->name,
            'max_score' => $score->max_score,
        ])->values()->all();

        return [
            __('tasks.categories.researchers') => $kpiCategories,
            __('tasks.categories.hr') => $toOptions($this->hrList()),
            __('tasks.categories.accountant') => $toOptions($this->accountantList()),
            __('tasks.categories.lawyer') => $toOptions($this->lawyerList()),
            __('tasks.categories.steward') => $toOptions($this->maintainerList()),
            __('tasks.categories.ict') => $toOptions($this->ictList()),
        ];
    }

    /**
     * The values of the task category select's options.
     *
     * @return list<string>
     */
    public function categoryValues(bool $withSupportStaff = false): array
    {
        return collect($this->categoryOptions($withSupportStaff))->flatten(1)->pluck('value')->all();
    }

    /**
     * The task columns a value of the task category select stands for. A 2026 methodology
     * category leaves the item empty: the head picks it when scoring the task.
     *
     * @return array{kpi_category_id: ?int, score_id: ?int}
     */
    public static function categoryColumns(string $value): array
    {
        if (str_starts_with($value, self::KPI_CATEGORY_PREFIX)) {
            return ['kpi_category_id' => (int) substr($value, strlen(self::KPI_CATEGORY_PREFIX)), 'score_id' => null];
        }

        return ['kpi_category_id' => null, 'score_id' => (int) $value];
    }

    /**
     * The task category select's value for a task: its 2026 methodology category, otherwise
     * its own item.
     */
    public static function categoryValue(Task $task): ?string
    {
        if ($task->kpi_category_id !== null) {
            return self::KPI_CATEGORY_PREFIX . $task->kpi_category_id;
        }

        return $task->score_id !== null ? (string) $task->score_id : null;
    }

    public function hrList(): \Illuminate\Database\Eloquent\Collection
    {
        return self::cachedScores()->whereBetween('id', [49, 57])->values();
    }

    public function accountantList(): \Illuminate\Database\Eloquent\Collection
    {
        return self::cachedScores()->whereBetween('id', [58, 64])->values();
    }

    public function lawyerList(): \Illuminate\Database\Eloquent\Collection
    {
        return self::cachedScores()->whereBetween('id', [65, 71])->values();
    }

    public function maintainerList(): \Illuminate\Database\Eloquent\Collection
    {
        return self::cachedScores()->whereBetween('id', [72, 75])->values();
    }

    public function ictList(): \Illuminate\Database\Eloquent\Collection
    {
        return self::cachedScores()->whereBetween('id', [76, 80])->values();
    }

    // ──────────────────────────────────────────
    // Sector list (role-filtered, cached base)
    // ──────────────────────────────────────────

    public function sectorList(): ?\Illuminate\Database\Eloquent\Collection
    {
        $user = Auth::user();

        if ($user->isDirector() || $user->isMailer() || $user->isDeputy() || $user->isHead()) {
            return self::cachedSectorsWithUsers();
        }

        return null;
    }

    // ──────────────────────────────────────────
    // Non-cached (dynamic data)
    // ──────────────────────────────────────────

    public function projectList()
    {
        $user = Auth::user();

        if ($user->isDirector() || $user->isMailer() || $user->isDeputy() || $user->isHead() || $user->isHR()) {
            return Project::where('user_id', $user->id)->orderBy('created_at', 'DESC')->get();
        }

        return [];
    }

    public function typeList()
    {
        $user = Auth::user();

        if ($user->isDirector() || $user->isMailer() || $user->isDeputy() || $user->isHead()) {
            return Type::all();
        }

        return null;
    }
}
