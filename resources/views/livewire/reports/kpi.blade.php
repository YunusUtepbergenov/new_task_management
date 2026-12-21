<div>
    <div wire:loading>
        <div class="loading">Loading&#8230;</div>
    </div>

    <div class="row mb-3">
        <div class="col-md-4">
            <label class="font-weight-bold">{{ __('reports.kpi_select_month') }}</label>
            <input type="month" class="form-control"
                   wire:model.live="selectedMonth"
                   min="2024-01"
                   max="{{ date('Y-m') }}">
        </div>
        <div class="col-md-4 align-self-end">
            @can('export-organization')
                <button wire:click="export" class="vm-btn-submit">
                    <i class="fa fa-download"></i> {{ __('reports.export_excel') }}
                </button>
            @endcan
        </div>
    </div>

    <div class="row">
        <div class="col-md-12">
            <div id="employeeTable1">
                <table class="table custom-table" id="mytable" style="overflow-y: auto; height: 110px;">
                    <thead id="employee_header">
                        <tr>
                            <th>#</th>
                            <th data-type="string">{{ __('reports.full_name') }}</th>
                            <th data-type="string">{{ __('reports.sector') }}</th>
                            <th data-type="number">{{ __('reports.kpi_norm') }}</th>
                            <th data-type="number">{{ __('reports.kpi_total') }}</th>
                        </tr>
                    </thead>
                    <tbody style="overflow: auto;" id="table1">
                        @php
                            $counter = 0;
                        @endphp
                        @foreach ($users as $key=>$employee)
                            @if (!$employee->isDirector() && !$employee->isDeputy())
                            <tr>
                                <td>{{ ++$counter }}</td>
                                <td>
                                    <h2 class="table-avatar">
                                        <a href="{{ route('user.report', [$employee->id, $startDate, $endDate]) }}">{{ $employee->name }}</a>
                                    </h2>
                                </td>
                                <td class="text-wrap">{{ $employee->sector->name }}</td>
                                <td style="text-align: center" class="score">
                                    {{ $employee->kpi_score }}
                                </td>
                                <td style="text-align: center" class="score">
                                    {{ $employee->ovr_kpi }}
                                </td>
                            </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
