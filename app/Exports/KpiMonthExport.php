<?php

namespace App\Exports;

use App\Models\KpiPeriod;
use App\Models\KpiPeriodResult;
use App\Services\KpiCalculator;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\DefaultValueBinder;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * A KPI month as one Excel sheet, styled like the employees' tasks export (users/export): a
 * two-line title, a bold header, black borders and Cambria throughout. Each sector follows
 * under its own heading, its employees as the sector lists them (head first); a file of one
 * sector has no such heading, its title names the sector.
 */
abstract class KpiMonthExport extends DefaultValueBinder implements FromArray, WithCustomValueBinder, WithEvents, WithTitle
{
    private const HEADER_ROW = 2;

    private const FONT = 'Cambria';

    private const FONT_SIZE = 16;

    private const SECTOR_FONT_SIZE = 18;

    private const TITLE_FONT_SIZE = 22;

    /** Height of a line of text, as a multiple of its font size. */
    private const LINE_HEIGHT = 1.3;

    /** Space above and below the text of every row, in points. */
    private const ROW_PADDING = 8;

    /** The tallest row Excel allows, in points. */
    private const MAX_ROW_HEIGHT = 409;

    /** Average width of a character in units of column width, at the table's font size. */
    private const CHARACTER_WIDTH = 0.94;

    private const BOLD_CHARACTER_WIDTH = 1.0;

    /** How much wider than other characters a capital letter is. */
    private const CAPITAL_EXTRA_WIDTH = 0.3;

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
     * The title's second line, in brackets: what the figures are as of and where they come from.
     */
    protected function subheading(): string
    {
        $state = $this->period->isClosed()
            ? __('kpi.export.closed', ['date' => $this->period->closed_at->format('d.m.Y')])
            : __('kpi.export.open', ['date' => now()->format('d.m.Y H:i')]);

        return $state.' · '.__('kpi.export.source');
    }

    /**
     * Number formats and alignment of the export's own columns, rows $from to $to.
     *
     * @param  array<int, array{type?: 'sector'|'employee', status?: string}>  $rowMarks
     */
    abstract protected function styleColumns(Worksheet $sheet, int $from, int $to, array $rowMarks): void;

    /**
     * Write text people typed, such as a task's name or a note, as it is: never as a formula.
     */
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value) && str_starts_with($value, '=')) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function title(): string
    {
        return 'KPI '.$this->period->month->format('Y-m');
    }

    /**
     * @return list<list<mixed>>
     */
    public function array(): array
    {
        $rows = [
            [$this->heading()."\n(".$this->subheading().')'],
            array_keys($this->columns()),
        ];

        foreach ($this->resultGroups() as $sectorName => $results) {
            if ($this->hasSectorHeadings()) {
                $this->rowMarks[count($rows) + 1] = ['type' => 'sector'];
                $rows[] = [$sectorName];
            }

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
     * Whether each group of results follows under its sector's name.
     */
    protected function hasSectorHeadings(): bool
    {
        return $this->sectorId === null;
    }

    /**
     * The month's results grouped by sector.
     *
     * @return Collection<string, Collection<int, KpiPeriodResult>>
     */
    protected function resultGroups(): Collection
    {
        return app(KpiCalculator::class)->resultsBySector($this->period)
            ->when($this->sectorId !== null, fn (Collection $results) => $results->where('user.sector_id', $this->sectorId))
            ->groupBy(fn (KpiPeriodResult $result): string => $result->user->sector?->name ?? __('kpi.export.no_sector'));
    }

    private function style(Worksheet $sheet): void
    {
        $widths = array_values($this->columns());
        $last = Coordinate::stringFromColumnIndex(count($widths));
        $lastRow = $sheet->getHighestRow();
        $header = self::HEADER_ROW;
        $black = ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '000000']];

        $sheet->getParent()->getDefaultStyle()->getFont()->setName(self::FONT)->setSize(self::FONT_SIZE);

        $sheet->mergeCells("A1:{$last}1");
        $sheet->getStyle("A1:{$last}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => self::TITLE_FONT_SIZE],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['outline' => $black],
        ]);

        $sheet->getStyle("A{$header}:{$last}{$header}")->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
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
                    'font' => ['bold' => true, 'size' => self::SECTOR_FONT_SIZE],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::SECTOR_FILL]],
                ]);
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
        $this->setRowHeights($sheet, $widths, $lastRow);

        $sheet->freezePane('A'.($header + 1));
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTop([$header, $header]);
        $sheet->getPageMargins()->setLeft(0.4)->setRight(0.4)->setTop(0.5)->setBottom(0.5);
    }

    /**
     * Make every row as tall as its text needs plus the padding: Excel has no padding above and
     * below a cell's text, and fits a row to its text only while the row has no height of its own.
     *
     * @param  list<int>  $widths
     */
    private function setRowHeights(Worksheet $sheet, array $widths, int $lastRow): void
    {
        for ($row = 1; $row <= $lastRow; $row++) {
            $merged = $row === 1 || isset($this->rowMarks[$row]['type']);
            $textHeight = 0;

            foreach ($merged ? [array_sum($widths)] : $widths as $index => $width) {
                $cell = [$index + 1, $row];
                $font = $sheet->getStyle($cell)->getFont();
                $characterWidth = ($font->getBold() ? self::BOLD_CHARACTER_WIDTH : self::CHARACTER_WIDTH)
                    * $font->getSize() / self::FONT_SIZE;
                $lines = $this->lineCount((string) $sheet->getCell($cell)->getValue(), $width / $characterWidth);

                $textHeight = max($textHeight, $lines * $font->getSize() * self::LINE_HEIGHT);
            }

            $sheet->getRowDimension($row)->setRowHeight(min($textHeight + 2 * self::ROW_PADDING, self::MAX_ROW_HEIGHT));
        }
    }

    /**
     * How many lines a text takes when wrapped by words to a number of characters per line.
     */
    private function lineCount(string $text, float $charactersPerLine): int
    {
        $lines = 0;

        foreach (explode("\n", $text) as $paragraph) {
            $lines++;
            $used = 0;

            foreach (preg_split('/\s+/u', trim($paragraph)) as $word) {
                $length = mb_strlen($word) + self::CAPITAL_EXTRA_WIDTH * preg_match_all('/\p{Lu}/u', $word);

                if ($used > 0 && $used + 1 + $length > $charactersPerLine) {
                    $lines++;
                    $used = 0;
                }

                $used += ($used > 0 ? 1 : 0) + $length;

                while ($used > $charactersPerLine) {
                    $lines++;
                    $used -= $charactersPerLine;
                }
            }
        }

        return $lines;
    }
}
