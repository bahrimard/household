@props(['title' => null, 'subtitle' => null])
<section {{ $attributes->class(['rounded-md border border-slate-200 bg-white p-5 sm:p-6']) }}>
    @if ($title || isset($actions))
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div>
                @if ($title)<h2 class="text-base font-semibold text-slate-900">{{ $title }}</h2>@endif
                @if ($subtitle)<p class="mt-0.5 text-sm text-slate-600">{{ $subtitle }}</p>@endif
            </div>
            @isset($actions)<div class="flex flex-wrap gap-2">{{ $actions }}</div>@endisset
        </div>
    @endif
    {{ $slot }}
</section>
