@props(['name', 'label' => null, 'type' => 'text', 'value' => null, 'help' => null])
<div class="space-y-1">
    @if ($label)<label for="{{ $name }}" class="block text-sm font-medium text-slate-700">{{ $label }}</label>@endif
    <input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}"
           @if (! in_array($type, ['password', 'file'])) value="{{ old($name, $value) }}" @endif
           {{ $attributes->class(['block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500', 'border-red-500' => $errors->has($name)]) }}>
    @if ($help)<p class="text-xs text-slate-500">{{ $help }}</p>@endif
    @error($name)<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
