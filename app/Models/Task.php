<?php

namespace App\Models;

use App\Services\TaskService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Task extends Model
{
    use HasFactory;

    protected $fillable = [
        'creator_id',
        'user_id',
        'sector_id',
        'project_id',
        'type_id',
        'priority_id',
        'score_id',
        'kpi_category_id',
        'name',
        'description',
        'deadline',
        'status',
        'overdue',
        'repeat_id',
        'total',
        'extended_deadline',
        'for_protocol',
        'group_id',
    ];

    /**
     * A task that gets an item also gets the item's 2026 methodology category, or none for an
     * item outside the methodology, so the two never disagree.
     */
    protected static function booted(): void
    {
        static::saving(function (Task $task): void {
            if ($task->score_id !== null && $task->isDirty('score_id')) {
                $task->kpi_category_id = TaskService::cachedScores()->firstWhere('id', $task->score_id)?->kpi_category_id;
            }
        });
    }

    public function sector(){
        return $this->belongsTo(Sector::class);
    }

    public function username($id){
        $user = User::find($id);
        $name = Str::words($user->name, 2, '');
        return $name;
    }

    public function employee_name(){
        $name = Str::words($this->user->name, 2, '');
        return $name;
    }

    public function creator_name(){
        $name = Str::words($this->user->name, 2, '');
        return $name;
    }

    public function executers(){
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function type(){
        return $this->belongsTo(Type::class);
    }

    public function score(){
        return $this->belongsTo(Scores::class);
    }

    /**
     * The 2026 methodology category of the task's subcategory, both picked when the task is
     * created. Tasks created before that have the category alone until a subcategory is assigned.
     */
    public function kpiCategory(): BelongsTo
    {
        return $this->belongsTo(KpiCategory::class);
    }

    /**
     * The KPI month the task's score counted in, once that month is closed.
     */
    public function kpiPeriod(): BelongsTo
    {
        return $this->belongsTo(KpiPeriod::class);
    }

    /**
     * Points KPI months took for the task: for being late, or by a deputy.
     */
    public function kpiPenalties(): HasMany
    {
        return $this->hasMany(KpiPenalty::class);
    }

    /**
     * The category to show for the task: its item once it has one, otherwise its 2026
     * methodology category.
     */
    public function categoryName(): ?string
    {
        return $this->score?->name ?? $this->kpiCategory?->name;
    }

    /**
     * The range the task's score must fall in: its item's, or, while a 2026 methodology task
     * has no subcategory, the widest range among its category's subcategories.
     *
     * @return array{min: int, max: ?int}|null
     */
    public function scoreRange(): ?array
    {
        $items = $this->scoringItems();

        return $items->isEmpty() ? null : ['min' => $items->min('min_score'), 'max' => $items->max('max_score')];
    }

    /**
     * The most the task can be scored, shown next to its score.
     */
    public function maxScore(): ?int
    {
        return $this->scoringItems()->max('max_score');
    }

    /**
     * The items the task's score is limited by: its own item, or, while a 2026 methodology task
     * has no subcategory, every subcategory of its category.
     */
    private function scoringItems(): Collection
    {
        if ($this->score) {
            return new Collection([$this->score]);
        }

        return $this->kpi_category_id
            ? (new TaskService())->subcategoriesOf($this->kpi_category_id)
            : new Collection();
    }

    public function priority(){
        return $this->belongsTo(Priority::class);
    }

    public function response(){
        return $this->hasOne(Response::class);
    }

    public function project(){
        return $this->belongsTo(Project::class);
    }

    public function creator(){
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function user(){
        return $this->belongsTo(User::class);
    }

    public function files(){
        return $this->hasMany(File::class);
    }

    public function comments(){
        return $this->hasMany(Comment::class);
    }

    public function logs(){
        return $this->hasMany(TaskLog::class);
    }

    public function overdueTasks(){
        return $this->where('overdue', 1);
    }

    public function newTasks(){
        return $this->where('overdue', 0)->where('status', 'Не прочитано');
    }

    public function doingTasks(){
        return $this->where('overdue', 0)->where('status', 'Выполняется');
    }

    public function confirmTasks(){
        return $this->where('status', 'Ждет подтверждения');
    }

    public function finishedTasks(){
        return $this->where('overdue', 0)->where('status', 'Выполнено');
    }

    public function repeat(){
        return $this->hasOne(Repeat::class);
    }
}
