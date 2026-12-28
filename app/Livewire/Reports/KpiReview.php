<?php

namespace App\Livewire\Reports;

use App\Models\KpiPeriod;
use App\Models\KpiPeriodResult;
use App\Services\KpiCalculator;
use App\Traits\ReviewsKpiMonth;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * The month's KPI list: every research employee's result, sector by sector or by score, with a
 * page of the tasks behind it.
 * The director and deputies review those tasks and close the month; HR and the accountants
 * download the KPI table and every sector's tasks, the research staff their own sector's tasks.
 */
class KpiReview extends Component
{
    use ReviewsKpiMonth;

    public function mount(): void
    {
        Gate::authorize('view', KpiPeriod::class);

        $this->settleMonth();
    }

    public function updatedMonth(): void
    {
        $this->settleMonth();
        $this->resetErrorBag();
    }

    public function closeMonth(KpiCalculator $calculator): void
    {
        Gate::authorize('review', KpiPeriod::class);

        try {
            $calculator->close($this->period, Auth::user());
        } catch (DomainException $exception) {
            $this->addError('closing', $exception->getMessage());

            return;
        }

        $this->dispatch('success', msg: __('kpi.review.closed_message', ['month' => $this->period->label()]));
    }

    public function render(): View
    {
        $period = $this->period;
        $ranking = $this->ranking;
        $months = KpiPeriod::query()->orderBy('month')->get()->map(fn (KpiPeriod $option): string => $option->month->format('Y-m'));
        $position = $months->search($period->month->format('Y-m'));

        return view('livewire.reports.kpi-review', [
            'period' => $period,
            'olderMonth' => $position ? $months[$position - 1] : null,
            'newerMonth' => $position === false ? null : $months->get($position + 1),
            'byScore' => $this->isSortedByScore(),
            'sectors' => $this->isSortedByScore()
                ? collect(['' => $ranking])->reject->isEmpty()
                : $ranking->groupBy(fn (KpiPeriodResult $result): string => $result->user->sector?->name ?? __('kpi.export.no_sector')),
            'listQuery' => $this->listQuery(),
            'canExportAll' => Gate::allows('exportAll', KpiPeriod::class),
            'canClose' => Gate::allows('review', KpiPeriod::class) && ! $period->isClosed() && ! $period->month->isFuture(),
            'staffCount' => $ranking->count(),
            'specialScoresGiven' => $period->specialScores()->whereIn('user_id', $ranking->pluck('user_id'))->count(),
        ]);
    }
}
