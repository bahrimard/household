@props(['type' => 'info'])
<div role="{{ $type === 'error' ? 'alert' : 'status' }}" {{ $attributes->class([
    'rounded-lg px-4 py-3 text-sm',
    'bg-sky-50 text-sky-800 ring-1 ring-sky-200' => $type === 'info',
    'bg-emerald-50 text-emerald-800 ring-1 ring-emerald-200' => $type === 'success',
    'bg-amber-50 text-amber-900 ring-1 ring-amber-200' => $type === 'warning',
    'bg-red-50 text-red-800 ring-1 ring-red-200' => $type === 'error',
]) }}>{{ $slot }}</div>
