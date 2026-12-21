<?php

namespace App\Exports;

use App\Models\KpiPenalty;
use App\Models\KpiPeriodResult;
use App\Models\KpiSpecialScore;
use App\Models\Task;
use App\Services\KpiCalculator;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The month's KPI by sector and employee, laid out like the employees' tasks export
 * (users/export): each employee's result on a row of its own, then the tasks the month counts,
 * the late tasks, the deputies' penalties on other tasks and the special assignments score, each
 * task's status coloured as there.
 */
class KpiTasksExport extends KpiMonthExport
{
    /**
     * Text and background colours of a task's status, as the employees' tasks export colours
     * them; a late task takes the "late" colours whatever its status.
     *
     * @var array<string, array{string, string}>
     */
    private const STATUS_COLORS = [
        'late' => ['CB6546', 'FFF3E0'],
        'Не прочитано' => ['26AF48', 'E2EAED'],
        'Выполняется' => ['4D8AF0', 'DBE8FC'],
        'Выполнено' => ['6C61F6', 'E2DFFD'],
        'Ждет подтверждения' => ['E63C3C', 'FDE2E7'],
    ];

    /** Colours of any other status, such as a task sent back for rework. */
    private const OTHER_STATUS_COLORS = ['E63C3C', 'FDE2E7'];

    protected function heading(): string
    {
        return __('kpi.export.tasks_title', ['month' => $this->period->label()]);
    }

    protected function columns(): array
    {
        return [
            __('kpi.export.number') => 5,
            __('kpi.review.task') => 70,
            __('kpi.review.status') => 22,
            __('kpi.review.deadline') => 13,
            __('kpi.export.category') => 50,
            __('kpi.review.task_score') => 10,
            __('kpi.review.penalty') => 9,
            __('kpi.export.note') => 28,
        ];
    }

    protected function sectorRows(Collection $results): array
    {
        $calculator = app(KpiCalculator::class);

        return $results->values()->flatMap(fn (KpiPeriodResult $result, int $index): array => [
            $this->employeeRow($result, $index + 1),
            ...$this->taskRows($calculator->breakdown($this->period, $result->user)),
        ])->all();
    }

    protected function styleColumns(Worksheet $sheet, int $from, int $to, array $rowMarks): void
    {
        if ($to < $from) {
            return;
        }

        $sheet->getStyle("C{$from}:D{$to}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("F{$from}:G{$to}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("E{$from}:F{$to}")->getFont()->setBold(true);
        $sheet->getStyle("G{$from}:G{$to}")->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT);

        foreach ($rowMarks as $row => $marks) {
            if (isset($marks['status'])) {
                [$text, $background] = self::STATUS_COLORS[$marks['status']] ?? self::OTHER_STATUS_COLORS;

                $sheet->getStyle("C{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => $text]],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $background]],
                    'borders' => ['outline' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '000000']]],
                ]);
            }

            if (($marks['type'] ?? null) === 'employee') {
                $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
        }
    }

    /**
     * The row that heads an employee's tasks, as in the employees' tasks export: the number and
     * name, then how the month's score adds up.
     *
     * @return array<int|string, mixed>
     */
    private function employeeRow(KpiPeriodResult $result, int $number): array
    {
        return [
            self::MARKS => ['type' => 'employee'],
            $number.'. '.$result->user->name.' ('.__('kpi.export.employee_total', [
                'points' => $this->number($result->points),
                'special' => $this->number($result->special_points),
                'penalty' => $this->number($result->penalty),
                'score' => $this->number($result->score),
                'bonus' => $this->number($result->bonus_percent),
            ]).')',
        ];
    }

    /**
     * @param  array{counted: EloquentCollection<int, Task>, late: EloquentCollection<int, Task>, penalties: EloquentCollection<int, KpiPenalty>, special: ?KpiSpecialScore}  $breakdown
     * @return list<array<int|string, mixed>>
     */
    private function taskRows(array $breakdown): array
    {
        $penaltiesByTask = $breakdown['penalties']->keyBy('task_id');
        $deputyPenalty = __('kpi.export.deputy_penalty');
        $rows = [];

        foreach ($breakdown['counted'] as $task) {
            $penalty = $penaltiesByTask->get($task->id);

            $rows[] = [
                self::MARKS => ['status' => $task->overdue ? 'late' : $task->status],
                $task->name,
                $task->overdue ? __('kpi.review.done_late') : $this->status($task->status),
                $this->day($task->extended_deadline ?? $task->deadline),
                $task->categoryName(),
                $this->score($task->total, $task->maxScore()),
                $penalty ? -$penalty->points : null,
                implode(' · ', array_filter([
                    $task->creator_id == $task->user_id ? __('kpi.review.own_task') : null,
                    $penalty ? $deputyPenalty : null,
                ])),
            ];
        }

        foreach ($breakdown['late'] as $task) {
            $rows[] = [
                self::MARKS => ['status' => 'late'],
                $task->name,
                __('kpi.export.late'),
                $this->day($task->extended_deadline ?? $task->deadline),
                $task->categoryName(),
                $this->score($task->total, $task->maxScore()),
                -config('kpi.late_penalty'),
                $this->status($task->status),
            ];
        }

        foreach ($breakdown['penalties']->whereNotIn('task_id', $breakdown['counted']->modelKeys()) as $penalty) {
            $rows[] = [
                $penalty->task?->name ?? __('kpi.review.deleted_task'),
                null,
                null,
                $penalty->task?->categoryName(),
                null,
                -$penalty->points,
                $deputyPenalty,
            ];
        }

        if ($breakdown['special']) {
            $rows[] = [
                __('kpi.review.special_title'),
                null,
                null,
                null,
                $this->score($breakdown['special']->points, config('kpi.special_score_max')),
                null,
                $breakdown['special']->givenBy?->short_name,
            ];
        }

        $number = 0;

        return array_map(function (array $row) use (&$number): array {
            $marks = $row[self::MARKS] ?? null;
            unset($row[self::MARKS]);

            return array_filter([self::MARKS => $marks], fn (?array $value): bool => $value !== null) + [++$number, ...$row];
        }, $rows);
    }

    /**
     * A score as the employees' tasks export shows it: "given/maximum".
     */
    private function score(mixed $total, ?int $maxScore): ?string
    {
        if ($total === null) {
            return null;
        }

        return $this->number((float) $total).($maxScore !== null ? '/'.$maxScore : '');
    }

    private function day(DateTimeInterface|string|null $date): ?string
    {
        return $date ? Carbon::parse($date)->format('d.m.Y') : null;
    }

    private function status(string $status): string
    {
        return match ($status) {
            'Не прочитано' => __('tasks.status_unread'),
            'Выполняется' => __('tasks.status_in_progress'),
            'Ждет подтверждения' => __('tasks.status_waiting'),
            'Выполнено' => __('tasks.status_completed'),
            'Дорабатывается' => __('tasks.status_revision'),
            default => $status,
        };
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
