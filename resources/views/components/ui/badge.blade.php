@props(['color' => 'slate'])
<span {{ $attributes->class([
    'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium',
    'bg-slate-100 text-slate-700' => $color === 'slate',
    'bg-emerald-100 text-emerald-800' => $color === 'green',
    'bg-amber-100 text-amber-800' => $color === 'amber',
    'bg-red-100 text-red-800' => $color === 'red',
    'bg-sky-100 text-sky-800' => $color === 'blue',
]) }}>{{ $slot }}</span>
