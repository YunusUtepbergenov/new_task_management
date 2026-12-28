<?php

namespace App\Traits;

use App\Models\KpiPeriod;
use App\Models\KpiPeriodResult;
use App\Services\KpiCalculator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * The month a KPI review page shows and the employees it lists, sector by sector or by score, so
 * an employee's page steps through the same employees as the list.
 */
trait ReviewsKpiMonth
{
    /**
     * The month on screen, as Y-m: the month being scored now while empty or unknown.
     */
    #[Url(except: '')]
    public string $month = '';

    /**
     * How the employees are listed: "score" for one list with the highest score first, anything
     * else for sector by sector.
     */
    #[Url(except: '')]
    public string $sort = '';

    #[Computed]
    public function period(): KpiPeriod
    {
        $picked = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month)
            ? KpiPeriod::query()->where('month', $this->month.'-01')->first()
            : null;

        return $picked ?? app(KpiCalculator::class)->currentPeriod();
    }

    /**
     * Every employee's result for the month, in the order of the list.
     *
     * @return Collection<int, KpiPeriodResult>
     */
    #[Computed]
    public function ranking(): Collection
    {
        $calculator = app(KpiCalculator::class);

        return $this->isSortedByScore()
            ? $calculator->resultsByScore($this->period)
            : $calculator->resultsBySector($this->period);
    }

    protected function isSortedByScore(): bool
    {
        return $this->sort === 'score';
    }

    /**
     * Name the month on screen in the URL.
     */
    protected function settleMonth(): void
    {
        $this->month = $this->period->month->format('Y-m');
    }

    /**
     * The URL query that brings back this month and order.
     *
     * @return array{month: string, sort?: string}
     */
    protected function listQuery(): array
    {
        return ['month' => $this->month] + ($this->isSortedByScore() ? ['sort' => 'score'] : []);
    }
}
