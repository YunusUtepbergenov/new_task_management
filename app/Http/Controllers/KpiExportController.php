<?php

namespace App\Http\Controllers;

use App\Exports\KpiResultsExport;
use App\Exports\KpiTasksExport;
use App\Models\KpiPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Excel downloads of a KPI month, as of now while it is open or as it closed.
 */
class KpiExportController extends Controller
{
    /**
     * The month's KPI table, for the director, deputies, HR and the accountants: by sector, or,
     * with sort=score, as one list with the highest score first.
     */
    public function results(Request $request, string $month): BinaryFileResponse
    {
        Gate::authorize('exportAll', KpiPeriod::class);

        $byScore = $request->query('sort') === 'score';

        return Excel::download(
            new KpiResultsExport($this->period($month), $byScore),
            $byScore ? "KPI_{$month}_by_score.xlsx" : "KPI_{$month}.xlsx",
        );
    }

    /**
     * The month's employees with their tasks: every sector for those who download the KPI table,
     * the research staff's own sector for them.
     */
    public function tasks(string $month): BinaryFileResponse
    {
        Gate::authorize('view', KpiPeriod::class);

        $sectorId = Gate::allows('exportAll', KpiPeriod::class) ? null : Auth::user()->sector_id;

        return Excel::download(new KpiTasksExport($this->period($month), $sectorId), "KPI_tasks_{$month}.xlsx");
    }

    private function period(string $month): KpiPeriod
    {
        return KpiPeriod::query()->where('month', $month.'-01')->firstOrFail();
    }
}
