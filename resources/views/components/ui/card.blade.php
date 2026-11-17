@props(['title' => null, 'subtitle' => null])
<section {{ $attributes->class(['min-w-0 rounded-xl border border-zinc-200/90 bg-white p-5 shadow-[0_1px_2px_rgb(9_9_11/0.04)] sm:p-6']) }}>
    @if ($title || isset($actions))
        <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                @if ($title)<h2 class="text-[1.0625rem] font-semibold leading-snug tracking-tight text-zinc-950">{{ $title }}</h2>@endif
                @if ($subtitle)<p class="mt-0.5 text-sm text-zinc-500">{{ $subtitle }}</p>@endif
            </div>
            @isset($actions)<div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>@endisset
        </div>
    @endif
    {{ $slot }}
</section>
