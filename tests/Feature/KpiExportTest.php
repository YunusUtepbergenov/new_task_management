<?php

namespace Tests\Feature;

use App\Exports\KpiResultsExport;
use App\Exports\KpiTasksExport;
use App\Models\KpiPenalty;
use App\Models\KpiPeriod;
use App\Models\Task;
use App\Models\User;
use App\Services\KpiCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Excel downloads of a KPI month: the KPI table and every sector's tasks for the director,
 * deputies, HR and the accountants; their own sector's tasks for the research staff.
 */
class KpiExportTest extends TestCase
{
    use RefreshDatabase;

    private function deputy(): User
    {
        return User::where('role_id', 14)->first();
    }

    private function december(): KpiPeriod
    {
        return KpiPeriod::where('month', '2026-12-01')->firstOrFail();
    }

    private function hr(): User
    {
        return User::factory()->create(['role_id' => 7]);
    }

    private function accountant(): User
    {
        return User::factory()->create(['role_id' => 5]);
    }

    /**
     * A task of the employee due in December 2026, confirmed with 20 points under item 1.1
     * unless the attributes say otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function taskFor(User $user, array $attributes = []): Task
    {
        return Task::create($attributes + [
            'creator_id' => $this->deputy()->id,
            'user_id' => $user->id,
            'sector_id' => $user->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'score_id' => 101,
            'name' => 'Аналитическая записка о ценах на хлопок',
            'description' => 'Описание',
            'deadline' => '2026-12-15',
            'status' => 'Выполнено',
            'overdue' => 0,
            'total' => 20,
        ]);
    }

    /**
     * The cells of an export's rows below its title and header.
     *
     * @return list<list<mixed>>
     */
    private function body(KpiResultsExport|KpiTasksExport $export): array
    {
        return array_slice($export->array(), 2);
    }

    public function test_hr_and_accountants_download_the_kpi_table_of_every_sector(): void
    {
        $this->seed();
        $karimov = User::factory()->create(['name' => 'Каримов Азиз', 'sector_id' => 2]);
        $yusupova = User::factory()->create(['name' => 'Юсупова Нигора', 'sector_id' => 3]);
        $this->taskFor($karimov);
        (new KpiCalculator())->giveSpecialScore($this->december(), $karimov, 30, $this->deputy(), '=Доклад для Сената');
        Excel::fake();

        foreach ([$this->hr(), $this->accountant()] as $user) {
            $this->actingAs($user)->get(route('kpi.export.results', '2026-12'))->assertOk();
        }

        Excel::assertDownloaded('KPI_2026-12.xlsx', function (KpiResultsExport $export) use ($yusupova): bool {
            $rows = $this->body($export);
            $karimov = collect($rows)->first(fn (array $row): bool => ($row[1] ?? null) === 'Каримов Азиз');

            return str_starts_with($export->array()[0][0], __('kpi.export.results_title', ['month' => 'Декабрь 2026'])."\n(")
                && $karimov === [$karimov[0], 'Каримов Азиз', 1, 20.0, 30.0, 0, 0, 50.0, null, '=Доклад для Сената']
                && collect($rows)->contains(fn (array $row): bool => ($row[1] ?? null) === $yusupova->name);
        });
    }

    public function test_the_tables_put_each_sector_under_its_heading(): void
    {
        $this->seed();
        $sectorTwo = User::factory()->create(['name' => 'Каримов Азиз', 'sector_id' => 2]);
        $sectorThree = User::factory()->create(['name' => 'Юсупова Нигора', 'sector_id' => 3]);

        $rows = collect($this->body(new KpiResultsExport($this->december())));
        $headingOf = fn (User $user): int => $rows->search(fn (array $row): bool => $row === [$user->sector->name]);
        $rowOf = fn (User $user): int => $rows->search(fn (array $row): bool => ($row[1] ?? null) === $user->name);

        $this->assertLessThan($rowOf($sectorTwo), $headingOf($sectorTwo));
        $this->assertLessThan($headingOf($sectorThree), $rowOf($sectorTwo));
        $this->assertLessThan($rowOf($sectorThree), $headingOf($sectorThree));
    }

    public function test_the_kpi_table_by_score_is_one_list_with_the_highest_first(): void
    {
        $this->seed();
        $lower = User::factory()->create(['name' => 'Каримов Азиз', 'sector_id' => 2]);
        $higher = User::factory()->create(['name' => 'Юсупова Нигора', 'sector_id' => 3]);
        (new KpiCalculator())->giveSpecialScore($this->december(), $lower, 40, $this->deputy());
        (new KpiCalculator())->giveSpecialScore($this->december(), $higher, 50, $this->deputy());
        Excel::fake();

        $this->actingAs($this->deputy())->get(route('kpi.export.results', ['month' => '2026-12', 'sort' => 'score']))->assertOk();

        Excel::assertDownloaded('KPI_2026-12_by_score.xlsx', function (KpiResultsExport $export) use ($lower, $higher): bool {
            $rows = $this->body($export);

            return array_slice($rows[0], 0, 3) === [1, $higher->name, $higher->sector->name]
                && array_slice($rows[1], 0, 3) === [2, $lower->name, $lower->sector->name]
                && collect($rows)->every(fn (array $row): bool => count($row) === 11);
        });
    }

    public function test_the_tasks_file_lists_each_employee_score_and_tasks(): void
    {
        $this->seed();
        $employee = User::factory()->create(['name' => 'Каримов Азиз', 'sector_id' => 2]);
        $penalized = $this->taskFor($employee, ['name' => 'Доклад о внешней торговле']);
        KpiPenalty::factory()->create([
            'kpi_period_id' => $this->december()->id,
            'user_id' => $employee->id,
            'task_id' => $penalized->id,
            'created_by' => $this->deputy()->id,
        ]);
        $this->taskFor($employee, ['name' => 'Обзор цен на зерно', 'status' => 'Выполняется', 'overdue' => 1, 'total' => null]);
        (new KpiCalculator())->giveSpecialScore($this->december(), $employee, 30, $this->deputy(), 'Доклад для Сената');

        $category = '1.1. Подготовка докладной записки или информационно-аналитического материала';
        $rows = collect($this->body(new KpiTasksExport($this->december(), 2)));
        $start = $rows->search(fn (array $row): bool => str_ends_with((string) $row[0], 'Каримов Азиз ('.__('kpi.export.employee_score', ['score' => '30']).')'));
        $employeeRows = $rows->slice($start + 1, 3)->values()->all();

        $this->assertNotFalse($start);
        $this->assertSame([1, 'Доклад о внешней торговле', __('tasks.status_completed'), '15.12.2026', $category, '20/25', -10, null], $employeeRows[0]);
        $this->assertSame([2, 'Обзор цен на зерно', __('kpi.export.late'), '15.12.2026', $category, null, -10, null], $employeeRows[1]);
        $this->assertSame([3, __('kpi.review.special_title'), null, null, null, '30/50', null, 'Доклад для Сената'], $employeeRows[2]);
    }

    public function test_the_files_are_laid_out_with_a_title_header_and_sector_headings(): void
    {
        $this->seed();
        $employee = User::factory()->create(['name' => 'Каримов Азиз', 'sector_id' => 2]);
        $this->taskFor($employee);

        foreach ([new KpiResultsExport($this->december()), new KpiTasksExport($this->december())] as $export) {
            $path = tempnam(sys_get_temp_dir(), 'kpi').'.xlsx';
            file_put_contents($path, Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX));
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
            unlink($path);

            $last = $sheet->getHighestColumn();
            $sectorRow = 3;

            $this->assertSame('KPI 2026-12', $sheet->getTitle());
            $this->assertSame($export->array()[0][0], $sheet->getCell('A1')->getValue());
            $this->assertContains("A1:{$last}1", $sheet->getMergeCells());
            $this->assertSame(__('kpi.export.number'), $sheet->getCell('A2')->getValue());
            $this->assertTrue($sheet->getStyle('A2')->getFont()->getBold());
            $this->assertSame('Cambria', $sheet->getStyle('B4')->getFont()->getName());
            $this->assertEquals([22, 16, 18, 16], array_map(
                fn (string $cell): float => $sheet->getStyle($cell)->getFont()->getSize(),
                ['A1', 'A2', "A{$sectorRow}", 'B4'],
            ));
            $this->assertSame('000000', $sheet->getStyle('B4')->getBorders()->getBottom()->getColor()->getRGB());
            $this->assertSame($employee->sector->name, $sheet->getCell("A{$sectorRow}")->getValue());
            $this->assertContains("A{$sectorRow}:{$last}{$sectorRow}", $sheet->getMergeCells());
            $this->assertSame('EBF1DE', $sheet->getStyle("A{$sectorRow}")->getFill()->getStartColor()->getRGB());
            $this->assertSame('A3', $sheet->getFreezePane());
        }
    }

    public function test_a_sector_tasks_file_names_the_sector_in_its_title_only(): void
    {
        $this->seed();
        $employee = User::factory()->create(['name' => 'Каримов Азиз', 'sector_id' => 2]);
        $sector = $employee->sector->name;

        $rows = (new KpiTasksExport($this->december(), 2))->array();

        $this->assertSame(__('kpi.export.sector_tasks_title', ['year' => 2026, 'month' => 'декабрь', 'sector' => $sector])."\n(".__('kpi.export.source').')', $rows[0][0]);
        $this->assertStringStartsWith('1. ', $rows[2][0]);
        $this->assertNotContains([$sector], $rows);
    }

    public function test_the_tasks_file_colours_each_task_status_like_the_employees_tasks_export(): void
    {
        $this->seed();
        $employee = User::factory()->create(['name' => 'Каримов Азиз', 'sector_id' => 2]);
        $this->taskFor($employee, ['name' => 'Записка в срок']);
        $this->taskFor($employee, ['name' => 'Записка с опозданием', 'overdue' => 1]);

        $path = tempnam(sys_get_temp_dir(), 'kpi').'.xlsx';
        file_put_contents($path, Excel::raw(new KpiTasksExport($this->december(), 2), \Maatwebsite\Excel\Excel::XLSX));
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
        unlink($path);
        $rowOf = function (string $name) use ($sheet): int {
            foreach ($sheet->getRowIterator() as $row) {
                if ($sheet->getCell('B'.$row->getRowIndex())->getValue() === $name) {
                    return $row->getRowIndex();
                }
            }

            $this->fail("No row for {$name}.");
        };

        $this->assertSame(['6C61F6', 'E2DFFD'], [
            $sheet->getStyle('C'.$rowOf('Записка в срок'))->getFont()->getColor()->getRGB(),
            $sheet->getStyle('C'.$rowOf('Записка в срок'))->getFill()->getStartColor()->getRGB(),
        ]);
        $this->assertSame(['CB6546', 'FFF3E0'], [
            $sheet->getStyle('C'.$rowOf('Записка с опозданием'))->getFont()->getColor()->getRGB(),
            $sheet->getStyle('C'.$rowOf('Записка с опозданием'))->getFill()->getStartColor()->getRGB(),
        ]);
    }

    public function test_the_research_staff_download_only_their_sector_tasks(): void
    {
        $this->seed();
        $head = User::factory()->head()->create(['sector_id' => 2]);
        $colleague = User::factory()->create(['name' => 'Каримов Азиз', 'sector_id' => 2]);
        $other = User::factory()->create(['name' => 'Юсупова Нигора', 'sector_id' => 3]);
        $this->taskFor($colleague, ['name' => 'Записка сектора 2']);
        $this->taskFor($other, ['name' => 'Записка сектора 3']);
        Excel::fake();

        $this->actingAs($head)->get(route('kpi.export.tasks', '2026-12'))->assertOk();
        $this->actingAs($head)->get(route('kpi.export.results', '2026-12'))->assertForbidden();

        Excel::assertDownloaded('KPI_tasks_2026-12.xlsx', function (KpiTasksExport $export): bool {
            $cells = collect($this->body($export))->flatten()->filter(fn (mixed $cell): bool => is_string($cell));
            $mentions = fn (string $text): bool => $cells->contains(fn (string $cell): bool => str_contains($cell, $text));

            return $mentions('Каримов Азиз') && $mentions('Записка сектора 2')
                && ! $mentions('Юсупова Нигора') && ! $mentions('Записка сектора 3');
        });
    }

    public function test_the_managers_download_every_sector_tasks(): void
    {
        $this->seed();
        $this->taskFor(User::factory()->create(['sector_id' => 2]), ['name' => 'Записка сектора 2']);
        $this->taskFor(User::factory()->create(['sector_id' => 3]), ['name' => 'Записка сектора 3']);
        Excel::fake();

        $this->actingAs($this->deputy())->get(route('kpi.export.tasks', '2026-12'))->assertOk();

        Excel::assertDownloaded('KPI_tasks_2026-12.xlsx', fn (KpiTasksExport $export): bool => collect($this->body($export))->pluck(1)->contains('Записка сектора 2')
            && collect($this->body($export))->pluck(1)->contains('Записка сектора 3'));
    }

    public function test_others_download_nothing(): void
    {
        $this->seed();
        $mailer = User::factory()->mailer()->create();

        $this->actingAs($mailer)->get(route('kpi.export.results', '2026-12'))->assertForbidden();
        $this->actingAs($mailer)->get(route('kpi.export.tasks', '2026-12'))->assertForbidden();
    }

    public function test_an_unknown_month_is_not_found(): void
    {
        $this->seed();

        $this->actingAs($this->deputy())->get(route('kpi.export.results', '2030-01'))->assertNotFound();
    }
}
