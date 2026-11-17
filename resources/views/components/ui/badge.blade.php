@props(['color' => 'slate'])
<span {{ $attributes->class([
    'inline-flex items-center whitespace-nowrap rounded-sm px-2 py-0.5 text-xs font-medium',
    'bg-slate-100 text-slate-800 ring-1 ring-slate-300' => $color === 'slate',
    'bg-emerald-100 text-emerald-900 ring-1 ring-emerald-300' => $color === 'green',
    'bg-amber-100 text-amber-950 ring-1 ring-amber-300' => $color === 'amber',
    'bg-red-100 text-red-900 ring-1 ring-red-300' => $color === 'red',
    'bg-sky-100 text-sky-900 ring-1 ring-sky-300' => $color === 'blue',
]) }}>{{ $slot }}</span>
