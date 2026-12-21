<?php

namespace App\Exports;

use App\Models\KpiPeriodResult;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The month's KPI table by sector: each research employee's done tasks, points, special
 * assignments, late tasks, penalty, score and bonus.
 */
class KpiResultsExport extends KpiMonthExport
{
    protected function heading(): string
    {
        return __('kpi.export.results_title', ['month' => $this->period->label()]);
    }

    protected function columns(): array
    {
        return [
            __('kpi.export.number') => 5,
            __('kpi.review.employee') => 42,
            __('kpi.review.tasks_done') => 13,
            __('kpi.review.points') => 11,
            __('kpi.review.special') => 16,
            __('kpi.export.late_tasks') => 13,
            __('kpi.review.penalty') => 11,
            __('kpi.review.score') => 11,
            __('kpi.export.bonus') => 11,
        ];
    }

    protected function sectorRows(Collection $results): array
    {
        return $results->values()->map(fn (KpiPeriodResult $result, int $index): array => [
            $index + 1,
            $result->user->name,
            $result->done_tasks,
            $result->points,
            $result->special_points,
            $result->late_tasks,
            $result->penalty ? -$result->penalty : 0,
            $result->score,
            $result->bonus_percent,
        ])->all();
    }

    protected function styleColumns(Worksheet $sheet, int $from, int $to, array $rowMarks): void
    {
        if ($to < $from) {
            return;
        }

        $sheet->getStyle("C{$from}:I{$to}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("C{$from}:I{$to}")->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT);
        $sheet->getStyle("H{$from}:I{$to}")->getFont()->setBold(true);
    }
}
