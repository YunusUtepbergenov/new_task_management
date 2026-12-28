@props(['task', 'editable' => false, 'recategorizable' => false, 'deletable' => false])

{{-- The "more" menu of a task row on an employee's KPI page: change the task's score or category, delete the task. It uses the row's Alpine state (menu, confirming, editing, value) and the row's score and input refs; the page's pickCategory() opens its category window. --}}
@if ($editable || $recategorizable || $deletable)
    <button type="button" class="kp-icon-btn kp-more" x-ref="more" x-on:click="menu = ! menu; confirming = false"
            x-bind:aria-expanded="menu" aria-haspopup="menu" title="{{ __('kpi.review.actions') }}" aria-label="{{ __('kpi.review.actions') }}">
        <i class="fa fa-ellipsis-h" aria-hidden="true"></i>
    </button>
    <div class="kp-floating kp-menu" x-show="menu" x-cloak x-anchor.bottom-end.offset.6.fixed="$refs.more"
         x-on:click.outside="menu = false" x-on:keydown.escape.window="menu = false" role="menu">
        <div x-show="! confirming">
            @if ($editable)
                <button type="button" class="kp-menu-item" role="menuitem"
                        x-on:click="menu = false; value = $refs.score.dataset.score; editing = true; setTimeout(() => $refs.input.select(), 60)">
                    <i class="fa fa-pencil" aria-hidden="true"></i> {{ __('kpi.review.change_score') }}
                </button>
            @endif
            @if ($recategorizable)
                <button type="button" class="kp-menu-item" role="menuitem"
                        data-id="{{ $task->id }}" data-name="{{ $task->name }}" data-category="{{ $task->score_id }}" data-group="{{ $task->group_id ? 1 : '' }}"
                        x-on:click="menu = false; pickCategory($el.dataset)">
                    <i class="fa fa-folder-open-o" aria-hidden="true"></i> {{ __('kpi.review.change_category') }}
                </button>
            @endif
            @if ($deletable)
                <button type="button" class="kp-menu-item kp-menu-item--danger" role="menuitem" x-on:click="confirming = true">
                    <i class="fa fa-trash-o" aria-hidden="true"></i> {{ __('kpi.review.delete') }}
                </button>
            @endif
        </div>
        @if ($deletable)
            <div class="kp-menu-confirm" x-show="confirming">
                <p>{{ $task->group_id ? __('kpi.review.delete_group_confirm') : __('kpi.review.delete_confirm') }}</p>
                <div class="kp-menu-confirm-actions">
                    <button type="button" class="kp-btn kp-btn--sm" x-on:click="confirming = false">{{ __('kpi.review.cancel') }}</button>
                    <button type="button" class="kp-btn kp-btn--sm kp-btn--danger" wire:click="deleteTask({{ $task->id }})">{{ __('kpi.review.delete_yes') }}</button>
                </div>
            </div>
        @endif
    </div>
@endif
