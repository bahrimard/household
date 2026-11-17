@props(['type' => 'info'])
{{-- Ikon + teks: makna tidak bergantung pada warna saja (WCAG 1.4.1). Semua pasangan warna >= 7:1. --}}
@php
    $icons = [
        'info' => 'M12 16v-4m0-4h.01M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0Z',
        'success' => 'm9 12 2 2 4-4m7 2a10 10 0 1 1-20 0 10 10 0 0 1 20 0Z',
        'warning' => 'M12 9v4m0 4h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z',
        'error' => 'M12 8v4m0 4h.01M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0Z',
    ];
@endphp
<div role="{{ $type === 'error' ? 'alert' : 'status' }}" {{ $attributes->class([
    'flex items-start gap-3 rounded-md border border-l-4 px-4 py-3 text-[0.9375rem]',
    'border-sky-600 bg-sky-50 text-sky-900' => $type === 'info',
    'border-emerald-600 bg-emerald-50 text-emerald-900' => $type === 'success',
    'border-amber-600 bg-amber-50 text-amber-950' => $type === 'warning',
    'border-red-600 bg-red-50 text-red-900' => $type === 'error',
]) }}>
    <svg class="mt-0.5 h-5 w-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $icons[$type] ?? $icons['info'] }}"/></svg>
    <div class="min-w-0">{{ $slot }}</div>
</div>
