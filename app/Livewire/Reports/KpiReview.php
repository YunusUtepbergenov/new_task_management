<?php

namespace App\Livewire\Reports;

use App\Models\KpiPeriod;
use App\Services\KpiCalculator;
use App\Traits\ReviewsKpiMonth;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * The month's KPI list: every research employee's result. The director and deputies open an
 * employee's page to go through their tasks and close the month; HR and the accountants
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

        $canReview = Gate::allows('review', KpiPeriod::class);

        return view('livewire.reports.kpi-review', [
            'period' => $period,
            'olderMonth' => $position ? $months[$position - 1] : null,
            'newerMonth' => $position === false ? null : $months->get($position + 1),
            'results' => $ranking,
            'listQuery' => $this->listQuery(),
            'canReview' => $canReview,
            'canExportAll' => Gate::allows('exportAll', KpiPeriod::class),
            'canClose' => $canReview && ! $period->isClosed() && ! $period->month->isFuture(),
            'staffCount' => $ranking->count(),
            'specialScoresGiven' => $period->specialScores()->whereIn('user_id', $ranking->pluck('user_id'))->count(),
        ]);
    }
}
