<?php

namespace App\Livewire\Reports;

use App\Models\KpiPenalty;
use App\Models\KpiPeriod;
use App\Models\User;
use App\Services\KpiCalculator;
use App\Services\TaskService;
use App\Traits\HasTaskDeletion;
use App\Traits\ReviewsKpiMonth;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One research employee's KPI month: the tasks it counts and the late ones, for everyone who
 * opens the month's list, with steps to the previous or next employee of that list. Only the
 * director and deputies change anything: they take points for a task, change its score, and
 * score the month's especially important work (category 12). Deputies also move tasks to another
 * category and delete them.
 */
class KpiReviewEmployee extends Component
{
    use HasTaskDeletion {
        deleteTask as private deleteTaskWithFiles;
    }
    use ReviewsKpiMonth;

    public User $employee;

    /**
     * The employees of the list, in its order when the page opened.
     *
     * @var list<int>
     */
    #[Locked]
    public array $order = [];

    public function mount(User $user): void
    {
        Gate::authorize('view', KpiPeriod::class);

        $this->employee = $user;
        $this->settleMonth();
        $this->order = $this->ranking->pluck('user_id')->all();
    }

    /**
     * Take the deputy penalty for one of the employee's counted tasks.
     */
    public function penalize(KpiCalculator $calculator, int $taskId): void
    {
        Gate::authorize('review', KpiPeriod::class);
        $this->resetErrorBag();

        try {
            $calculator->penalize($this->period, $this->employee->tasks()->findOrFail($taskId), Auth::user());
        } catch (DomainException $exception) {
            $this->addError('review', $exception->getMessage());
        }
    }

    public function withdrawPenalty(KpiCalculator $calculator, int $penaltyId): void
    {
        Gate::authorize('review', KpiPeriod::class);
        $this->resetErrorBag();

        $penalty = KpiPenalty::query()
            ->where('type', KpiPenalty::MANUAL)
            ->where('user_id', $this->employee->id)
            ->findOrFail($penaltyId);

        try {
            $calculator->withdraw($penalty);
        } catch (DomainException $exception) {
            $this->addError('review', $exception->getMessage());
        }
    }

    /**
     * Give one of the employee's counted tasks a new score, and tell the page whether it took.
     */
    public function changeScore(KpiCalculator $calculator, int $taskId, mixed $score): bool
    {
        Gate::authorize('review', KpiPeriod::class);
        $this->resetErrorBag();

        $task = $this->employee->tasks()->findOrFail($taskId);

        if (! is_numeric($score)) {
            $this->addError('score.'.$taskId, __('kpi.score_out_of_range', ['max' => $task->maxScore() ?? 0]));

            return false;
        }

        try {
            $calculator->changeScore($this->period, $task, (float) $score, Auth::user());
        } catch (DomainException $exception) {
            $this->addError('score.'.$taskId, $exception->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Move one of the employee's counted tasks to another category, and tell the page whether
     * it took. Only deputies do this.
     */
    public function changeCategory(KpiCalculator $calculator, int $taskId, string $category): bool
    {
        abort_unless($this->canRecategorize(), 403);
        $this->resetErrorBag();

        try {
            $calculator->changeCategory($this->period, $this->employee->tasks()->findOrFail($taskId), $category, Auth::user());
        } catch (DomainException $exception) {
            $this->addError('category', $exception->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Score the employee's especially important assignments and complex tasks of the month,
     * category 12, with a note of what the score is for, and tell the page whether it took. An
     * empty score takes back the one given, with its note; a note needs a score.
     */
    public function giveSpecialScore(KpiCalculator $calculator, mixed $points, ?string $note = null): bool
    {
        Gate::authorize('review', KpiPeriod::class);
        $this->resetErrorBag();

        $isEmpty = $points === null || trim((string) $points) === '';

        if (! $isEmpty && ! is_numeric($points)) {
            $this->addError('special', __('kpi.score_out_of_range', ['max' => config('kpi.special_score_max')]));

            return false;
        }

        if ($isEmpty && trim((string) $note) !== '' && ! $this->period->specialScores()->where('user_id', $this->employee->id)->exists()) {
            $this->addError('special', __('kpi.note_without_score'));

            return false;
        }

        try {
            $calculator->giveSpecialScore($this->period, $this->employee, $isEmpty ? null : (float) $points, Auth::user(), $note);
        } catch (DomainException $exception) {
            $this->addError('special', $exception->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Only deputies delete tasks here: elsewhere people may delete the tasks they created, but
     * these have already been scored.
     */
    public function deleteTask(int $taskId): void
    {
        abort_unless($this->canDelete(), 403);

        $this->deleteTaskWithFiles($taskId);
    }

    public function render(): View
    {
        $results = $this->ranking->keyBy('user_id');
        $position = array_search($this->employee->id, $this->order);

        abort_if($position === false || ! $results->has($this->employee->id), 404);

        return view('livewire.reports.kpi-review-employee', [
            'period' => $this->period,
            'result' => $results->get($this->employee->id),
            'position' => $position + 1,
            'total' => count($this->order),
            'previous' => $results->get($this->order[$position - 1] ?? 0),
            'next' => $results->get($this->order[$position + 1] ?? 0),
            'breakdown' => app(KpiCalculator::class)->breakdown($this->period, $this->employee),
            'listQuery' => $this->listQuery(),
            'canReview' => Gate::allows('review', KpiPeriod::class),
            'canDelete' => $this->canDelete(),
            'canRecategorize' => $this->canRecategorize(),
            'categoryOptions' => $this->canRecategorize() ? (new TaskService())->categoryOptions() : [],
        ]);
    }

    private function canRecategorize(): bool
    {
        return Auth::user()->isDeputy();
    }

    private function canDelete(): bool
    {
        return Auth::user()->isDeputy();
    }
}
