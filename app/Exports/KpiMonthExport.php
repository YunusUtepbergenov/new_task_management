<?php

namespace App\Exports;

use App\Models\KpiPeriod;
use App\Models\KpiPeriodResult;
use App\Services\KpiCalculator;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * A KPI month as one Excel sheet, styled like the employees' tasks export (users/export): a
 * two-line title, a bold header, black borders and Cambria throughout. Each sector follows
 * under its own heading, its employees as the sector lists them (head first).
 */
abstract class KpiMonthExport implements FromArray, WithEvents, WithTitle
{
    private const HEADER_ROW = 2;

    private const FONT = 'Cambria';

    /** Background of the sector headings. */
    private const SECTOR_FILL = 'EBF1DE';

    /**
     * A number as these sheets show it: as Excel would, and a zero as a dash. The cells stay
     * numbers, so they can be summed.
     */
    protected const NUMBER_FORMAT = 'General;-General;"–"';

    /** Key of a row's marks among its cells, removed before the row is written. */
    protected const MARKS = 'marks';

    /**
     * What some rows of the sheet are: a sector heading, an employee heading their tasks, or a
     * task with its status, by sheet row.
     *
     * @var array<int, array{type?: 'sector'|'employee', status?: string}>
     */
    private array $rowMarks = [];

    /**
     * @param  ?int  $sectorId  the only sector to export, or null for every sector
     */
    public function __construct(
        protected KpiPeriod $period,
        protected ?int $sectorId = null,
    ) {
    }

    /**
     * The table's columns: heading => width.
     *
     * @return array<string, int>
     */
    abstract protected function columns(): array;

    /**
     * The rows of one sector's employees, in the sheet's order. A row may carry its marks under
     * the MARKS key.
     *
     * @param  Collection<int, KpiPeriodResult>  $results
     * @return list<array<int|string, mixed>>
     */
    abstract protected function sectorRows(Collection $results): array;

    abstract protected function heading(): string;

    /**
     * Number formats and alignment of the export's own columns, rows $from to $to.
     *
     * @param  array<int, array{type?: 'sector'|'employee', status?: string}>  $rowMarks
     */
    abstract protected function styleColumns(Worksheet $sheet, int $from, int $to, array $rowMarks): void;

    public function title(): string
    {
        return 'KPI '.$this->period->month->format('Y-m');
    }

    /**
     * @return list<list<mixed>>
     */
    public function array(): array
    {
        $state = $this->period->isClosed()
            ? __('kpi.export.closed', ['date' => $this->period->closed_at->format('d.m.Y')])
            : __('kpi.export.open', ['date' => now()->format('d.m.Y H:i')]);

        $rows = [
            [$this->heading()."\n(".$state.' · '.__('kpi.export.source').')'],
            array_keys($this->columns()),
        ];

        foreach ($this->resultsBySector() as $sectorName => $results) {
            $this->rowMarks[count($rows) + 1] = ['type' => 'sector'];
            $rows[] = [$sectorName];

            foreach ($this->sectorRows($results) as $row) {
                if (isset($row[self::MARKS])) {
                    $this->rowMarks[count($rows) + 1] = $row[self::MARKS];
                    unset($row[self::MARKS]);
                }

                $rows[] = array_values($row);
            }
        }

        return $rows;
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => fn (AfterSheet $event) => $this->style($event->sheet->getDelegate()),
        ];
    }

    /**
     * The month's results by sector, in the order of the sectors, each sector's employees as the
     * sector lists them: by role, the head first, then by name.
     *
     * @return Collection<string, Collection<int, KpiPeriodResult>>
     */
    private function resultsBySector(): Collection
    {
        return app(KpiCalculator::class)->results($this->period)
            ->when($this->sectorId !== null, fn (Collection $results) => $results->where('user.sector_id', $this->sectorId))
            ->sortBy([
                fn (KpiPeriodResult $a, KpiPeriodResult $b): int => ($a->user->sector_id ?? PHP_INT_MAX) <=> ($b->user->sector_id ?? PHP_INT_MAX),
                fn (KpiPeriodResult $a, KpiPeriodResult $b): int => $a->user->role_id <=> $b->user->role_id,
                fn (KpiPeriodResult $a, KpiPeriodResult $b): int => strcmp($a->user->name, $b->user->name),
            ])
            ->groupBy(fn (KpiPeriodResult $result): string => $result->user->sector?->name ?? __('kpi.export.no_sector'));
    }

    private function style(Worksheet $sheet): void
    {
        $widths = array_values($this->columns());
        $last = Coordinate::stringFromColumnIndex(count($widths));
        $lastRow = $sheet->getHighestRow();
        $header = self::HEADER_ROW;
        $black = ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '000000']];

        $sheet->getParent()->getDefaultStyle()->getFont()->setName(self::FONT)->setSize(11);

        $sheet->mergeCells("A1:{$last}1");
        $sheet->getStyle("A1:{$last}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 14],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['outline' => $black],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(44);

        $sheet->getStyle("A{$header}:{$last}{$header}")->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension($header)->setRowHeight(30);
        $sheet->getStyle("A{$header}:{$last}{$lastRow}")->applyFromArray(['borders' => ['allBorders' => $black]]);

        if ($lastRow > $header) {
            $sheet->getStyle('A'.($header + 1).":{$last}{$lastRow}")->getAlignment()
                ->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
            $sheet->getStyle('A'.($header + 1).":A{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        foreach ($this->rowMarks as $row => $marks) {
            if (($marks['type'] ?? null) === 'sector') {
                $sheet->mergeCells("A{$row}:{$last}{$row}");
                $sheet->getStyle("A{$row}:{$last}{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 12],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::SECTOR_FILL]],
                ]);
                $sheet->getRowDimension($row)->setRowHeight(22);
            }

            if (($marks['type'] ?? null) === 'employee') {
                $sheet->mergeCells("A{$row}:{$last}{$row}");
                $sheet->getStyle("A{$row}:{$last}{$row}")->applyFromArray([
                    'font' => ['bold' => true],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);
            }
        }

        foreach ($widths as $index => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth($width);
        }

        $this->styleColumns($sheet, $header + 1, $lastRow, $this->rowMarks);

        $sheet->freezePane('A'.($header + 1));
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTop([$header, $header]);
        $sheet->getPageMargins()->setLeft(0.4)->setRight(0.4)->setTop(0.5)->setBottom(0.5);
    }
}
