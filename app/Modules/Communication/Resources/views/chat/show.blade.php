<x-layouts.app :title="$title">
    @include('communication::partials.tabs')

    <x-ui.card>
        <p class="mb-2 text-xs text-slate-500">Anggota: {{ implode(', ', $memberNames) }}</p>

        <div x-data='chatApp(@js($config))' x-init="start()" class="flex min-h-[60vh] flex-col">
            <div x-ref="list" class="flex-1 space-y-2 overflow-y-auto pb-2" style="max-height: 60vh" role="log" aria-live="polite" aria-label="Pesan">
                <p x-show="messages.length === 0 && !error" class="py-6 text-center text-sm text-slate-500">Belum ada pesan.</p>
                <template x-for="m in messages" :key="m.id">
                    <div :class="m.mine ? 'text-right' : 'text-left'">
                        <div class="inline-block max-w-[88%] rounded-2xl px-3 py-2 text-left text-sm" :class="m.mine ? 'bg-brand-600 text-white' : 'bg-slate-100 text-slate-900'">
                            <div class="text-xs opacity-75" x-text="m.sender_name"></div>
                            <div x-show="m.reply_to" class="mb-1 border-l-2 border-current pl-2 text-xs opacity-80" x-text="m.reply_to ? m.reply_to.snippet : ''"></div>
                            <p x-show="!m.deleted" class="whitespace-pre-wrap break-words" x-text="m.body"></p>
                            <p x-show="m.deleted" class="italic opacity-70">Pesan dihapus</p>
                            <template x-for="a in m.attachments" :key="a.id">
                                <p class="mt-1 text-xs underline" x-text="'Lampiran: ' + a.name"></p>
                            </template>
                            <div class="mt-1 text-xs opacity-70"><span x-text="time(m.created_at)"></span><span x-show="m.edited"> (diubah)</span></div>
                            <div x-show="!m.deleted" class="mt-1 flex gap-3 text-xs">
                                <button type="button" class="underline" @click="reply(m)">Balas</button>
                                <button type="button" class="underline" x-show="m.mine" @click="edit(m)">Ubah</button>
                                <button type="button" class="underline" x-show="m.mine" @click="remove(m)">Hapus</button>
                            </div>
                        </div>
                    </div>
                </template>
            </div>

            <p x-show="error" x-text="error" role="alert" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800"></p>

            <form class="mt-3 space-y-2 border-t border-slate-100 pt-3" @submit.prevent="submit()">
                <div x-show="replyTo" class="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-1 text-xs text-slate-600">
                    <span>Membalas: <span x-text="replyTo ? replyTo.snippet : ''"></span></span>
                    <button type="button" class="underline" @click="replyTo = null">Batal</button>
                </div>
                <div x-show="editing" class="flex items-center justify-between rounded-lg bg-amber-50 px-3 py-1 text-xs text-amber-900">
                    <span>Mengubah pesan</span>
                    <button type="button" class="underline" @click="cancelEdit()">Batal</button>
                </div>
                <label for="chat-body" class="sr-only">Tulis pesan</label>
                <textarea id="chat-body" x-model="body" rows="2" maxlength="4000" placeholder="Tulis pesan…"
                          class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500"
                          @keydown.enter="if (!$event.shiftKey) { $event.preventDefault(); submit(); }"></textarea>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <label class="text-xs text-slate-600" x-show="!editing">Lampiran
                        <input type="file" x-ref="file" class="block text-xs" aria-label="Lampiran">
                    </label>
                    <x-ui.button x-bind:disabled="sending">Kirim</x-ui.button>
                </div>
            </form>
        </div>
    </x-ui.card>

    @if ($isGroupAdmin && $candidates !== [])
        <x-ui.card title="Tambah anggota grup">
            <form method="POST" action="{{ route('chat.members.add', $conversation->id) }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <x-ui.select name="user_id" label="Anggota" :options="$candidates" placeholder="Pilih anggota" />
                <x-ui.button>Tambah</x-ui.button>
            </form>
        </x-ui.card>
    @endif

    @if ($conversation->type === 'group')
        <form method="POST" action="{{ route('chat.leave', $conversation->id) }}" onsubmit="return confirm('Keluar dari grup ini?')">
            @csrf
            <x-ui.button variant="secondary">Keluar dari grup</x-ui.button>
        </form>
    @endif

    <script>
        function chatApp(cfg) {
            return {
                cfg, messages: [], lastId: null, since: null, body: '', replyTo: null, editing: null,
                error: '', sending: false, timer: null,
                csrf: (document.querySelector('meta[name=csrf-token]') || {}).content || '',
                async start() {
                    await this.poll();
                    this.timer = setInterval(() => this.poll(), cfg.pollMs);
                },
                async poll() {
                    if (document.hidden && this.lastId !== null) return;
                    const p = new URLSearchParams();
                    if (this.lastId) p.set('after', this.lastId);
                    if (this.since) p.set('since', this.since);
                    let r;
                    try { r = await fetch(cfg.messagesUrl + '?' + p.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); }
                    catch (e) { return; }
                    if (!r.ok) {
                        if (r.status === 403 || r.status === 404) { this.error = 'Anda tidak lagi memiliki akses ke percakapan ini.'; clearInterval(this.timer); }
                        return;
                    }
                    const d = await r.json();
                    this.since = d.server_time;
                    const hadNew = d.messages.length > 0;
                    d.messages.forEach(m => this.merge(m));
                    d.updated.forEach(m => this.merge(m));
                    if (hadNew) {
                        this.lastId = d.messages[d.messages.length - 1].id;
                        this.markRead();
                        this.$nextTick(() => { this.$refs.list.scrollTop = this.$refs.list.scrollHeight; });
                    }
                },
                merge(m) {
                    const i = this.messages.findIndex(x => x.id === m.id);
                    if (i >= 0) this.messages.splice(i, 1, m); else this.messages.push(m);
                },
                markRead() {
                    fetch(cfg.readUrl, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.csrf }, credentials: 'same-origin' });
                },
                time(iso) {
                    if (!iso) return '';
                    return new Date(iso).toLocaleString('id-ID', { hour: '2-digit', minute: '2-digit', day: '2-digit', month: 'short' });
                },
                reply(m) { this.replyTo = { id: m.id, snippet: (m.body || '').slice(0, 80) }; this.editing = null; },
                edit(m) { this.editing = m; this.replyTo = null; this.body = m.body; },
                cancelEdit() { this.editing = null; this.body = ''; },
                async remove(m) {
                    if (!confirm('Hapus pesan ini?')) return;
                    const r = await fetch(cfg.baseUrl + '/messages/' + m.id, { method: 'DELETE', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.csrf }, credentials: 'same-origin' });
                    if (r.ok) { m.deleted = true; m.body = null; this.merge(m); } else { this.error = 'Gagal menghapus pesan.'; }
                },
                async submit() {
                    const text = this.body.trim();
                    const file = this.$refs.file ? this.$refs.file.files[0] : null;
                    if (this.sending || (!text && !file)) return;
                    this.sending = true; this.error = '';
                    try {
                        let r;
                        if (this.editing) {
                            r = await fetch(cfg.baseUrl + '/messages/' + this.editing.id, {
                                method: 'PUT', credentials: 'same-origin',
                                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf },
                                body: JSON.stringify({ body: text }),
                            });
                        } else {
                            const fd = new FormData();
                            fd.append('body', text);
                            if (this.replyTo) fd.append('reply_to_id', this.replyTo.id);
                            if (file) fd.append('attachment', file);
                            r = await fetch(cfg.sendUrl, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.csrf }, body: fd });
                        }
                        if (!r.ok) {
                            const err = await r.json().catch(() => ({}));
                            this.error = err.message || 'Pesan gagal dikirim.';
                        } else {
                            this.body = ''; this.replyTo = null; this.editing = null;
                            if (this.$refs.file) this.$refs.file.value = '';
                            await this.poll();
                        }
                    } finally { this.sending = false; }
                },
            };
        }
    </script>
</x-layouts.app>
