<?php

namespace App\Exports;

use App\Models\KpiPeriod;
use App\Models\KpiPeriodResult;
use App\Services\KpiCalculator;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The month's KPI table by sector: each research employee's done tasks, points, special
 * assignments, late tasks, penalty, score and bonus, and what the special assignments score was
 * given for. Or, by score, one list with the highest score first and a column for the sector.
 */
class KpiResultsExport extends KpiMonthExport
{
    /**
     * The notes of the month's special assignments scores, by employee.
     *
     * @var ?Collection<int, ?string>
     */
    private ?Collection $notes = null;

    public function __construct(KpiPeriod $period, private readonly bool $byScore = false)
    {
        parent::__construct($period);
    }

    protected function hasSectorHeadings(): bool
    {
        return ! $this->byScore;
    }

    protected function resultGroups(): Collection
    {
        return $this->byScore
            ? new Collection([app(KpiCalculator::class)->resultsByScore($this->period)])
            : parent::resultGroups();
    }

    protected function heading(): string
    {
        return __($this->byScore ? 'kpi.export.results_by_score_title' : 'kpi.export.results_title', ['month' => $this->period->label()]);
    }

    protected function columns(): array
    {
        return [
            __('kpi.export.number') => 5,
            __('kpi.review.employee') => 28,
            ...($this->byScore ? [__('kpi.export.sector') => 36] : []),
            __('kpi.review.tasks_done') => 13,
            __('kpi.review.points') => 11,
            __('kpi.review.special') => 16,
            __('kpi.export.late_tasks') => 13,
            __('kpi.review.penalty') => 11,
            __('kpi.review.score') => 11,
            __('kpi.export.bonus') => 11,
            __('kpi.review.special_note') => 40,
        ];
    }

    protected function sectorRows(Collection $results): array
    {
        $this->notes ??= $this->period->specialScores()->pluck('note', 'user_id');

        return $results->values()->map(fn (KpiPeriodResult $result, int $index): array => [
            $index + 1,
            $result->user->name,
            ...($this->byScore ? [$result->user->sector?->name ?? __('kpi.export.no_sector')] : []),
            $result->done_tasks,
            $result->points,
            $result->special_points,
            $result->late_tasks,
            $result->penalty ? -$result->penalty : 0,
            $result->score,
            config('kpi.show_bonus') ? $result->bonus_percent : null,
            $this->notes->get($result->user_id),
        ])->all();
    }

    protected function styleColumns(Worksheet $sheet, int $from, int $to, array $rowMarks): void
    {
        if ($to < $from) {
            return;
        }

        // The figures run from the done tasks to the bonus, the score and the bonus last.
        $firstFigure = $this->byScore ? 4 : 3;
        [$first, $score, $bonus] = array_map(Coordinate::stringFromColumnIndex(...), [$firstFigure, $firstFigure + 5, $firstFigure + 6]);

        $sheet->getStyle("{$first}{$from}:{$bonus}{$to}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("{$first}{$from}:{$bonus}{$to}")->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT);
        $sheet->getStyle("{$score}{$from}:{$bonus}{$to}")->getFont()->setBold(true);
    }
}
