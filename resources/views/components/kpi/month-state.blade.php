@props(['period'])

{{-- Whether the KPI month is still being scored or already closed, shown with the month's name. --}}
<span {{ $attributes->class(['kp-month-state', 'is-open' => ! $period->isClosed()]) }}>
    <span class="kp-month-state-dot" aria-hidden="true"></span>{{ $period->isClosed() ? __('kpi.review.status_closed') : __('kpi.review.status_open') }}
</span>
