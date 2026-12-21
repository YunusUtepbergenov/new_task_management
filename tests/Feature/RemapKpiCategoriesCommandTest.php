<?php

namespace Tests\Feature;

use App\Models\Repeat;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RemapKpiCategoriesCommandTest extends TestCase
{
    use RefreshDatabase;

    /** Seeded research category "1. Подготовка докладной записки", maximum 40. */
    private const REPORT_CATEGORY = 1;

    /** Methodology item 1.1, maximum 25. */
    private const REPORT_ITEM = 101;

    /** Methodology item 11 "Другие виды заданий", maximum 20. */
    private const OTHER_ITEM = 146;

    /** Methodology item 7.9 "Работа со СМИ (рассылка)", maximum 10. */
    private const MAILING_ITEM = 129;

    private function deputy(): User
    {
        return User::where('role_id', 14)->first();
    }

    private function addOldCategory(int $id, int $maxScore): void
    {
        DB::table('scores')->insert([
            'id' => $id,
            'name' => "{$id}. Старая категория",
            'min_score' => 0,
            'max_score' => $maxScore,
            'is_active' => false,
        ]);
    }

    private function createTask(int $scoreId, string $deadline, ?float $total = null, ?string $groupId = null): Task
    {
        $assignee = User::where('role_id', 3)->first();

        return Task::create([
            'creator_id' => $assignee->id,
            'user_id' => $assignee->id,
            'sector_id' => $assignee->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'score_id' => $scoreId,
            'name' => 'Задача',
            'description' => 'Описание',
            'deadline' => $deadline,
            'status' => $total === null ? 'Выполняется' : 'Выполнено',
            'overdue' => 0,
            'total' => $total,
            'group_id' => $groupId,
        ]);
    }

    public function test_moves_a_task_due_from_the_start_date_to_its_item_and_rescales_the_score(): void
    {
        $this->seed();
        $deputy = $this->deputy();
        $task = $this->createTask(self::REPORT_CATEGORY, '2026-12-01', 20);

        $this->artisan('kpi:remap-categories', ['--by' => $deputy->id])->assertSuccessful();

        $task->refresh();
        $this->assertSame(self::REPORT_ITEM, $task->score_id);
        $this->assertSame(1, $task->kpi_category_id);
        $this->assertSame(12.5, (float) $task->total);
        $this->assertDatabaseHas('task_logs', [
            'task_id' => $task->id,
            'user_id' => $deputy->id,
            'action' => 'kpi_remapped',
            'description' => 'Категория переведена на методику KPI 2026: 1 → 1.1, балл 20 → 12.5',
        ]);
    }

    public function test_leaves_a_task_due_before_the_start_date_on_its_category(): void
    {
        $this->seed();
        $task = $this->createTask(self::REPORT_CATEGORY, '2026-11-30', 20);

        $this->artisan('kpi:remap-categories', ['--by' => $this->deputy()->id])->assertSuccessful();

        $task->refresh();
        $this->assertSame(self::REPORT_CATEGORY, $task->score_id);
        $this->assertSame(20.0, (float) $task->total);
        $this->assertDatabaseMissing('task_logs', ['task_id' => $task->id, 'action' => 'kpi_remapped']);
    }

    /**
     * @return array<string, array{float, float}>
     */
    public static function scoresOnUncappedCategory(): array
    {
        return [
            'within the item maximum' => [15, 15],
            'above the item maximum' => [30, 20],
        ];
    }

    #[DataProvider('scoresOnUncappedCategory')]
    public function test_keeps_a_score_from_an_uncapped_category_up_to_the_item_maximum(float $given, float $expected): void
    {
        $this->seed();
        $this->addOldCategory(48, 1000);
        $task = $this->createTask(48, '2026-12-10', $given);

        $this->artisan('kpi:remap-categories', ['--by' => $this->deputy()->id])->assertSuccessful();

        $task->refresh();
        $this->assertSame(self::OTHER_ITEM, $task->score_id);
        $this->assertSame($expected, (float) $task->total);
    }

    public function test_scales_a_shared_group_score_from_an_uncapped_category_down_to_the_item_maximum(): void
    {
        $this->seed();
        $this->addOldCategory(48, 1000);
        $groupId = (string) Str::uuid();
        $larger = $this->createTask(48, '2026-12-10', 18, $groupId);
        $smaller = $this->createTask(48, '2026-12-10', 12, $groupId);

        $this->artisan('kpi:remap-categories', ['--by' => $this->deputy()->id])->assertSuccessful();

        $this->assertSame(12.0, (float) $larger->fresh()->total);
        $this->assertSame(8.0, (float) $smaller->fresh()->total);
    }

    public function test_leaves_an_important_task_without_a_chosen_item_and_names_it(): void
    {
        $this->seed();
        $this->addOldCategory(47, 1000);
        $task = $this->createTask(47, '2026-12-10', 300);

        $this->artisan('kpi:remap-categories', ['--by' => $this->deputy()->id])
            ->expectsOutputToContain('#'.$task->id.' (Задача)')
            ->assertSuccessful();

        $this->assertSame(47, $task->refresh()->score_id);
        $this->assertSame(300.0, (float) $task->total);
    }

    public function test_moves_a_task_given_an_item_by_hand_from_the_item_it_has_once(): void
    {
        $this->seed();
        $indexItem = DB::table('scores')->where('code', '1.5')->value('id');
        $task = $this->createTask(self::REPORT_ITEM, '2026-12-10', 20);
        $task->forceFill(['id' => 22158])->save();

        $this->artisan('kpi:remap-categories', ['--by' => $this->deputy()->id])->assertSuccessful();
        $this->artisan('kpi:remap-categories', ['--by' => $this->deputy()->id])->assertSuccessful();

        $task = Task::findOrFail(22158);
        $this->assertSame($indexItem, $task->score_id);
        $this->assertSame(8.0, (float) $task->total);
        $this->assertSame(1, TaskLog::where('task_id', 22158)->where('action', 'kpi_remapped')->count());
    }

    public function test_moves_a_repeat_rule_given_an_item_by_hand_from_the_item_it_has(): void
    {
        $this->seed();
        $indexItem = DB::table('scores')->where('code', '1.5')->value('id');
        $template = $this->createTask(self::REPORT_CATEGORY, '2025-05-30', 30);
        $repeat = Repeat::create(['task_id' => $template->id, 'score_id' => self::REPORT_ITEM, 'repeat' => 'monthly', 'day' => 10, 'deadline' => '2025-05-30']);
        $repeat->forceFill(['id' => 230])->save();

        $this->artisan('kpi:remap-categories', ['--by' => $this->deputy()->id])->assertSuccessful();

        $this->assertSame($indexItem, Repeat::findOrFail(230)->score_id);
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->seed();
        $task = $this->createTask(self::REPORT_CATEGORY, '2026-12-10', 20);

        $this->artisan('kpi:remap-categories', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: nothing was saved.')
            ->assertSuccessful();

        $task->refresh();
        $this->assertSame(self::REPORT_CATEGORY, $task->score_id);
        $this->assertSame(20.0, (float) $task->total);
        $this->assertDatabaseMissing('task_logs', ['action' => 'kpi_remapped']);
    }

    public function test_running_again_does_not_rescale_twice(): void
    {
        $this->seed();
        $deputy = $this->deputy();
        $task = $this->createTask(self::REPORT_CATEGORY, '2026-12-10', 20);
        $this->artisan('kpi:remap-categories', ['--by' => $deputy->id])->assertSuccessful();

        $this->artisan('kpi:remap-categories', ['--by' => $deputy->id])->assertSuccessful();

        $this->assertSame(12.5, (float) $task->fresh()->total);
        $this->assertSame(1, TaskLog::where('task_id', $task->id)->where('action', 'kpi_remapped')->count());
    }

    public function test_refuses_to_save_without_the_author(): void
    {
        $this->seed();
        $task = $this->createTask(self::REPORT_CATEGORY, '2026-12-10', 20);

        $this->artisan('kpi:remap-categories')
            ->expectsOutputToContain('--by=<user id>')
            ->assertFailed();

        $this->assertSame(self::REPORT_CATEGORY, $task->fresh()->score_id);
    }

    public function test_makes_a_weekly_mailing_rule_monthly_on_its_item_and_keeps_the_template_as_scored(): void
    {
        $this->seed();
        $this->addOldCategory(30, 5);
        $template = $this->createTask(30, '2025-05-30', 5);
        $repeat = Repeat::create(['task_id' => $template->id, 'repeat' => 'weekly', 'day' => 5, 'deadline' => '2025-05-30']);

        $this->artisan('kpi:remap-categories', ['--by' => $this->deputy()->id])->assertSuccessful();

        $repeat->refresh();
        $this->assertSame(self::MAILING_ITEM, $repeat->score_id);
        $this->assertSame('monthly', $repeat->repeat);
        $this->assertSame(20, $repeat->day);
        $template->refresh();
        $this->assertSame(30, $template->score_id);
        $this->assertSame(5.0, (float) $template->total);
    }

    public function test_keeps_the_schedule_of_a_weekly_rule_on_another_category(): void
    {
        $this->seed();
        $template = $this->createTask(self::REPORT_CATEGORY, '2025-05-30', 30);
        $repeat = Repeat::create(['task_id' => $template->id, 'repeat' => 'weekly', 'day' => 5, 'deadline' => '2025-05-30']);

        $this->artisan('kpi:remap-categories', ['--by' => $this->deputy()->id])->assertSuccessful();

        $repeat->refresh();
        $this->assertSame(self::REPORT_ITEM, $repeat->score_id);
        $this->assertSame('weekly', $repeat->repeat);
        $this->assertSame(5, $repeat->day);
    }
}
