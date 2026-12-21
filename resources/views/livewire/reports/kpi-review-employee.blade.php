<div class="kp-review"
     x-data="{
         step(event) {
             if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || event.target.closest('input, textarea, select, [contenteditable]') || document.body.classList.contains('modal-open')) {
                 return;
             }

             const link = { ArrowLeft: this.$refs.previous, ArrowRight: this.$refs.next }[event.key];

             if (link) {
                 event.preventDefault();
                 link.click();
             }
         },
     }"
     x-on:keydown.window="step($event)">
    @php
        $isOpen = ! $period->isClosed();
        $number = fn ($value): string => str_replace('-', '−', rtrim(rtrim(number_format((float) $value, 2, '.', ' '), '0'), '.'));
        $plain = fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
        $day = fn ($value): string => $value ? \Illuminate\Support\Carbon::parse($value)->locale(app()->getLocale())->isoFormat('D MMM') : '—';
        $statuses = [
            'Не прочитано' => __('tasks.status_unread'),
            'Выполняется' => __('tasks.status_in_progress'),
            'Ждет подтверждения' => __('tasks.status_waiting'),
            'Выполнено' => __('tasks.status_completed'),
            'Дорабатывается' => __('tasks.status_revision'),
        ];
        $latePenalty = config('kpi.late_penalty');
        $deputyPenalty = config('kpi.deputy_penalty');
        $user = $result->user;
        $penaltiesByTask = $breakdown['penalties']->keyBy('task_id');
        $otherPenalties = $breakdown['penalties']->whereNotIn('task_id', $breakdown['counted']->modelKeys());
        $pageOf = fn ($neighbour): string => route('kpi.review.employee', ['user' => $neighbour->user_id] + $listQuery);
        $deletable = $isOpen && $canDelete;
        $special = $breakdown['special'];
        $specialMax = config('kpi.special_score_max');
    @endphp

    <nav class="kp-topbar" aria-label="{{ __('kpi.review.employees') }}">
        <a class="kp-back" href="{{ route('kpi.review', $listQuery) }}" wire:navigate>
            <span class="kp-back-icon"><i class="fa fa-arrow-left"></i></span>
            <span class="kp-back-text">
                <span class="kp-back-title">{{ __('kpi.review.title') }}</span>
                <span class="kp-back-month">{{ $period->label() }} <x-kpi.month-state :period="$period" /></span>
            </span>
        </a>

        <div class="kp-stepper kp-stepper--pager" role="group" aria-label="{{ __('kpi.review.employees') }}">
            @if ($previous)
                <a class="kp-step" href="{{ $pageOf($previous) }}" wire:navigate.hover x-ref="previous" title="{{ __('kpi.review.previous_employee') }}: {{ $previous->user->name }} (←)" aria-label="{{ __('kpi.review.previous_employee') }}: {{ $previous->user->name }}">
                    <i class="fa fa-angle-left"></i>
                </a>
            @else
                <span class="kp-step is-disabled" aria-hidden="true"><i class="fa fa-angle-left"></i></span>
            @endif
            <span class="kp-stepper-label">
                {{ __('kpi.review.position', ['position' => $position, 'total' => $total]) }}
            </span>
            @if ($next)
                <a class="kp-step" href="{{ $pageOf($next) }}" wire:navigate.hover x-ref="next" title="{{ __('kpi.review.next_employee') }}: {{ $next->user->name }} (→)" aria-label="{{ __('kpi.review.next_employee') }}: {{ $next->user->name }}">
                    <i class="fa fa-angle-right"></i>
                </a>
            @else
                <span class="kp-step is-disabled" aria-hidden="true"><i class="fa fa-angle-right"></i></span>
            @endif
        </div>
    </nav>

    <header class="kp-person">
        <div class="kp-person-text">
            <h3 class="kp-person-name">{{ $user->name }}</h3>
            <p class="kp-person-sector">{{ $user->sector?->name }}</p>
        </div>
        <div class="kp-sum" role="group" aria-label="{{ __('kpi.review.summary') }}">
            <div class="kp-sum-item">
                <span class="kp-sum-label">{{ __('kpi.review.points') }}</span>
                <span class="kp-sum-value">{{ $number($result->points) }}</span>
            </div>
            <span class="kp-sum-op" aria-hidden="true">+</span>
            <div class="kp-sum-item">
                <span class="kp-sum-label" title="{{ __('kpi.review.special_title') }}">{{ __('kpi.review.special') }}</span>
                <span class="kp-sum-value">{{ $number($result->special_points) }}</span>
            </div>
            <span class="kp-sum-op" aria-hidden="true">−</span>
            <div class="kp-sum-item">
                <span class="kp-sum-label">{{ __('kpi.review.penalty') }}</span>
                <span class="kp-sum-value {{ $result->penalty ? 'is-minus' : '' }}">{{ $number($result->penalty) }}</span>
            </div>
            <span class="kp-sum-op" aria-hidden="true">=</span>
            <div class="kp-sum-item">
                <span class="kp-sum-label">{{ __('kpi.review.score') }}</span>
                <span class="kp-sum-value {{ $result->score < 0 ? 'is-minus' : '' }}">{{ $number($result->score) }}</span>
            </div>
            <div class="kp-sum-item kp-sum-item--bonus">
                <span class="kp-sum-label">{{ __('kpi.review.bonus') }}</span>
                <span class="kp-sum-value {{ $result->bonus_percent >= config('kpi.max_bonus_percent') ? 'is-full' : '' }}">{{ $number($result->bonus_percent) }}&nbsp;%</span>
            </div>
        </div>
    </header>

    @error('review')
        <div class="kp-alert" role="alert"><i class="fa fa-exclamation-circle"></i> {{ $message }}</div>
    @enderror

    {{-- Category 12: one score for all the month's especially important work, given by a deputy before the month closes. --}}
    <section class="kp-card" aria-labelledby="kp-special-title">
        <div class="kp-special">
            <div class="kp-special-text">
                <h4 class="kp-card-title" id="kp-special-title">{{ __('kpi.review.special_title') }}</h4>
                <p class="kp-special-hint">{{ __('kpi.review.special_hint', ['max' => $specialMax]) }}</p>
            </div>
            @if ($isOpen)
                <form class="kp-special-form" wire:key="kp-special-{{ $period->id }}-{{ $user->id }}"
                      x-data="{ value: '{{ $special ? $plain($special->points) : '' }}' }"
                      x-on:submit.prevent="$wire.giveSpecialScore(value)">
                    <label class="sr-only" for="kp-special-input">{{ __('kpi.review.special_title') }}</label>
                    <span class="kp-input kp-input--special">
                        <input type="number" id="kp-special-input" x-model="value" min="0" max="{{ $specialMax }}" step="any" inputmode="decimal" placeholder="0">
                        <span class="kp-input-suffix">/&nbsp;{{ $specialMax }}</span>
                    </span>
                    <button type="submit" class="kp-btn kp-btn--sm kp-btn--primary">{{ __('kpi.review.save') }}</button>
                </form>
            @else
                <span class="kp-special-value"><b>{{ $number($special?->points ?? 0) }}</b><span class="kp-of">/&nbsp;{{ $specialMax }}</span></span>
            @endif
        </div>
        @if ($special || $errors->has('special'))
            <div class="kp-special-foot">
                @error('special')
                    <p class="kp-field-error" role="alert">{{ $message }}</p>
                @enderror
                @if ($special)
                    <span class="kp-muted">{{ __('kpi.review.given_by', ['name' => $special->givenBy?->short_name ?? '—', 'date' => $special->updated_at->locale(app()->getLocale())->isoFormat('D MMM')]) }}</span>
                @endif
            </div>
        @endif
    </section>

    @if ($breakdown['counted']->isEmpty() && $breakdown['late']->isEmpty() && $otherPenalties->isEmpty())
        <div class="kp-card kp-blank">
            <i class="la la-inbox" aria-hidden="true"></i>
            <p>{{ __('kpi.review.no_tasks') }}</p>
        </div>
    @endif

    @if ($breakdown['counted']->isNotEmpty())
        <section class="kp-card" aria-labelledby="kp-counted-title">
            <header class="kp-card-head">
                <h4 class="kp-card-title" id="kp-counted-title">{{ __('kpi.review.counted') }}</h4>
                <span class="kp-count">{{ $breakdown['counted']->count() }}</span>
            </header>
            <table class="kp-table kp-table--tasks">
                <thead>
                    <tr>
                        <th scope="col">{{ __('kpi.review.task') }}</th>
                        <th scope="col" class="kp-col-date">{{ __('kpi.review.deadline') }}</th>
                        <th scope="col" class="kp-col-date kp-col-created">{{ __('kpi.review.created') }}</th>
                        <th scope="col" class="kp-num kp-col-mark">{{ __('kpi.review.task_score') }}</th>
                        <th scope="col" class="kp-col-fine">{{ __('kpi.review.penalty') }}</th>
                        @if ($isOpen)
                            <th scope="col" class="kp-col-more"><span class="sr-only">{{ __('kpi.review.actions') }}</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($breakdown['counted'] as $task)
                        @php
                            $penalty = $penaltiesByTask->get($task->id);
                            $maxScore = $task->maxScore();
                            $ownTask = $task->creator_id == $task->user_id;
                            $editable = $isOpen && $maxScore;
                        @endphp
                        <tr class="{{ $penalty ? 'is-penalized' : '' }}" wire:key="kp-task-{{ $task->id }}"
                            @if ($isOpen) x-data="{ menu: false, confirming: false, editing: false, value: '' }" @endif>
                            <td class="kp-col-task">
                                <button type="button" class="kp-task-name" onclick="openModal({{ $task->id }})">{{ $task->name }}</button>
                                @if ($task->categoryName() || $task->overdue || $ownTask)
                                    <div class="kp-task-meta">
                                        @if ($task->categoryName())
                                            <span class="kp-task-category" title="{{ $task->categoryName() }}">{{ $task->categoryName() }}</span>
                                        @endif
                                        @if ($task->overdue)
                                            <span class="kp-flag kp-flag--warn"><i class="fa fa-clock-o"></i> {{ __('kpi.review.done_late') }}</span>
                                        @endif
                                        @if ($ownTask)
                                            <span class="kp-flag"><i class="fa fa-user-o"></i> {{ __('kpi.review.own_task') }}</span>
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td class="kp-col-date">{{ $day($task->extended_deadline ?? $task->deadline) }}</td>
                            <td class="kp-col-date kp-col-created">{{ $day($task->created_at) }}</td>
                            <td class="kp-num kp-col-mark">
                                @if ($editable)
                                    <button type="button" class="kp-mark-show" x-ref="score" data-score="{{ $plain($task->total) }}"
                                            x-on:click="value = $el.dataset.score; editing = true; setTimeout(() => $refs.input.select(), 60)"
                                            title="{{ __('kpi.review.change_score') }}">
                                        <i class="fa fa-pencil" aria-hidden="true"></i>
                                        <b>{{ $number($task->total) }}</b><span class="kp-of">/&nbsp;{{ $maxScore }}</span>
                                    </button>
                                    <div class="kp-floating kp-editor" x-show="editing" x-cloak x-anchor.bottom-end.offset.8.fixed="$refs.score"
                                         x-on:click.outside="editing = false" x-on:keydown.escape.stop="editing = false">
                                        <form x-on:submit.prevent="$wire.changeScore({{ $task->id }}, value).then((saved) => saved && (editing = false))">
                                            <label class="kp-editor-label" for="kp-score-{{ $task->id }}">{{ __('kpi.review.new_score') }}</label>
                                            <div class="kp-editor-row">
                                                <span class="kp-input">
                                                    <input type="number" id="kp-score-{{ $task->id }}" x-ref="input" x-model="value" min="0" max="{{ $maxScore }}" step="any" inputmode="decimal">
                                                    <span class="kp-input-suffix">/&nbsp;{{ $maxScore }}</span>
                                                </span>
                                                <button type="submit" class="kp-btn kp-btn--sm kp-btn--primary">{{ __('kpi.review.save') }}</button>
                                            </div>
                                            @error('score.'.$task->id)
                                                <p class="kp-field-error" role="alert">{{ $message }}</p>
                                            @enderror
                                        </form>
                                    </div>
                                @else
                                    <b>{{ $number($task->total) }}</b>@if ($maxScore)<span class="kp-of">/&nbsp;{{ $maxScore }}</span>@endif
                                @endif
                            </td>
                            <td class="kp-col-fine">
                                @if ($penalty)
                                    <x-kpi.penalty :penalty="$penalty" :open="$isOpen" />
                                @elseif ($isOpen)
                                    <button type="button" class="kp-fine-add" wire:click="penalize({{ $task->id }})" title="{{ __('kpi.review.penalize_title', ['points' => $deputyPenalty]) }}">
                                        {{ __('kpi.review.penalize', ['points' => $deputyPenalty]) }}
                                    </button>
                                @endif
                            </td>
                            @if ($isOpen)
                                <td class="kp-col-more"><x-kpi.task-menu :task="$task" :editable="$editable" :deletable="$canDelete" /></td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if ($breakdown['late']->isNotEmpty())
        <section class="kp-card" aria-labelledby="kp-late-title">
            <header class="kp-card-head">
                <h4 class="kp-card-title" id="kp-late-title">{{ __('kpi.review.late') }}</h4>
                <span class="kp-count">{{ $breakdown['late']->count() }}</span>
                <span class="kp-card-note">{{ __('kpi.review.late_each', ['points' => $latePenalty]) }}</span>
            </header>
            <table class="kp-table kp-table--tasks">
                <thead>
                    <tr>
                        <th scope="col">{{ __('kpi.review.task') }}</th>
                        <th scope="col" class="kp-col-date">{{ __('kpi.review.deadline') }}</th>
                        <th scope="col" class="kp-col-state">{{ __('kpi.review.status') }}</th>
                        <th scope="col" class="kp-col-fine">{{ __('kpi.review.penalty') }}</th>
                        @if ($deletable)
                            <th scope="col" class="kp-col-more"><span class="sr-only">{{ __('kpi.review.actions') }}</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($breakdown['late'] as $task)
                        <tr wire:key="kp-late-{{ $task->id }}" @if ($deletable) x-data="{ menu: false, confirming: false }" @endif>
                            <td class="kp-col-task">
                                <button type="button" class="kp-task-name" onclick="openModal({{ $task->id }})">{{ $task->name }}</button>
                            </td>
                            <td class="kp-col-date">{{ $day($task->extended_deadline ?? $task->deadline) }}</td>
                            <td class="kp-col-state"><span class="kp-state">{{ $statuses[$task->status] ?? $task->status }}</span></td>
                            <td class="kp-col-fine"><span class="kp-chip kp-chip--danger">−{{ $latePenalty }}</span></td>
                            @if ($deletable)
                                <td class="kp-col-more"><x-kpi.task-menu :task="$task" :deletable="true" /></td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if ($otherPenalties->isNotEmpty())
        <section class="kp-card" aria-labelledby="kp-other-title">
            <header class="kp-card-head">
                <h4 class="kp-card-title" id="kp-other-title">{{ __('kpi.review.other_penalties') }}</h4>
                <span class="kp-count">{{ $otherPenalties->count() }}</span>
            </header>
            <table class="kp-table kp-table--tasks">
                <thead>
                    <tr>
                        <th scope="col">{{ __('kpi.review.task') }}</th>
                        <th scope="col" class="kp-col-fine">{{ __('kpi.review.penalty') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($otherPenalties as $penalty)
                        <tr class="is-penalized" wire:key="kp-penalty-{{ $penalty->id }}">
                            <td class="kp-col-task">
                                @if ($penalty->task)
                                    <button type="button" class="kp-task-name" onclick="openModal({{ $penalty->task_id }})">{{ $penalty->task->name }}</button>
                                @else
                                    <span class="kp-muted">{{ __('kpi.review.deleted_task') }}</span>
                                @endif
                            </td>
                            <td class="kp-col-fine"><x-kpi.penalty :penalty="$penalty" :open="$isOpen" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif
</div>
