@props(['name', 'label' => null, 'value' => null, 'rows' => 4, 'help' => null])
@php
    $hasError = $errors->has($name);
    $describedBy = trim(($help ? $name.'-help ' : '').($hasError ? $name.'-error' : ''));
@endphp
<div>
    @if ($label)<label for="{{ $name }}" class="field-label">{{ $label }}@if ($attributes->has('required'))<span class="text-red-700" aria-hidden="true"> *</span>@endif</label>@endif
    <textarea id="{{ $name }}" name="{{ $name }}" rows="{{ $rows }}"
              @if ($hasError) aria-invalid="true" @endif
              @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
              {{ $attributes }}>{{ old($name, $value) }}</textarea>
    @if ($help)<p id="{{ $name }}-help" class="field-help">{{ $help }}</p>@endif
    @error($name)<p id="{{ $name }}-error" class="field-error">{{ $message }}</p>@enderror
</div>
