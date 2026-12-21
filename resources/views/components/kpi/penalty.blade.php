@props(['penalty', 'open'])

{{-- A deputy's penalty on a task, on one line: its points, who gave it and when on hover, and a cross that takes it back while the month is open. --}}
<span class="kp-chip kp-chip--danger" title="{{ __('kpi.review.given_by', ['name' => $penalty->createdBy?->short_name ?? '—', 'date' => $penalty->created_at->locale(app()->getLocale())->isoFormat('D MMM')]) }}">
    −{{ $penalty->points }}
    @if ($open)
        <button type="button" class="kp-chip-x" wire:click="withdrawPenalty({{ $penalty->id }})" title="{{ __('kpi.review.withdraw_title') }}" aria-label="{{ __('kpi.review.withdraw_title') }}">
            <i class="fa fa-times" aria-hidden="true"></i>
        </button>
    @endif
</span>
