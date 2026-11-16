@props(['title' => null, 'subtitle' => null])
<section {{ $attributes->class(['rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200']) }}>
    @if ($title || isset($actions))
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <div>
                @if ($title)<h2 class="text-base font-semibold">{{ $title }}</h2>@endif
                @if ($subtitle)<p class="text-sm text-slate-500">{{ $subtitle }}</p>@endif
            </div>
            @isset($actions)<div class="flex gap-2">{{ $actions }}</div>@endisset
        </div>
    @endif
    {{ $slot }}
</section>
