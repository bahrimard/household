<nav class="flex flex-wrap gap-2 text-sm" aria-label="Bagian komunikasi">
    <a href="{{ route('chat.index') }}" @class(['rounded-lg px-3 py-1.5 ring-1', 'bg-brand-600 text-white ring-brand-600' => request()->routeIs('chat.index', 'chat.show'), 'bg-white ring-slate-300 hover:bg-slate-50' => ! request()->routeIs('chat.index', 'chat.show')])>Obrolan</a>
    <a href="{{ route('notes.index') }}" @class(['rounded-lg px-3 py-1.5 ring-1', 'bg-brand-600 text-white ring-brand-600' => request()->routeIs('notes.*'), 'bg-white ring-slate-300 hover:bg-slate-50' => ! request()->routeIs('notes.*')])>Catatan rahasia</a>
    <a href="{{ route('chat.policies') }}" @class(['rounded-lg px-3 py-1.5 ring-1', 'bg-brand-600 text-white ring-brand-600' => request()->routeIs('chat.policies*'), 'bg-white ring-slate-300 hover:bg-slate-50' => ! request()->routeIs('chat.policies*')])>Obrolan anak</a>
</nav>
