<?php

namespace Tests\Feature;

use App\Livewire\CreateTaskForm;
use App\Livewire\CreateTaskModal;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A task's creator is whoever creates it, a sector head included: no deputy is put in their place.
 * A head scores the tasks they gave themselves, and deputies review every task when the KPI month
 * closes.
 */
class SectorHeadOwnTasksTest extends TestCase
{
    use RefreshDatabase;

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

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-21 10:00:00');
        $this->seed();
        $this->allowTasksWithoutDescription();
    }

    public function test_a_head_who_gives_himself_a_task_is_its_creator_and_scores_it(): void
    {
        $head = User::factory()->head()->create(['sector_id' => 3]);
        $this->actingAs($head);

        Livewire::test(CreateTaskForm::class)
            ->set('task_name', 'Свод материалов по сектору')
            ->set('task_employee', [$head->id])
            ->set('deadline', '2026-12-24')
            ->set('task_category', '101')
            ->call('taskStore')
            ->assertHasNoErrors();

        $task = Task::where('name', 'Свод материалов по сектору')->sole();
        $this->assertSame($head->id, $task->creator_id);
        $this->assertTrue(Gate::forUser($head)->allows('evaluate', $task));
    }

    public function test_the_director_who_gives_a_head_a_task_stays_its_creator(): void
    {
        $director = User::factory()->director()->create();
        $head = User::factory()->head()->create(['sector_id' => 3]);
        $this->actingAs($director);

        Livewire::test(CreateTaskForm::class)
            ->set('task_name', 'Доклад для директора')
            ->set('task_employee', [$head->id])
            ->set('deadline', '2026-12-24')
            ->set('task_category', '101')
            ->call('taskStore')
            ->assertHasNoErrors();

        $this->assertSame($director->id, Task::where('name', 'Доклад для директора')->sole()->creator_id);
    }

    public function test_a_group_task_led_by_a_head_keeps_its_real_creator(): void
    {
        $head = User::factory()->head()->create(['sector_id' => 3]);
        $researcher = User::factory()->create(['sector_id' => 3]);
        $this->actingAs($head);

        Livewire::test(CreateTaskModal::class)
            ->set('name', 'Совместный обзор цен')
            ->set('userIds', [$head->id, $researcher->id])
            ->set('deadline', '2026-12-24')
            ->set('category', '101')
            ->call('taskStore')
            ->assertHasNoErrors();

        $this->assertSame([$head->id], Task::where('name', 'Совместный обзор цен')->pluck('creator_id')->unique()->values()->all());
    }
}
