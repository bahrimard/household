@props(['name', 'label' => null, 'value' => null, 'rows' => 3])
<div class="space-y-1">
    @if ($label)<label for="{{ $name }}" class="block text-sm font-medium text-slate-700">{{ $label }}</label>@endif
    <textarea id="{{ $name }}" name="{{ $name }}" rows="{{ $rows }}"
              {{ $attributes->class(['block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500']) }}>{{ old($name, $value) }}</textarea>
    @error($name)<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
