@props(['name', 'label' => null, 'options' => [], 'value' => null, 'placeholder' => null, 'help' => null])
@php
    $hasError = $errors->has($name);
    $describedBy = trim(($help ? $name.'-help ' : '').($hasError ? $name.'-error' : ''));
@endphp
<div>
    @if ($label)<label for="{{ $name }}" class="field-label">{{ $label }}@if ($attributes->has('required'))<span class="text-red-700" aria-hidden="true"> *</span>@endif</label>@endif
    <select id="{{ $name }}" name="{{ $name }}"
            @if ($hasError) aria-invalid="true" @endif
            @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
            {{ $attributes }}>
        @if ($placeholder !== null)<option value="">{{ $placeholder }}</option>@endif
        @foreach ($options as $optValue => $optLabel)
            <option value="{{ $optValue }}" @selected((string) old($name, $value) === (string) $optValue)>{{ $optLabel }}</option>
        @endforeach
    </select>
    @if ($help)<p id="{{ $name }}-help" class="field-help">{{ $help }}</p>@endif
    @error($name)<p id="{{ $name }}-error" class="field-error">{{ $message }}</p>@enderror
</div>
