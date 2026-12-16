<?php

namespace Tests\Feature;

use App\Livewire\CreateTaskForm;
use App\Livewire\CreateTaskModal;
use App\Livewire\EditTaskModal;
use App\Models\Scores;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KpiTaskCategoriesTest extends TestCase
{
    use RefreshDatabase;

    /** Methodology category 1 "Подготовка информационно-аналитических материалов". */
    private const CATEGORY_ID = 1;

    /** Methodology category 2 "Организация встреч и/или переговоров ...". */
    private const OTHER_CATEGORY_ID = 2;

    /** Item 1.1 of the 2026 methodology, a subcategory of category 1. */
    private const ITEM_ID = 101;

    /** A seeded research category, which the methodology migration retires in production. */
    private const OLD_CATEGORY_ID = 1;

    /** A support-staff category, offered to the director but not to sector heads. */
    private const SUPPORT_CATEGORY_ID = 49;

    private function sectorHead(): User
    {
        return User::where('role_id', 2)->first();
    }

    private function retireOldCategory(): void
    {
        Scores::whereKey(self::OLD_CATEGORY_ID)->update(['is_active' => false]);
    }

    private function addSupportCategory(): void
    {
        DB::table('scores')->insert([
            'id' => self::SUPPORT_CATEGORY_ID,
            'name' => 'Подбор кадров',
            'min_score' => 0,
            'max_score' => 15,
        ]);
    }

    /**
     * Production stores the tasks the forms create without a description, but the migrations
     * declare the column NOT NULL.
     */
    private function allowTasksWithoutDescription(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->text('description')->nullable()->change();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createTask(User $head, array $attributes): Task
    {
        return Task::create($attributes + [
            'creator_id' => $head->id,
            'user_id' => $head->id,
            'sector_id' => $head->sector_id,
            'type_id' => 1,
            'priority_id' => 1,
            'name' => 'Записка',
            'description' => 'Описание',
            'deadline' => '2026-12-27',
            'status' => 'Выполняется',
            'overdue' => 0,
        ]);
    }

    public function test_task_form_offers_the_methodology_categories_without_their_items(): void
    {
        $this->seed();
        $this->addSupportCategory();
        $this->actingAs($this->sectorHead());

        Livewire::test(CreateTaskModal::class)
            ->assertSee('1. Подготовка информационно-аналитических материалов')
            ->assertSee('12. Выполнение особо важных поручений и сложных задач')
            ->assertDontSee('1.1. Подготовка докладной записки')
            ->assertDontSee('Подбор кадров');
    }

    public function test_task_form_offers_the_director_support_staff_categories_too(): void
    {
        $this->seed();
        $this->addSupportCategory();
        $this->actingAs(User::where('role_id', 1)->first());

        Livewire::test(CreateTaskModal::class)
            ->assertSee('1. Подготовка информационно-аналитических материалов')
            ->assertSee('Подбор кадров (Макс: 15)');
    }

    public function test_task_form_shows_uzbek_names_in_the_uzbek_interface(): void
    {
        $this->seed();
        $this->actingAs($this->sectorHead());
        app()->setLocale('uz');

        Livewire::test(CreateTaskModal::class)
            ->assertSee('1. Ахборот-таҳлилий маълумотлар тайёрлаш');
    }

    public function test_creating_a_task_saves_only_its_category(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $this->allowTasksWithoutDescription();
        $head = $this->sectorHead();
        $this->actingAs($head);

        Livewire::test(CreateTaskModal::class)
            ->set('name', 'Докладная записка о ценах')
            ->set('userIds', [$head->id])
            ->set('deadline', '2026-12-20')
            ->set('category', 'kpi-' . self::CATEGORY_ID)
            ->call('taskStore')
            ->assertHasNoErrors();

        $task = Task::where('name', 'Докладная записка о ценах')->sole();
        $this->assertSame(self::CATEGORY_ID, $task->kpi_category_id);
        $this->assertNull($task->score_id);
    }

    public function test_creating_a_support_staff_task_saves_its_category_as_before(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $this->allowTasksWithoutDescription();
        $this->addSupportCategory();
        $this->actingAs(User::where('role_id', 1)->first());

        Livewire::test(CreateTaskModal::class)
            ->set('name', 'Подбор бухгалтера')
            ->set('userIds', [User::where('role_id', 3)->first()->id])
            ->set('deadline', '2026-12-20')
            ->set('category', (string) self::SUPPORT_CATEGORY_ID)
            ->call('taskStore')
            ->assertHasNoErrors();

        $task = Task::where('name', 'Подбор бухгалтера')->sole();
        $this->assertSame(self::SUPPORT_CATEGORY_ID, $task->score_id);
        $this->assertNull($task->kpi_category_id);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function categoriesNotOffered(): array
    {
        return [
            'a methodology item' => [(string) self::ITEM_ID],
            'a retired category' => [(string) self::OLD_CATEGORY_ID],
            'a support-staff category' => [(string) self::SUPPORT_CATEGORY_ID],
            'an unknown methodology category' => ['kpi-99'],
        ];
    }

    #[DataProvider('categoriesNotOffered')]
    public function test_creating_a_task_rejects_a_category_the_form_does_not_offer(string $category): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $this->addSupportCategory();
        $head = $this->sectorHead();
        $this->actingAs($head);
        $this->retireOldCategory();

        Livewire::test(CreateTaskModal::class)
            ->set('name', 'Докладная записка о ценах')
            ->set('userIds', [$head->id])
            ->set('deadline', '2026-12-20')
            ->set('category', $category)
            ->call('taskStore')
            ->assertHasErrors(['category' => 'in']);

        $this->assertDatabaseMissing('tasks', ['name' => 'Докладная записка о ценах']);
    }

    public function test_creating_a_task_rejects_a_past_deadline(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);

        Livewire::test(CreateTaskModal::class)
            ->set('name', 'Докладная записка о ценах')
            ->set('userIds', [$head->id])
            ->set('deadline', '2026-12-14')
            ->set('category', 'kpi-' . self::CATEGORY_ID)
            ->call('taskStore')
            ->assertHasErrors(['deadline' => 'after_or_equal']);

        $this->assertDatabaseMissing('tasks', ['name' => 'Докладная записка о ценах']);
    }

    public function test_report_task_form_saves_only_its_category(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $this->allowTasksWithoutDescription();
        $head = $this->sectorHead();
        $this->actingAs($head);

        Livewire::test(CreateTaskForm::class)
            ->assertSee('1. Подготовка информационно-аналитических материалов')
            ->assertDontSee('1.1. Подготовка докладной записки')
            ->set('task_name', 'Докладная записка о ценах')
            ->set('task_employee', [User::where('role_id', 3)->first()->id])
            ->set('deadline', '2026-12-20')
            ->set('task_category', 'kpi-' . self::CATEGORY_ID)
            ->call('taskStore')
            ->assertHasNoErrors();

        $task = Task::where('name', 'Докладная записка о ценах')->sole();
        $this->assertSame(self::CATEGORY_ID, $task->kpi_category_id);
        $this->assertNull($task->score_id);
    }

    public function test_report_task_form_rejects_a_methodology_item(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);

        Livewire::test(CreateTaskForm::class)
            ->set('task_name', 'Докладная записка о ценах')
            ->set('task_employee', [$head->id])
            ->set('deadline', '2026-12-20')
            ->set('task_category', (string) self::ITEM_ID)
            ->call('taskStore')
            ->assertHasErrors(['task_category' => 'in']);

        $this->assertDatabaseMissing('tasks', ['name' => 'Докладная записка о ценах']);
    }

    public function test_report_task_form_rejects_a_past_deadline(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);

        Livewire::test(CreateTaskForm::class)
            ->set('task_name', 'Докладная записка о ценах')
            ->set('task_employee', [$head->id])
            ->set('deadline', '2026-12-14')
            ->set('task_category', 'kpi-' . self::CATEGORY_ID)
            ->call('taskStore')
            ->assertHasErrors(['deadline' => 'after_or_equal']);

        $this->assertDatabaseMissing('tasks', ['name' => 'Докладная записка о ценах']);
    }

    public function test_editing_a_task_keeps_the_retired_category_it_already_has(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);
        $this->retireOldCategory();
        $task = $this->createTask($head, ['score_id' => self::OLD_CATEGORY_ID]);

        Livewire::test(EditTaskModal::class)
            ->call('loadTask', $task->id)
            ->set('name', 'Записка, исправленная')
            ->call('taskUpdate')
            ->assertHasNoErrors();

        $task->refresh();
        $this->assertSame('Записка, исправленная', $task->name);
        $this->assertSame(self::OLD_CATEGORY_ID, $task->score_id);
    }

    public function test_editing_a_task_keeps_its_subcategory_while_the_category_stays(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);
        $task = $this->createTask($head, ['score_id' => self::ITEM_ID]);

        Livewire::test(EditTaskModal::class)
            ->call('loadTask', $task->id)
            ->assertSet('category', 'kpi-' . self::CATEGORY_ID)
            ->set('name', 'Записка, исправленная')
            ->call('taskUpdate')
            ->assertHasNoErrors();

        $task->refresh();
        $this->assertSame(self::ITEM_ID, $task->score_id);
        $this->assertSame(self::CATEGORY_ID, $task->kpi_category_id);
    }

    public function test_editing_a_task_into_another_category_clears_its_subcategory(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);
        $task = $this->createTask($head, ['score_id' => self::ITEM_ID]);

        Livewire::test(EditTaskModal::class)
            ->call('loadTask', $task->id)
            ->set('category', 'kpi-' . self::OTHER_CATEGORY_ID)
            ->call('taskUpdate')
            ->assertHasNoErrors();

        $task->refresh();
        $this->assertNull($task->score_id);
        $this->assertSame(self::OTHER_CATEGORY_ID, $task->kpi_category_id);
    }

    public function test_editing_a_scored_task_refuses_another_category(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);
        $task = $this->createTask($head, ['score_id' => self::ITEM_ID, 'status' => 'Выполнено', 'total' => 20]);

        Livewire::test(EditTaskModal::class)
            ->call('loadTask', $task->id)
            ->set('category', 'kpi-' . self::OTHER_CATEGORY_ID)
            ->call('taskUpdate')
            ->assertHasErrors('category');

        $task->refresh();
        $this->assertSame(self::ITEM_ID, $task->score_id);
        $this->assertSame(self::CATEGORY_ID, $task->kpi_category_id);
    }

    public function test_editing_a_task_rejects_switching_to_a_retired_category(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);
        $this->retireOldCategory();
        $task = $this->createTask($head, ['score_id' => self::ITEM_ID]);

        Livewire::test(EditTaskModal::class)
            ->call('loadTask', $task->id)
            ->set('category', (string) self::OLD_CATEGORY_ID)
            ->call('taskUpdate')
            ->assertHasErrors(['category' => 'in']);

        $this->assertSame(self::ITEM_ID, $task->fresh()->score_id);
    }

    public function test_task_endpoint_rejects_a_retired_category(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->retireOldCategory();

        $this->actingAs($head)
            ->post(route('task.store'), [
                'name' => 'Докладная записка о ценах',
                'deadline' => '2026-12-20',
                'score_id' => self::OLD_CATEGORY_ID,
                'users' => [$head->id],
                'creator_id' => $head->id,
            ])
            ->assertSessionHasErrors('score_id');

        $this->assertDatabaseMissing('tasks', ['name' => 'Докладная записка о ценах']);
    }

    public function test_task_endpoint_rejects_a_past_deadline(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();

        $this->actingAs($head)
            ->post(route('task.store'), [
                'name' => 'Докладная записка о ценах',
                'deadline' => '2026-12-14',
                'score_id' => self::ITEM_ID,
                'users' => [$head->id],
                'creator_id' => $head->id,
            ])
            ->assertSessionHasErrors('deadline');

        $this->assertDatabaseMissing('tasks', ['name' => 'Докладная записка о ценах']);
    }

    public function test_bulk_task_endpoint_rejects_a_retired_category(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->retireOldCategory();

        $this->actingAs($head)
            ->post(route('tasks.bulk_store'), [
                'tasks' => [[
                    'name' => 'Докладная записка о ценах',
                    'deadline' => '2026-12-20',
                    'workers' => [$head->id],
                    'task_score' => self::OLD_CATEGORY_ID,
                ]],
            ])
            ->assertSessionHasErrors('tasks.0.task_score');

        $this->assertDatabaseMissing('tasks', ['name' => 'Докладная записка о ценах']);
    }

    public function test_task_update_endpoint_rejects_switching_to_a_retired_category(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->retireOldCategory();
        $task = $this->createTask($head, ['score_id' => self::ITEM_ID]);

        $this->actingAs($head)
            ->put(route('task.update'), [
                'id' => $task->id,
                'name' => 'Записка',
                'user_ids' => [$head->id],
                'score_id' => self::OLD_CATEGORY_ID,
                'deadline' => '2026-12-27',
            ])
            ->assertSessionHasErrors('score_id');

        $this->assertSame(self::ITEM_ID, $task->fresh()->score_id);
    }
}
