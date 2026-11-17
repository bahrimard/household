@props(['name', 'label' => null, 'value' => null, 'rows' => 4, 'help' => null, 'wrap' => null, 'id' => null])
@php
    $id = $id ?: $name;
    $hasError = $errors->has($name);
    $describedBy = trim(($help ? $id.'-help ' : '').($hasError ? $id.'-error' : ''));
@endphp
<div @if ($wrap) class="{{ $wrap }}" @endif>
    @if ($label)<label for="{{ $id }}" class="field-label">{{ $label }}@if ($attributes->has('required'))<span class="text-red-700" aria-hidden="true"> *</span>@endif</label>@endif
    <textarea id="{{ $id }}" name="{{ $name }}" rows="{{ $rows }}"
              @if ($hasError) aria-invalid="true" @endif
              @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
              {{ $attributes }}>{{ old($name, $value) }}</textarea>
    @if ($help)<p id="{{ $id }}-help" class="field-help">{{ $help }}</p>@endif
    @error($name)<p id="{{ $id }}-error" class="field-error">{{ $message }}</p>@enderror
</div>
