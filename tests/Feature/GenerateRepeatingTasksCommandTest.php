<?php

namespace Tests\Feature;

use App\Models\Repeat;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GenerateRepeatingTasksCommandTest extends TestCase
{
    use RefreshDatabase;

    /** Methodology item 7.9 "Работа со СМИ (рассылка)", in category 7. */
    private const MAILING_ITEM = 129;

    /**
     * @param  array<string, mixed>  $category
     */
    private function createTemplate(array $category): Task
    {
        $assignee = User::where('role_id', 3)->first();

        return Task::create($category + [
            'creator_id' => $assignee->id,
            'user_id' => $assignee->id,
            'sector_id' => $assignee->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'name' => 'Рассылка исследований',
            'description' => 'Описание',
            'deadline' => '2025-05-30',
            'status' => 'Выполнено',
            'overdue' => 0,
        ]);
    }

    public function test_generated_task_takes_the_category_of_its_rule_over_the_template(): void
    {
        $this->travelTo('2026-12-21 01:00:00');
        $this->seed();
        $template = $this->createTemplate(['score_id' => 1, 'total' => 5]);
        $repeat = Repeat::create(['task_id' => $template->id, 'score_id' => self::MAILING_ITEM, 'repeat' => 'weekly', 'day' => 5, 'deadline' => '2025-05-30']);

        $this->artisan('tasks:generate-repeats')->assertSuccessful();

        $this->assertDatabaseHas('tasks', [
            'repeat_id' => $repeat->id,
            'deadline' => '2026-12-25',
            'score_id' => self::MAILING_ITEM,
            'kpi_category_id' => 7,
        ]);
    }

    public function test_generated_task_of_a_rule_given_only_a_category_leaves_the_subcategory_for_scoring(): void
    {
        $this->travelTo('2026-12-21 01:00:00');
        $this->seed();
        $template = $this->createTemplate(['kpi_category_id' => 7]);
        $repeat = Repeat::create(['task_id' => $template->id, 'repeat' => 'weekly', 'day' => 5, 'deadline' => '2025-05-30']);

        $this->artisan('tasks:generate-repeats')->assertSuccessful();

        $this->assertDatabaseHas('tasks', [
            'repeat_id' => $repeat->id,
            'deadline' => '2026-12-25',
            'score_id' => null,
            'kpi_category_id' => 7,
        ]);
    }
}
