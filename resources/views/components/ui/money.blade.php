@props(['amount', 'currency' => 'IDR', 'signed' => false])
@php($neg = bccomp((string) $amount, '0', 4) < 0)
<span {{ $attributes->class(['tabular-nums', 'text-red-600' => $signed && $neg]) }}>{{ \App\Shared\Support\Format::money((string) $amount, $currency) }}</span>
