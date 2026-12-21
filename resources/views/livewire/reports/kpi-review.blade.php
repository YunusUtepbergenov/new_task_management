<div class="kp-review">
    @php
        $isOpen = ! $period->isClosed();
        $number = fn ($value): string => str_replace('-', '−', rtrim(rtrim(number_format((float) $value, 2, '.', ' '), '0'), '.'));
        $maxBonus = config('kpi.max_bonus_percent');
        $monthParameter = $period->month->format('Y-m');
        $columns = $canReview ? 10 : 9;
    @endphp

    <header class="kp-head">
        <div class="kp-head-text">
            <h3 class="kp-title">{{ __('kpi.review.title') }}</h3>
            @if (! $isOpen)
                <p class="kp-head-meta">{{ __('kpi.review.closed_hint', ['date' => $period->closed_at->format('d.m.Y'), 'name' => $period->closedBy?->short_name ?? '—']) }}</p>
            @elseif ($period->month->isFuture())
                <p class="kp-head-meta">{{ __('kpi.review.not_started', ['date' => $period->month->format('d.m.Y')]) }}</p>
            @endif
        </div>

        <div class="kp-head-actions">
            <div class="kp-stepper" role="group" aria-label="{{ __('kpi.review.month') }}">
                <button type="button" class="kp-step" aria-label="{{ __('kpi.review.previous_month') }}" title="{{ __('kpi.review.previous_month') }}" @if ($olderMonth) wire:click="$set('month', '{{ $olderMonth }}')" @else disabled @endif>
                    <i class="fa fa-angle-left"></i>
                </button>
                <span class="kp-stepper-label kp-stepper-label--month">
                    {{ $period->label() }}
                    <x-kpi.month-state :period="$period" />
                </span>
                <button type="button" class="kp-step" aria-label="{{ __('kpi.review.next_month') }}" title="{{ __('kpi.review.next_month') }}" @if ($newerMonth) wire:click="$set('month', '{{ $newerMonth }}')" @else disabled @endif>
                    <i class="fa fa-angle-right"></i>
                </button>
            </div>

            @if ($canExportAll)
                <a class="kp-btn" href="{{ route('kpi.export.results', $monthParameter) }}" download>
                    <i class="fa fa-download"></i> {{ __('kpi.review.export_results') }}
                </a>
                <a class="kp-btn" href="{{ route('kpi.export.tasks', $monthParameter) }}" download>
                    <i class="fa fa-download"></i> {{ __('kpi.review.export_tasks') }}
                </a>
            @else
                <a class="kp-btn" href="{{ route('kpi.export.tasks', $monthParameter) }}" download>
                    <i class="fa fa-download"></i> {{ __('kpi.review.export_sector_tasks') }}
                </a>
            @endif

            @if ($canClose)
                <div class="kp-pop" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.window="open = false">
                    <button type="button" class="kp-btn kp-btn--primary" x-on:click="open = ! open" x-bind:aria-expanded="open" aria-haspopup="dialog">
                        <i class="fa fa-lock"></i> {{ __('kpi.review.close') }}
                    </button>
                    <div class="kp-popover kp-popover--end" x-show="open" x-cloak x-transition.opacity.duration.150ms role="dialog" aria-labelledby="kp-close-title">
                        <p class="kp-popover-title" id="kp-close-title">{{ __('kpi.review.close_title', ['month' => $period->label()]) }}</p>
                        <p class="kp-popover-text">{{ __('kpi.review.close_text') }}</p>
                        <p class="kp-popover-text kp-popover-text--note">{{ __('kpi.review.close_special', ['given' => $specialScoresGiven, 'total' => $staffCount]) }}</p>
                        <div class="kp-popover-actions">
                            <button type="button" class="kp-btn" x-on:click="open = false">{{ __('kpi.review.cancel') }}</button>
                            <button type="button" class="kp-btn kp-btn--primary" wire:click="closeMonth" x-on:click="open = false">
                                <i class="fa fa-lock"></i> {{ __('kpi.review.close') }}
                            </button>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </header>

    @error('closing')
        <div class="kp-alert" role="alert"><i class="fa fa-exclamation-circle"></i> {{ $message }}</div>
    @enderror

    <section class="kp-card">

        <table class="kp-table kp-table--ranking">
            <thead>
                <tr>
                    <th scope="col" class="kp-col-rank">#</th>
                    <th scope="col">{{ __('kpi.review.employee') }}</th>
                    <th scope="col" class="kp-col-sector">{{ __('kpi.review.sector') }}</th>
                    <th scope="col" class="kp-num kp-col-done">{{ __('kpi.review.tasks_done') }}</th>
                    <th scope="col" class="kp-num kp-col-points">{{ __('kpi.review.points') }}</th>
                    <th scope="col" class="kp-num kp-col-special" title="{{ __('kpi.review.special_title') }}">{{ __('kpi.review.special') }}</th>
                    <th scope="col" class="kp-num kp-col-penalty">{{ __('kpi.review.penalty') }}</th>
                    <th scope="col" class="kp-num">{{ __('kpi.review.score') }}</th>
                    <th scope="col" class="kp-num">{{ __('kpi.review.bonus') }}</th>
                    @if ($canReview)
                        <th scope="col" class="kp-col-go"><span class="sr-only">{{ __('kpi.review.open_employee') }}</span></th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($results as $rank => $result)
                    <tr wire:key="kp-row-{{ $result->user_id }}">
                        <td class="kp-col-rank">{{ $rank + 1 }}</td>
                        <td class="kp-col-name">
                            @if ($canReview)
                                <a class="kp-row-link" href="{{ route('kpi.review.employee', ['user' => $result->user_id] + $listQuery) }}" wire:navigate>{{ $result->user->name }}</a>
                            @else
                                <span class="kp-row-name">{{ $result->user->name }}</span>
                            @endif
                        </td>
                        <td class="kp-col-sector"><span class="kp-clamp">{{ $result->user->sector?->name }}</span></td>
                        <td class="kp-num kp-col-done {{ $result->done_tasks ? '' : 'is-zero' }}">{{ $result->done_tasks }}</td>
                        <td class="kp-num kp-col-points {{ $result->points ? '' : 'is-zero' }}">{{ $number($result->points) }}</td>
                        <td class="kp-num kp-col-special {{ $result->special_points ? '' : 'is-zero' }}">{{ $result->special_points ? $number($result->special_points) : '—' }}</td>
                        <td class="kp-num kp-col-penalty {{ $result->penalty ? 'is-minus' : 'is-zero' }}">{{ $result->penalty ? '−'.$number($result->penalty) : '—' }}</td>
                        <td class="kp-num kp-col-score {{ $result->score < 0 ? 'is-minus' : '' }} {{ $result->score == 0 ? 'is-zero' : '' }}">{{ $number($result->score) }}</td>
                        <td class="kp-num kp-col-bonus {{ $result->bonus_percent >= $maxBonus ? 'is-full' : '' }} {{ $result->bonus_percent ? '' : 'is-zero' }}">{{ $number($result->bonus_percent) }}&nbsp;%</td>
                        @if ($canReview)
                            <td class="kp-col-go" aria-hidden="true"><i class="fa fa-angle-right"></i></td>
                        @endif
                    </tr>
                @empty
                    <tr class="kp-empty-row">
                        <td colspan="{{ $columns }}">{{ __('kpi.review.empty') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </section>
</div>
