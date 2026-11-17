@props(['name', 'label' => null, 'type' => 'text', 'value' => null, 'help' => null])
@php
    $hasError = $errors->has($name);
    $describedBy = trim(($help ? $name.'-help ' : '').($hasError ? $name.'-error' : ''));
@endphp
<div>
    @if ($label)<label for="{{ $name }}" class="field-label">{{ $label }}@if ($attributes->has('required'))<span class="text-red-700" aria-hidden="true"> *</span>@endif</label>@endif
    <input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}"
           @if (! in_array($type, ['password', 'file'])) value="{{ old($name, $value) }}" @endif
           @if ($hasError) aria-invalid="true" @endif
           @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
           {{ $attributes }}>
    @if ($help)<p id="{{ $name }}-help" class="field-help">{{ $help }}</p>@endif
    @error($name)<p id="{{ $name }}-error" class="field-error">{{ $message }}</p>@enderror
</div>
