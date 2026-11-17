@props(['color' => 'slate'])
{{-- Titik status + teks: status terbaca tanpa bergantung pada warna. --}}
<span {{ $attributes->class([
    'inline-flex items-center gap-1.5 whitespace-nowrap rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset',
    'bg-zinc-50 text-zinc-700 ring-zinc-300' => $color === 'slate',
    'bg-emerald-50 text-emerald-800 ring-emerald-200' => $color === 'green',
    'bg-amber-50 text-amber-900 ring-amber-300' => $color === 'amber',
    'bg-red-50 text-red-800 ring-red-200' => $color === 'red',
    'bg-sky-50 text-sky-800 ring-sky-200' => $color === 'blue',
]) }}><span aria-hidden="true" @class([
    'h-1.5 w-1.5 rounded-full',
    'bg-zinc-400' => $color === 'slate',
    'bg-emerald-500' => $color === 'green',
    'bg-amber-500' => $color === 'amber',
    'bg-red-500' => $color === 'red',
    'bg-sky-500' => $color === 'blue',
])></span>{{ $slot }}</span>
