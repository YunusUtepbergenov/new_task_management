<?php

namespace Tests\Feature;

use App\Livewire\Reports\Kpi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Downloads of data about the whole organization (employees, late comers, attendance, days off,
 * top report writers, every sector's tasks and KPI) are for the director, deputies, HR and the
 * accountants only.
 */
class OrganizationExportsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The exports that work, with the parameters they need.
     *
     * @return array<string, array{string}>
     */
    public static function exports(): array
    {
        return [
            'employees' => ['/users/export'],
            'late comers' => ['/users/late/export'],
            'media by sector' => ['/sectors/export'],
            'attendance' => ['/export/attendance?start_date=2026-12-01&end_date=2026-12-31'],
            'days off worked' => ['/export/off-days'],
            'top report writers' => ['/reports/top-writers/export'],
            'sector report' => ['/reports/download/2026-12-01/2026-12-31'],
            'done tasks' => ['/reports/done/download/2026-12-01/2026-12-31'],
        ];
    }

    /**
     * Every export, including the weekly tasks one, which fails for lack of a date range but is
     * still refused to others before it runs.
     *
     * @return array<string, array{string}>
     */
    public static function everyExport(): array
    {
        return self::exports() + ['weekly tasks' => ['/reports/weekly-tasks']];
    }

    #[DataProvider('everyExport')]
    public function test_others_cannot_download_organization_data(string $url): void
    {
        $this->seed();

        foreach ([User::factory()->create(), User::factory()->head()->create(), User::factory()->mailer()->create()] as $user) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
    }

    #[DataProvider('exports')]
    public function test_the_director_deputies_hr_and_accountants_download_organization_data(string $url): void
    {
        $this->seed();
        Excel::fake();

        foreach ([User::factory()->director()->create(), User::factory()->deputy()->create(), User::factory()->create(['role_id' => 7]), User::factory()->create(['role_id' => 5])] as $user) {
            $this->actingAs($user)->get($url)->assertOk();
        }
    }

    public function test_the_old_kpi_table_offers_its_download_only_to_them(): void
    {
        $this->seed();

        $this->actingAs(User::factory()->head()->create());
        Livewire::withoutLazyLoading()->test(Kpi::class)
            ->assertDontSee(__('reports.export_excel'))
            ->call('export')
            ->assertForbidden();

        $this->actingAs(User::factory()->create(['role_id' => 5]));
        Livewire::withoutLazyLoading()->test(Kpi::class)->assertSee(__('reports.export_excel'));
    }
}
