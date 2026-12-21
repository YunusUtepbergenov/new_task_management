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

    /**
     * Prefix of the task category select's value for a task created under a 2026 methodology
     * category alone, as tasks were before they got their subcategory on creation.
     */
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
     * The subcategories of a 2026 methodology category, including one no longer given to new
     * tasks, so a task created under the category alone is still scored within them.
     */
    public function subcategoriesOf(int $kpiCategoryId): \Illuminate\Database\Eloquent\Collection
    {
        return self::cachedScores()->where('kpi_category_id', $kpiCategoryId)->sortBy('id')->values();
    }

    /**
     * The groups of the task category select. Each 2026 methodology category is a group of its
     * subcategories, and a category with one subcategory is that option alone, without a group.
     * Category 12 has no active subcategory, because a deputy scores it once a month, so it is
     * left out. For those who also give tasks to support staff, the support-staff groups follow.
     *
     * @return list<array{label: ?string, options: list<array{value: string, name: string, max_score: ?int}>}>
     */
    public function categoryOptions(bool $withSupportStaff = false): array
    {
        $toOptions = fn (\Illuminate\Database\Eloquent\Collection $scores): array => $scores->map(fn (Scores $score): array => [
            'value' => (string) $score->id,
            'name' => $score->name,
            'max_score' => $score->max_score,
        ])->values()->all();

        $itemsByCategory = $this->scoresList()->groupBy('kpi_category_id');

        $groups = self::cachedKpiCategories()
            ->filter(fn (KpiCategory $category): bool => $itemsByCategory->has($category->id))
            ->map(fn (KpiCategory $category): array => [
                'label' => $itemsByCategory[$category->id]->count() > 1 ? $category->name : null,
                'options' => $toOptions($itemsByCategory[$category->id]),
            ])
            ->values()
            ->all();

        if (! $withSupportStaff) {
            return $groups;
        }

        return [
            ...$groups,
            ['label' => __('tasks.categories.hr'), 'options' => $toOptions($this->hrList())],
            ['label' => __('tasks.categories.accountant'), 'options' => $toOptions($this->accountantList())],
            ['label' => __('tasks.categories.lawyer'), 'options' => $toOptions($this->lawyerList())],
            ['label' => __('tasks.categories.steward'), 'options' => $toOptions($this->maintainerList())],
            ['label' => __('tasks.categories.ict'), 'options' => $toOptions($this->ictList())],
        ];
    }

    /**
     * The values of the task category select's options.
     *
     * @return list<string>
     */
    public function categoryValues(bool $withSupportStaff = false): array
    {
        return collect($this->categoryOptions($withSupportStaff))->pluck('options')->flatten(1)->pluck('value')->all();
    }

    /**
     * The task columns an option of the task category select stands for: the item, and the 2026
     * methodology category it belongs to, if any.
     *
     * @return array{kpi_category_id: ?int, score_id: int}
     */
    public static function categoryColumns(string $value): array
    {
        return [
            'kpi_category_id' => self::cachedScores()->firstWhere('id', (int) $value)?->kpi_category_id,
            'score_id' => (int) $value,
        ];
    }

    /**
     * The task category select's value for a task: its item, or, for a task created under a
     * 2026 methodology category alone, that category.
     */
    public static function categoryValue(Task $task): ?string
    {
        if ($task->score_id !== null) {
            return (string) $task->score_id;
        }

        return $task->kpi_category_id !== null ? self::KPI_CATEGORY_PREFIX . $task->kpi_category_id : null;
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
