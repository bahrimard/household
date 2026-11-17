@props(['variant' => 'primary', 'type' => 'submit'])
<button type="{{ $type }}" {{ $attributes->class([
    'inline-flex items-center justify-center rounded-lg px-4 py-2 text-sm font-medium shadow-sm transition focus:outline-none focus:ring-2 focus:ring-offset-1 disabled:opacity-50',
    'bg-brand-600 text-white hover:bg-brand-700 focus:ring-brand-500' => $variant === 'primary',
    'bg-white text-slate-700 ring-1 ring-slate-300 hover:bg-slate-50 focus:ring-slate-400' => $variant === 'secondary',
    'bg-red-600 text-white hover:bg-red-700 focus:ring-red-500' => $variant === 'danger',
]) }}>{{ $slot }}</button>
