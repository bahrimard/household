@props(['variant' => 'primary', 'type' => 'submit', 'size' => 'md'])
<button type="{{ $type }}" {{ $attributes->class([
    'btn',
    'btn-sm' => $size === 'sm',
    'btn-primary' => $variant === 'primary',
    'btn-secondary' => $variant === 'secondary',
    'btn-danger' => $variant === 'danger',
    'btn-ghost' => $variant === 'ghost',
]) }}>{{ $slot }}</button>
