@props(['groups'])

{{-- The options of a task category select: a methodology category with several subcategories is a
     group of them, a category with one subcategory is that option alone, then come the
     support-staff groups. Each option names the most the task can be scored. --}}
@foreach ($groups as $group)
    @if ($group['label'] === null)
        @foreach ($group['options'] as $option)
            <option value="{{ $option['value'] }}">{{ $option['name'] }} ({{ __('tasks.max') }} {{ $option['max_score'] }})</option>
        @endforeach
    @else
        <optgroup label="{{ $group['label'] }}">
            @foreach ($group['options'] as $option)
                <option value="{{ $option['value'] }}">{{ $option['name'] }} ({{ __('tasks.max') }} {{ $option['max_score'] }})</option>
            @endforeach
        </optgroup>
    @endif
@endforeach
