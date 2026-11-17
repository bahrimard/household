@props(['name', 'label' => null, 'type' => 'text', 'value' => null, 'help' => null, 'wrap' => null, 'id' => null])
@php
    $id = $id ?: $name;
    $hasError = $errors->has($name);
    $describedBy = trim(($help ? $id.'-help ' : '').($hasError ? $id.'-error' : ''));
@endphp
<div @if ($wrap) class="{{ $wrap }}" @endif>
    @if ($label)<label for="{{ $id }}" class="field-label">{{ $label }}@if ($attributes->has('required'))<span class="text-red-700" aria-hidden="true"> *</span>@endif</label>@endif
    <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}"
           @if (! in_array($type, ['password', 'file'])) value="{{ old($name, $value) }}" @endif
           @if ($hasError) aria-invalid="true" @endif
           @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
           {{ $attributes }}>
    @if ($help)<p id="{{ $id }}-help" class="field-help">{{ $help }}</p>@endif
    @error($name)<p id="{{ $id }}-error" class="field-error">{{ $message }}</p>@enderror
</div>
