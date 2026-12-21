<?php

namespace Tests\Feature;

use App\Livewire\CreateTaskForm;
use App\Livewire\CreateTaskModal;
use App\Livewire\EditTaskModal;
use App\Models\Scores;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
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

    /** Item 2.1 of the 2026 methodology, a subcategory of category 2. */
    private const OTHER_ITEM_ID = 111;

    /** The item of category 12, which a deputy scores once a month instead of on tasks. */
    private const MONTHLY_ITEM_ID = 147;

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

    public function test_task_form_offers_the_subcategories_grouped_under_their_categories(): void
    {
        $this->seed();
        $this->addSupportCategory();
        $this->actingAs($this->sectorHead());

        Livewire::test(CreateTaskModal::class)
            ->assertSeeHtml('<optgroup label="1. Подготовка информационно-аналитических материалов">')
            ->assertSeeHtml('<option value="101">1.1. Подготовка докладной записки или информационно-аналитического материала (Макс: 25)</option>')
            ->assertSeeHtml('<option value="114">3. Выездное изучение регионов или районов и организационные вопросы (Макс: 40)</option>')
            ->assertDontSeeHtml('<optgroup label="3.')
            ->assertDontSee('12. Выполнение особо важных поручений и сложных задач')
            ->assertDontSee('Подбор кадров');
    }

    public function test_task_form_lists_the_final_methodology_subcategories(): void
    {
        $this->seed();

        $items = (new TaskService())->scoresList();

        $this->assertSame(
            ['1.1' => 25, '1.2' => 25, '1.3' => 20, '1.4' => 10, '1.5' => 10, '1.6' => 10, '1.7' => 10],
            $items->where('kpi_category_id', 1)->pluck('max_score', 'code')->all(),
        );
        $this->assertSame(['8.1' => 15, '8.2' => 15, '8.3' => 10], $items->where('kpi_category_id', 8)->pluck('max_score', 'code')->all());
        $this->assertSame(20, $items->firstWhere('code', '7.9')->max_score);
        $this->assertNull($items->firstWhere('code', '12'));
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

    public function test_creating_a_task_saves_its_subcategory_and_category(): void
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
            ->set('category', (string) self::ITEM_ID)
            ->call('taskStore')
            ->assertHasNoErrors();

        $task = Task::where('name', 'Докладная записка о ценах')->sole();
        $this->assertSame(self::ITEM_ID, $task->score_id);
        $this->assertSame(self::CATEGORY_ID, $task->kpi_category_id);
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
            'a methodology category without a subcategory' => ['kpi-' . self::CATEGORY_ID],
            'the category 12 item' => [(string) self::MONTHLY_ITEM_ID],
            'an item the final methodology dropped' => ['102'],
            'a retired category' => [(string) self::OLD_CATEGORY_ID],
            'a support-staff category' => [(string) self::SUPPORT_CATEGORY_ID],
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
            ->set('category', (string) self::ITEM_ID)
            ->call('taskStore')
            ->assertHasErrors(['deadline' => 'after_or_equal']);

        $this->assertDatabaseMissing('tasks', ['name' => 'Докладная записка о ценах']);
    }

    public function test_report_task_form_saves_its_subcategory_and_category(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $this->allowTasksWithoutDescription();
        $head = $this->sectorHead();
        $this->actingAs($head);

        Livewire::test(CreateTaskForm::class)
            ->assertSeeHtml('<optgroup label="1. Подготовка информационно-аналитических материалов">')
            ->assertSee('1.1. Подготовка докладной записки или информационно-аналитического материала')
            ->set('task_name', 'Докладная записка о ценах')
            ->set('task_employee', [User::where('role_id', 3)->first()->id])
            ->set('deadline', '2026-12-20')
            ->set('task_category', (string) self::ITEM_ID)
            ->call('taskStore')
            ->assertHasNoErrors();

        $task = Task::where('name', 'Докладная записка о ценах')->sole();
        $this->assertSame(self::ITEM_ID, $task->score_id);
        $this->assertSame(self::CATEGORY_ID, $task->kpi_category_id);
    }

    public function test_report_task_form_rejects_the_category_12_item(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);

        Livewire::test(CreateTaskForm::class)
            ->set('task_name', 'Докладная записка о ценах')
            ->set('task_employee', [$head->id])
            ->set('deadline', '2026-12-20')
            ->set('task_category', (string) self::MONTHLY_ITEM_ID)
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
            ->set('task_category', (string) self::ITEM_ID)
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
            ->assertSet('category', (string) self::ITEM_ID)
            ->set('name', 'Записка, исправленная')
            ->call('taskUpdate')
            ->assertHasNoErrors();

        $task->refresh();
        $this->assertSame(self::ITEM_ID, $task->score_id);
        $this->assertSame(self::CATEGORY_ID, $task->kpi_category_id);
    }

    public function test_editing_a_task_into_another_subcategory_moves_its_category(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);
        $task = $this->createTask($head, ['score_id' => self::ITEM_ID]);

        Livewire::test(EditTaskModal::class)
            ->call('loadTask', $task->id)
            ->set('category', (string) self::OTHER_ITEM_ID)
            ->call('taskUpdate')
            ->assertHasNoErrors();

        $task->refresh();
        $this->assertSame(self::OTHER_ITEM_ID, $task->score_id);
        $this->assertSame(self::OTHER_CATEGORY_ID, $task->kpi_category_id);
    }

    public function test_editing_a_task_created_under_a_category_alone_keeps_it(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed();
        $head = $this->sectorHead();
        $this->actingAs($head);
        $task = $this->createTask($head, ['kpi_category_id' => self::CATEGORY_ID]);

        Livewire::test(EditTaskModal::class)
            ->call('loadTask', $task->id)
            ->assertSet('category', 'kpi-' . self::CATEGORY_ID)
            ->set('name', 'Записка, исправленная')
            ->call('taskUpdate')
            ->assertHasNoErrors();

        $task->refresh();
        $this->assertSame('Записка, исправленная', $task->name);
        $this->assertNull($task->score_id);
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
