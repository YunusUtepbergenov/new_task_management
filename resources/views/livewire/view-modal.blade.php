<div>
    @if ($task)
        <div id="view_task" class="modal custom-modal fade" role="dialog" wire:ignore.self>
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document" style="max-width: 820px;">
                <div class="modal-content">

                    {{-- Header --}}
                    <div class="vm-header">
                        <div class="vm-header-left">
                            <span class="vm-header-icon"><i class="fa fa-file-text-o"></i></span>
                            <h5 class="vm-header-title">{{ $task->name }}</h5>
                        </div>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>

                    <div class="modal-body" style="padding: 0;">

                        {{-- Meta Row 1: Dates --}}
                        <div class="vm-meta-row">
                            <div class="vm-meta-field">
                                <span class="vm-meta-label">{{ __('tasks.start_label') }}</span>
                                <span class="vm-meta-value">{{ $task->created_at->format('d.m.Y') }}</span>
                            </div>
                            <div class="vm-meta-field">
                                <span class="vm-meta-label">{{ __('tasks.deadline_label') }}</span>
                                <span class="vm-meta-value">{{ \Carbon\Carbon::parse($task->deadline)->format('d.m.Y') }}</span>
                            </div>
                            <div class="vm-meta-field">
                                <span class="vm-meta-label">{{ __('tasks.completion_time') }}</span>
                                <span class="vm-meta-value">
                                    @if ($task->response)
                                        {{ $task->response->created_at->format('d.m.Y') }}
                                    @else
                                        —
                                    @endif
                                </span>
                            </div>
                            @isset($task->extended_deadline)
                                <div class="vm-meta-field">
                                    <span class="vm-meta-label">{{ __('tasks.extension') }}</span>
                                    <span class="vm-meta-value">{{ \Carbon\Carbon::parse($task->extended_deadline)->format('d.m.Y') }}</span>
                                </div>
                            @endisset
                        </div>

                        {{-- Meta Row 2: Creator / Status / Category --}}
                        <div class="vm-meta-row vm-meta-row--bordered">
                            <div class="vm-meta-field">
                                <span class="vm-meta-label">{{ __('tasks.creator_label') }}</span>
                                <span class="vm-meta-value">{{ $task->creator->short_name }}</span>
                            </div>
                            <div class="vm-meta-field">
                                <span class="vm-meta-label">{{ __('tasks.state') }}</span>
                                <span class="vm-meta-value">
                                    @if ($task->overdue)
                                        <span class="badge bg-inverse-warning">{{ __('tasks.overdue') }}</span>
                                    @else
                                        @php
                                            $viewStatusMap = [
                                                'Не прочитано' => __('tasks.status_unread'),
                                                'Выполняется' => __('tasks.status_in_progress'),
                                                'Ждет подтверждения' => __('tasks.status_waiting'),
                                                'Выполнено' => __('tasks.status_completed'),
                                                'Дорабатывается' => __('tasks.status_revision'),
                                            ];
                                        @endphp
                                        <span class="badge bg-inverse-{{ ($task->status == 'Не прочитано') ? 'success' : (($task->status == 'Выполняется') ? 'primary' : (($task->status == 'Ждет подтверждения') ? 'danger' : (($task->status == 'Выполнено') ? 'purple' : 'warning'))) }}">{{ $viewStatusMap[$task->status] ?? $task->status }}</span>
                                    @endif
                                </span>
                            </div>
                            <div class="vm-meta-field">
                                <span class="vm-meta-label">{{ __('tasks.category_label') }}</span>
                                <span class="vm-meta-value">{{ $task->categoryName() ?? '—' }}</span>
                            </div>
                            @php $scoreRange = $task->scoreRange(); @endphp
                            @if ($task->status == 'Выполнено' && isset($scoreRange))
                                <div class="vm-meta-field">
                                    <span class="vm-meta-label">{{ __('tasks.score_label') }}</span>
                                    <span class="vm-meta-value">{{ $task->total }}/{{ $scoreRange['max'] }}</span>
                                </div>
                            @endif
                        </div>

                        {{-- Task Files --}}
                        @if ($task->files->count())
                            <div class="vm-section">
                                <div class="vm-section-header">
                                    <i class="fa fa-paperclip"></i>
                                    <span class="vm-section-title">{{ __('tasks.attached_files') }}</span>
                                </div>
                                <div class="d-flex flex-wrap" style="gap: 8px;">
                                    @foreach ($task->files as $file)
                                        <a href="{{ route('file.download', $file->id) }}" class="vm-file-chip">
                                            <i class="fa fa-file-o"></i> {{ $file->name }}
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        {{-- Response Form (no response yet & current user is assignee) --}}
                        @if (!$task->response && $task->user_id == Auth::user()->id)
                            <div class="vm-section">
                                <div class="vm-section-header">
                                    <i class="fa fa-pencil-square-o"></i>
                                    <span class="vm-section-title">{{ __('tasks.complete_task') }}</span>
                                </div>
                                <div class="vm-response-row">
                                    <div class="vm-response-col">
                                        <textarea class="form-control vm-response-input" wire:model.live.blur="description" placeholder="{{ __('tasks.work_description_placeholder') }}"></textarea>
                                        @error('description')
                                            <div class="text-danger mt-1" style="font-size: 13px;">{{ $message }}</div>
                                        @enderror
                                    </div>
                                    <div class="vm-response-col"
                                         x-data="{ dragging: false }"
                                         x-on:dragover.prevent="dragging = true"
                                         x-on:dragleave.prevent="dragging = false"
                                         x-on:drop.prevent="dragging = false; $refs.fileInput.files = $event.dataTransfer.files; $refs.fileInput.dispatchEvent(new Event('change'));">
                                        <div class="vm-dropzone" :class="{ 'vm-dropzone--active': dragging }" x-on:click="$refs.fileInput.click()">
                                            <input type="file" wire:model="upload" class="vm-dropzone-input" x-ref="fileInput">
                                            <div class="vm-dropzone-content" wire:loading.remove wire:target="upload">
                                                @if ($upload)
                                                    <div class="vm-uploaded-file">
                                                        <i class="fa fa-check-circle" style="color: #22c55e; font-size: 18px; flex-shrink: 0;"></i>
                                                        <span>{{ Str::limit($upload->getClientOriginalName(), 15) }}</span>
                                                        <button type="button" class="vm-upload-remove" wire:click.stop="$set('upload', null)" title="{{ __('tasks.remove_file') }}">
                                                            <i class="fa fa-times"></i>
                                                        </button>
                                                    </div>
                                                @else
                                                    <i class="fa fa-cloud-upload vm-dropzone-icon"></i>
                                                    <span class="vm-dropzone-text">{{ __('tasks.drag_drop_single') }}</span>
                                                    <span class="vm-dropzone-hint">{{ __('tasks.file_formats') }}</span>
                                                @endif
                                            </div>
                                            <div wire:loading wire:target="upload" style="width: 100%;">
                                                <div class="vm-upload-progress">
                                                    <div class="vm-progress-bar">
                                                        <div class="vm-progress-bar-fill"></div>
                                                    </div>
                                                    <span style="font-size: 12px; color: var(--text-secondary);">{{ __('tasks.uploading_single') }}</span>
                                                </div>
                                            </div>
                                        </div>
                                        @error('upload')
                                            <div class="text-danger mt-1" style="font-size: 13px;">{{ $message }}</div>
                                        @enderror
                                    </div>
                                </div>
                            </div>
                        @endif

                        {{-- Completed Response --}}
                        @if ($task->group_id && count($coTasks))
                            @php
                                $respondedTasks = collect($coTasks)->filter(fn ($ct) => $ct->response);
                            @endphp
                            @if ($respondedTasks->count())
                                <div class="vm-section">
                                    <div class="vm-section-header">
                                        <i class="fa fa-check-circle" style="color: #22c55e;"></i>
                                        <span class="vm-section-title">{{ __('tasks.participants_responses') }}</span>
                                        <span class="vm-comment-count">{{ $respondedTasks->count() }}/{{ count($coTasks) }}</span>
                                    </div>
                                    @foreach ($respondedTasks as $ct)
                                        <div class="vm-group-response" style="border: 1px solid var(--border-color); border-radius: 10px; padding: 12px 14px; margin-bottom: 10px;">
                                            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
                                                <img style="width: 28px; height: 28px; border-radius: 50%; object-fit: cover;" src="{{ ($ct->user->avatar) ? asset('user_image/'.$ct->user->avatar) : asset('user_image/avatar.jpg') }}" alt="">
                                                <span style="font-weight: 600; font-size: 13px; color: var(--text-primary);">{{ $ct->user->short_name }}</span>
                                                <span style="font-size: 11px; color: var(--text-secondary); margin-left: auto;">{{ $ct->response->created_at->format('d.m.Y H:i') }}</span>
                                                @can('evaluate', $ct)
                                                    @if ($ct->status == 'Ждет подтверждения')
                                                        <button class="btn btn-outline-danger btn-sm" style="border-radius: 6px; font-size: 11px; padding: 2px 10px; margin-left: 4px;" wire:click="taskRejected({{ $ct->id }})">
                                                            <i class="fa fa-times"></i> {{ __('tasks.reject') }}
                                                        </button>
                                                    @endif
                                                @endcan
                                            </div>
                                            <p class="vm-response-text" style="margin-bottom: 6px;">{{ $ct->response->description }}</p>
                                            @if($ct->response->filename)
                                                <div class="vm-file-card">
                                                    <div class="vm-file-card-left">
                                                        <div class="vm-file-card-icon"><i class="fa fa-file-pdf-o"></i></div>
                                                        <div>
                                                            <div class="vm-file-card-name">{{ $ct->response->filename }}</div>
                                                            <div class="vm-file-card-meta">{{ $ct->response->created_at->format('d.m.Y H:i') }}</div>
                                                        </div>
                                                    </div>
                                                    <a href="{{ route('response.download', $ct->response->filename) }}" class="vm-file-card-download">
                                                        <i class="fa fa-download"></i>
                                                    </a>
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        @elseif ($task->response)
                            <div class="vm-section">
                                <div class="vm-section-header">
                                    <i class="fa fa-check-circle" style="color: #22c55e;"></i>
                                    <span class="vm-section-title">{{ __('tasks.completed_task') }}</span>
                                </div>
                                <p class="vm-response-text">{{ $task->response->description }}</p>
                                @if($task->response->filename)
                                    <div class="vm-file-card">
                                        <div class="vm-file-card-left">
                                            <div class="vm-file-card-icon"><i class="fa fa-file-pdf-o"></i></div>
                                            <div>
                                                <div class="vm-file-card-name">{{ $task->response->filename }}</div>
                                                <div class="vm-file-card-meta">{{ $task->response->created_at->format('d.m.Y H:i') }}</div>
                                            </div>
                                        </div>
                                        <a href="{{ route('response.download', $task->response->filename) }}" class="vm-file-card-download">
                                            <i class="fa fa-download"></i>
                                        </a>
                                    </div>
                                @endif
                            </div>
                        @endif

                        {{-- Responsible Users --}}
                        @php
                            $evalMode = $task->group_id
                                && $task->status == 'Ждет подтверждения'
                                && isset($scoreRange)
                                && Gate::allows('evaluate', $task);
                            $showsSubcategories = $task->kpi_category_id
                                && !$task->score_id
                                && $task->status == 'Ждет подтверждения'
                                && Gate::allows('evaluate', $task);
                        @endphp
                        {{-- "entered" is the score typed so far, the sum of the members' scores for a group task --}}
                        <div class="vm-section"
                             wire:key="responsible-users-{{ $task->id }}"
                             x-data="{ entered: 0 }"
                             x-on:input="entered = [...$root.querySelectorAll('.vm-score-input')].reduce((sum, input) => sum + (parseFloat(input.value) || 0), 0)">
                            <div class="vm-section-header">
                                <i class="fa fa-users"></i>
                                <span class="vm-section-title">{{ __('tasks.responsible_users') }}</span>
                            </div>
                            <div class="vm-users-row @if ($evalMode) vm-users-row--evaluating @endif">
                                @forelse ($coTasks as $ct)
                                    <div class="vm-user-card">
                                        <img class="vm-user-avatar" src="{{ ($ct->user->avatar) ? asset('user_image/'.$ct->user->avatar) : asset('user_image/avatar.jpg') }}" alt="">
                                        <div class="vm-user-info">
                                            <span class="vm-user-name">{{ $ct->user->short_name }}</span>
                                            <span class="vm-user-role">{{ $ct->user->role->name }}</span>
                                        </div>
                                        @php $memberRange = $ct->scoreRange(); @endphp
                                        @if ($task->status == 'Выполнено' && isset($memberRange))
                                            <span class="vm-user-role" style="margin-left: auto; font-weight: 600;">{{ $ct->total }}/{{ $memberRange['max'] }}</span>
                                        @endif
                                        @can('evaluate', $task)
                                            @if ($task->status == 'Ждет подтверждения' && $task->group_id && isset($memberRange))
                                                <div class="vm-score-wrap" x-data="{ scoreErr: '' }">
                                                    <label style="font-size: 11px; font-weight: 600; color: var(--text-secondary);">{{ __('tasks.score_input') }} {{ $memberRange['max'] }})</label>
                                                    <input type="number"
                                                        class="vm-score-input"
                                                        wire:model="groupScores.{{ $ct->id }}"
                                                        placeholder="0"
                                                        min="{{ $memberRange['min'] }}"
                                                        max="{{ $memberRange['max'] }}"
                                                        x-on:input="scoreErr = (parseFloat($event.target.value) > {{ $memberRange['max'] }} || parseFloat($event.target.value) < {{ $memberRange['min'] }}) ? 'от {{ $memberRange['min'] }} до {{ $memberRange['max'] }}' : ''">
                                                    <span class="vm-score-error" x-show="scoreErr" x-text="scoreErr" x-cloak></span>
                                                </div>
                                            @endif
                                        @endcan
                                    </div>
                                @empty
                                    <div class="vm-user-card">
                                        <img class="vm-user-avatar" src="{{ ($task->user->avatar) ? asset('user_image/'.$task->user->avatar) : asset('user_image/avatar.jpg') }}" alt="">
                                        <div class="vm-user-info">
                                            <span class="vm-user-name">{{ $task->user->short_name }}</span>
                                            <span class="vm-user-role">{{ $task->user->role->name }}</span>
                                        </div>
                                        {{-- Single task score input --}}
                                        @can('evaluate', $task)
                                            @if ($task->status == 'Ждет подтверждения' && !$task->group_id && isset($scoreRange))
                                                <div class="vm-score-wrap" x-data="{ scoreErr: '' }" style="margin-left: auto;">
                                                    <label style="font-size: 11px; font-weight: 600; color: var(--text-secondary);">{{ __('tasks.score_input') }} {{ $scoreRange['max'] }})</label>
                                                    <input type="number" class="vm-score-input"
                                                        wire:model="taskScore"
                                                        placeholder="0"
                                                        min="{{ $scoreRange['min'] }}"
                                                        max="{{ $scoreRange['max'] }}"
                                                        x-on:input="scoreErr = (parseFloat($event.target.value) > {{ $scoreRange['max'] }} || parseFloat($event.target.value) < {{ $scoreRange['min'] }}) ? 'от {{ $scoreRange['min'] }} до {{ $scoreRange['max'] }}' : ''">
                                                    <span class="vm-score-error" x-show="scoreErr" x-text="scoreErr" x-cloak></span>
                                                </div>
                                            @endif
                                        @endcan
                                    </div>
                                @endforelse
                            </div>

                            @isset($errorMsg)
                                <div class="text-danger mt-2" style="font-size: 13px;">{{ $errorMsg }}</div>
                            @endisset

                            {{-- The category's subcategories with their maximum points, a guide for the score:
                                 the head doesn't pick one. Those the typed score exceeds fade out. --}}
                            @if ($showsSubcategories)
                                <div class="vm-score-guide">
                                    <div class="vm-score-guide-head">
                                        <span class="vm-score-guide-title">
                                            <i class="fa fa-info-circle"></i>
                                            {{ __('tasks.subcategories') }}
                                        </span>
                                        <span class="vm-score-guide-column">{{ __('tasks.max_points') }}</span>
                                    </div>
                                    <div class="vm-score-guide-hint">{{ __('tasks.subcategories_hint') }}</div>
                                    <ul class="vm-score-guide-list">
                                        @foreach ($this->subcategories as $subcategory)
                                            <li class="vm-score-guide-item"
                                                wire:key="subcategory-{{ $subcategory->id }}"
                                                x-bind:class="{ 'vm-score-guide-item--over': entered > {{ $subcategory->max_score }} }">
                                                <span class="vm-score-guide-code">{{ $subcategory->code }}</span>
                                                <span class="vm-score-guide-name">{{ Str::chopStart($subcategory->name, $subcategory->code . '. ') }}</span>
                                                <span class="vm-score-guide-max">{{ $subcategory->max_score }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>

                        {{-- History / Logs --}}
                        @if (count($logs))
                            <div class="vm-section">
                                <div class="vm-section-header">
                                    <i class="fa fa-history"></i>
                                    <span class="vm-section-title">{{ __('tasks.history') }}</span>
                                    <span class="vm-comment-count">{{ count($logs) }}</span>
                                </div>
                                <div class="vm-log-timeline">
                                    @foreach ($logs as $log)
                                        <div class="vm-log-entry">
                                            <div class="vm-log-icon vm-log-icon--{{ $log->action }}">
                                                <i class="fa {{ match($log->action) {
                                                    'created' => 'fa-plus-circle',
                                                    'edited' => 'fa-pencil',
                                                    'deadline_extended' => 'fa-calendar-plus-o',
                                                    'deadline_changed' => 'fa-calendar',
                                                    'submitted' => 'fa-paper-plane',
                                                    'confirmed' => 'fa-check-circle',
                                                    'rejected' => 'fa-times-circle',
                                                    'resubmitted' => 'fa-undo',
                                                    'users_changed' => 'fa-users',
                                                    'status_changed' => 'fa-exchange',
                                                    'kpi_remapped' => 'fa-random',
                                                    default => 'fa-circle',
                                                } }}"></i>
                                            </div>
                                            <div class="vm-log-body">
                                                <span class="vm-log-desc">{{ $log->translatedDescription() }}</span>
                                                <span class="vm-log-meta">
                                                    {{ $log->user->short_name ?? '—' }} &middot; {{ $log->created_at->format('d.m.Y H:i') }}
                                                </span>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        {{-- Comments --}}
                        <div class="vm-comments-section vm-section">
                            <div class="vm-section-header">
                                <i class="fa fa-comments-o"></i>
                                <span class="vm-section-title">{{ __('tasks.comments') }}</span>
                                <span class="vm-comment-count">{{ $comments->count() }}</span>
                            </div>

                            {{-- Comment Form --}}
                            <div class="vm-comment-form" x-data>
                                <div class="vm-comment-input-wrap">
                                    <textarea class="form-control vm-comment-input" wire:model="comment" rows="2" placeholder="{{ __('tasks.comment_placeholder') }}"
                                        x-ref="commentInput"
                                        x-on:keydown.enter.prevent="if (!$event.shiftKey) { $wire.storeComment({{ $task->id }}) }"
                                        x-on:comment-added.window="$el.value = ''"></textarea>
                                    <button type="button" class="vm-comment-send-btn" wire:click="storeComment({{ $task->id }})">
                                        <i class="fa fa-paper-plane"></i>
                                    </button>
                                </div>
                            </div>

                            {{-- Chat Messages --}}
                            <div class="vm-chat" id="vm-chat-container">
                                @foreach ($comments as $cmt)
                                    @if ($cmt->user->id == auth()->user()->id)
                                        {{-- Current user: right-aligned blue --}}
                                        <div class="vm-chat-msg vm-chat-msg--mine">
                                            <div>
                                                <div class="vm-chat-meta vm-chat-meta--right">
                                                    <span class="vm-chat-time">{{ $cmt->created_at->format('d.m.Y H:i') }}</span>
                                                    <span class="vm-chat-name">{{ $cmt->user->short_name }}</span>
                                                </div>
                                                <div class="vm-chat-bubble vm-chat-bubble--blue">
                                                    {{ $cmt->comment }}
                                                    <button type="button" wire:click.prevent="deleteComment({{ $cmt->id }})" class="vm-chat-delete" title="Удалить">
                                                        <i class="fa fa-times"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    @else
                                        {{-- Other user: left-aligned gray --}}
                                        <div class="vm-chat-msg vm-chat-msg--other">
                                            <img class="vm-chat-avatar" src="{{ ($cmt->user->avatar) ? asset('user_image/'.$cmt->user->avatar) : asset('user_image/avatar.jpg') }}" alt="">
                                            <div>
                                                <div class="vm-chat-meta">
                                                    <span class="vm-chat-name">{{ $cmt->user->name }}</span>
                                                    <span class="vm-chat-time">{{ $cmt->created_at->format('d.m.Y H:i') }}</span>
                                                </div>
                                                <div class="vm-chat-bubble vm-chat-bubble--gray">{{ $cmt->comment }}</div>
                                            </div>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        </div>

                    </div>

                    {{-- Footer --}}
                    @if (!$task->response && $task->user_id == Auth::user()->id)
                        <div class="vm-footer">
                            <button class="btn vm-btn-submit" wire:click="storeResponse">{{ __('tasks.complete_task') }}</button>
                        </div>
                    @endif

                    @can('evaluate', $task)
                        @if ($task->status == 'Ждет подтверждения')
                            <div class="vm-footer" style="justify-content: flex-end; gap: 10px;">
                                <button class="btn btn-outline-secondary" style="border-radius: 8px;" wire:click="taskRejected({{ $task->id }})">{{ __('tasks.reject') }}</button>
                                <button class="btn vm-btn-submit" wire:click="taskConfirmed({{ $task->id }})">{{ __('tasks.confirm') }}</button>
                            </div>
                        @endif
                    @endcan

                    @if ($task->user_id == auth()->user()->id && $task->status == 'Ждет подтверждения')
                        <div class="vm-footer">
                            <button class="btn btn-outline-secondary w-100" style="border-radius: 8px;" wire:click="reSubmit({{ $task->id }})">{{ __('tasks.cancel_submission') }}</button>
                        </div>
                    @endif

                </div>
            </div>
        </div>
    @endif

    @if($profile)
        <div id="profile_modal" class="modal custom-modal fade" role="dialog" wire:ignore.self>
            <div class="modal-dialog modal-dialog-centered modal-lg profile_modal" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-sm-3">
                                <div class="profile-img-wrap edit-img">
                                    <img class="inline-block" src="{{ ($profile->avatar) ? asset('user_image/'.$profile->avatar) : asset('user_image/avatar.jpg') }}" alt="user">
                                </div>
                            </div>
                            <div class="col-sm-9">
                                <div class="profile-info-left">
                                    <h3 class="user-name m-t-0 mb-3" style="text-align: center"><b>{{ $profile->name }}</b></h3>
                                    <h4>Сектор: <b>{{ $profile->sector->name }}</b></h6>
                                    <h4>Должность: <b>{{ $profile->role->name }}</b></h4>
                                    @if($profile->birth_date)
                                        <h4>Дата рождения: <b>{{ $profile->birth_date->format('d-m-Y') }}</b></h4>
                                    @endif
                                </div>
                            </div>
                        </div>
                        @if ($profile->id == Auth::user()->id)
                            <form wire:submit="changeUserInfo" method="POST">
                                @csrf
                                <div class="card">
                                    <div class="card-header">
                                        <h4 class="card-title mb-0">Контакты</h4>
                                    </div>
                                    <div class="card-body">
                                        <div class="form-group row">
                                            <div class="col-sm-1"></div>
                                                <label class="col-sm-4 col-form-label">Номер телефона:</label>
                                            <div class="col-sm-4">
                                                <input class="form-control" type="text" wire:model="phone">
                                            </div>
                                            @error('phone')
                                            <div class="col-sm-12 m-t-10">
                                                <div class="alert alert-danger" style="margin-bottom: 10px">{{ $message }}</div>
                                            </div>
                                        @enderror
                                        </div>
                                        <div class="form-group row">
                                            <div class="col-sm-1"></div>
                                                <label class="col-sm-4 col-form-label">Внутренный номер:</label>
                                            <div class="col-sm-4">
                                                <input class="form-control" type="text" wire:model="internal">
                                            </div>
                                            @error('internal')
                                            <div class="col-sm-12 m-t-10">
                                                <div class="alert alert-danger" style="margin-bottom: 10px">{{ $message }}</div>
                                            </div>
                                        @enderror

                                        </div>
                                        <div class="form-group row">
                                            <div class="col-sm-1"></div>
                                            <label class="col-sm-4 col-form-label">
                                                Адрес электронной почты:
                                            </label>
                                            <div class="col-sm-4 col-form-label">
                                                <label>{{ $profile->email }}</label>
                                            </div>
                                        </div>
                                        <div class="row">
                                            <div class="col-md-2 offset-md-9">
                                                <button class="btn btn-primary">Изменить</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </form>

                            <form wire:submit="updatePassword" method="POST">
                                @csrf
                                <div class="card">
                                    <div class="card-header">
                                        <h4 class="card-title mb-0">Безопасность</h4>
                                    </div>
                                    <div class="card-body">
                                        <div class="form-group row">
                                            <div class="col-sm-1"></div>
                                            <label class="col-lg-4 col-form-label">Прежний пароль</label>
                                            <div class="col-lg-4">
                                                @error('oldPassword')
                                                    <div class="alert alert-danger" style="margin-bottom: 10px">{{ $message }}</div>
                                                @enderror
                                                <input type="password" class="form-control" wire:model="oldPassword" value="{{ old('old_password') }}" autocomplete="off">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <div class="col-sm-1"></div>
                                            <label class="col-lg-4 col-form-label">Новый пароль</label>
                                            <div class="col-lg-4">
                                                @error('newPassword')
                                                    <div class="alert alert-danger" style="margin-bottom: 10px">{{ $message }}</div>
                                                @enderror
                                                <input type="password" class="form-control" wire:model="newPassword" value="{{ old('new_password') }}" autocomplete="off">
                                            </div>
                                        </div>
                                        <div class="form-group row">
                                            <div class="col-sm-1"></div>
                                            <label class="col-lg-4 col-form-label">Подтвердите пароль</label>
                                            <div class="col-lg-4">
                                                @error('confirmPassword')
                                                    <div class="alert alert-danger" style="margin-bottom: 10px">{{ $message }}</div>
                                                @enderror
                                                <input type="password" class="form-control" wire:model="confirmPassword" value="{{ old('confirm_password') }}" autocomplete="off">
                                            </div>
                                        </div>
                                        <div class="row">
                                            <div class="col-md-2 offset-md-9">
                                                <button class="btn btn-primary">Изменить</button>
                                            </div>
                                        </div>

                                    </div>
                                </div>
                            </form>

                        @else
                            <div class="card">
                                <div class="card-header">
                                    <h4 class="card-title mb-0">Контакты</h4>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <h4 class="col-sm-5">
                                            Номер телефона:
                                        </h4>
                                        <div class="col-sm-7">
                                            <h4 class="user-name m-t-0 mb-3">{{ $profile->phone }}</h4>
                                        </div>
                                        <h4 class="col-sm-5">
                                            Внутренный номер:
                                        </h4>
                                        <div class="col-sm-7">
                                            <h4 class="user-name m-t-0 mb-3">{{ $profile->internal }}</h4>
                                        </div>
                                        <h4 class="col-sm-5">
                                            Адрес электронной почты:
                                        </h4>
                                        <div class="col-sm-7">
                                            <h4 class="user-name m-t-0 mb-3">{{ $profile->email }}</h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>

@script
    <script>
        $wire.on('comment-added', () => {
            // Clear the textarea DOM value
            const textarea = document.querySelector('.vm-comment-input');
            if (textarea) {
                textarea.value = '';
            }

            setTimeout(() => {
                const chat = document.getElementById('vm-chat-container');
                if (chat && chat.lastElementChild) {
                    chat.lastElementChild.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    chat.lastElementChild.style.animation = 'vm-fade-in 0.4s ease';
                }
            }, 100);
        });
    </script>
@endscript
