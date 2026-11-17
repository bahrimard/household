@props(['name', 'label' => null, 'options' => [], 'value' => null, 'placeholder' => null])
<div class="space-y-1">
    @if ($label)<label for="{{ $name }}" class="block text-sm font-medium text-slate-700">{{ $label }}</label>@endif
    <select id="{{ $name }}" name="{{ $name }}"
            {{ $attributes->class(['block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500']) }}>
        @if ($placeholder !== null)<option value="">{{ $placeholder }}</option>@endif
        @foreach ($options as $optValue => $optLabel)
            <option value="{{ $optValue }}" @selected((string) old($name, $value) === (string) $optValue)>{{ $optLabel }}</option>
        @endforeach
    </select>
    @error($name)<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
