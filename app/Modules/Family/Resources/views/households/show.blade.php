@php
    // Penjelasan peran bersifat ringkasan untuk membantu memilih; aturan sebenarnya ada di izin per peran (server).
    $roleMeta = [
        'owner' => ['icon' => 'crown', 'color' => 'amber', 'help' => 'Kendali penuh atas rumah tangga, termasuk mengatur pemilik lain.'],
        'admin' => ['icon' => 'shield', 'color' => 'blue', 'help' => 'Mengelola anggota, undangan, dan pengaturan rumah tangga.'],
        'member' => ['icon' => 'user', 'color' => 'green', 'help' => 'Anggota biasa yang memakai fitur rumah tangga.'],
        'child' => ['icon' => 'smile', 'color' => 'slate', 'help' => 'Anak atau tanggungan, aksesnya dibatasi.'],
        'external' => ['icon' => 'users', 'color' => 'slate', 'help' => 'Keluarga besar atau pihak luar, akses paling terbatas.'],
    ];
    $assignable = collect(array_keys($roleMeta))->filter(fn ($k) => isset($roles[$k]));
    $isOwnerViewer = ($myRole ?? null) === 'owner';
    $regionText = $regionLabel ?: ($household->country_code === 'ID' ? null : ($countries[$household->country_code] ?? $household->country_code));
@endphp
<x-layouts.app title="Rumah tangga: {{ $household->name }}" :wide="true">
    <div class="hh-layout">
    <div class="hh-main">
    {{-- Profil --}}
    <section class="hh-hero" aria-label="Profil rumah tangga">
        <span class="hh-mark" aria-hidden="true"><x-ui.icon name="home" size="h-6 w-6" /></span>
        <div class="min-w-0 flex-1">
            <p class="text-sm text-zinc-600">{{ $household->description ?: 'Belum ada deskripsi rumah tangga.' }}</p>
            @if ($myRole ?? null)<p class="mt-2 text-sm text-zinc-600">Peran Anda: <x-ui.badge :color="($roleMeta[$myRole] ?? $roleMeta['member'])['color']">{{ $roles[$myRole] ?? $myRole }}</x-ui.badge></p>@endif
        </div>
    </section>

    @if (session('invitation_link'))
        <div class="callout callout-ok" x-data="{ copied: false, async copy() { try { await navigator.clipboard.writeText(this.$refs.link.value); this.copied = true; setTimeout(() => this.copied = false, 2500); } catch (e) { this.$refs.link.select(); } } }">
            <label for="invitation-link" class="flex items-center gap-2 font-medium"><x-ui.icon name="send" size="h-4 w-4" /> Undangan dibuat. Kirim tautan ini ke penerima (berlaku {{ \App\Modules\Family\Application\InvitationService::TTL_DAYS }} hari, hanya bisa dipakai pemilik email).</label>
            <div class="mt-3 flex flex-wrap gap-2">
                <input id="invitation-link" x-ref="link" type="text" readonly value="{{ session('invitation_link') }}" class="min-w-0 flex-1" @focus="$el.select()">
                <button type="button" class="btn btn-secondary" @click="copy()"><x-ui.icon name="copy" size="h-4 w-4" /> Salin tautan</button>
            </div>
            <p class="mt-2 text-xs" role="status" aria-live="polite"><span x-show="copied" x-cloak>Tautan disalin.</span></p>
        </div>
    @endif

    {{-- Anggota --}}
    <x-ui.card title="Anggota" subtitle="Keanggotaan terpisah dari relasi keluarga dan kepemilikan aset.">

        <ul class="rows rows-members" aria-label="Daftar anggota">
            @foreach ($members as $m)
                @php
                    $role = $roleByMember[$m->id] ?? 'member';
                    $meta = $roleMeta[$role] ?? $roleMeta['member'];
                    $isMe = $m->person_id === $myPersonId;
                    $canAct = $canManageMembers && ! $isMe && ($isOwnerViewer || $role !== 'owner');
                    $name = $m->person->full_name;
                @endphp
                <li class="row">
                    <div class="row-main">
                        <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</span>
                        <div>
                            <p class="row-title">{{ $name }}@if ($isMe) <x-ui.badge color="blue">Anda</x-ui.badge>@endif</p>
                            <p class="row-meta">Bergabung {{ $m->joined_at->translatedFormat('d M Y') }}</p>
                        </div>
                    </div>

                    <div class="row-end">
                        <x-ui.badge :color="$meta['color']">{{ $roles[$role] ?? $role }}</x-ui.badge>

                        @if ($canAct)
                            <button type="button" class="icon-btn" command="show-modal" commandfor="dlg-role-{{ $m->id }}"
                                    aria-label="Ubah peran {{ $name }}" title="Ubah peran"><x-ui.icon name="pencil" /></button>
                            <button type="button" class="icon-btn icon-btn-danger" command="show-modal" commandfor="dlg-remove-{{ $m->id }}"
                                    aria-label="Keluarkan {{ $name }}" title="Keluarkan"><x-ui.icon name="user-minus" /></button>
                        @elseif ($isMe)
                            <button type="button" class="icon-btn icon-btn-danger" command="show-modal" commandfor="dlg-remove-{{ $m->id }}"
                                    aria-label="Keluar dari rumah tangga" title="Keluar"><x-ui.icon name="log-out" /></button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>

        @if ($canInvite && $invitations->isNotEmpty())
            <h3 class="mb-3 mt-8 flex items-center gap-2 text-sm font-semibold"><x-ui.icon name="mail" size="h-4 w-4" /> Undangan aktif</h3>
            <ul class="rows rows-invites" aria-label="Undangan aktif">
                @foreach ($invitations as $inv)
                    <li class="row">
                        <div class="row-main">
                            <span class="avatar" aria-hidden="true"><x-ui.icon name="mail" size="h-4 w-4" /></span>
                            <div>
                                <p class="row-title">{{ $inv->email }}</p>
                                <p class="row-meta">{{ $roles[$inv->role_key] ?? $inv->role_key }} · berlaku s.d. {{ $inv->expires_at->translatedFormat('d M') }}</p>
                            </div>
                        </div>
                        <div class="row-end">
                            <x-ui.badge :color="$inv->status === 'pending' ? 'amber' : 'blue'">{{ $inv->status === 'pending' ? 'menunggu penerima' : 'menunggu persetujuan' }}</x-ui.badge>
                            @if ($inv->status === 'awaiting_approval' && $canManageMembers)
                                <form method="POST" action="{{ route('household.invitations.approve', $inv->id) }}">@csrf
                                    <button class="icon-btn icon-btn-ok" aria-label="Setujui {{ $inv->email }}" title="Setujui"><x-ui.icon name="check" /></button>
                                </form>
                                <button type="button" class="icon-btn icon-btn-danger" command="show-modal" commandfor="dlg-reject-{{ $inv->id }}"
                                        aria-label="Tolak {{ $inv->email }}" title="Tolak"><x-ui.icon name="x" /></button>
                            @endif
                            <button type="button" class="icon-btn icon-btn-danger" command="show-modal" commandfor="dlg-revoke-{{ $inv->id }}"
                                    aria-label="Cabut undangan {{ $inv->email }}" title="Cabut undangan"><x-ui.icon name="trash" /></button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>

    {{-- Detail (hanya baca; ubah lewat halaman terpisah) --}}
    <x-ui.card title="Detail" subtitle="Identitas, alamat, dan wilayah rumah tangga.">
        @if ($canManage)
            <x-slot:actions>
                <a href="{{ route('household.edit') }}" class="btn btn-secondary"><x-ui.icon name="pencil" size="h-4 w-4" /> Ubah data</a>
            </x-slot:actions>
        @endif
        <dl class="detail-list">
            <div><dt>Nama</dt><dd>{{ $household->name }}</dd></div>
            <div><dt>Deskripsi</dt><dd @unless ($household->description) class="is-empty" @endunless>{{ $household->description ?: 'Belum diisi' }}</dd></div>
            <div><dt>Zona waktu</dt><dd>{{ $household->timezone }}</dd></div>
            <div><dt>Mata uang dasar</dt><dd>{{ $household->base_currency }} <span class="row-meta">(tidak dapat diubah)</span></dd></div>
            <div><dt>Negara</dt><dd>{{ $countries[$household->country_code] ?? $household->country_code }}</dd></div>
            <div><dt>Alamat</dt><dd @unless ($household->address) class="is-empty" @endunless>{{ $household->address ?: 'Belum diisi' }}</dd></div>
            <div><dt>Wilayah</dt><dd @unless ($regionLabel || $household->state || $household->regional) class="is-empty" @endunless>{{ $regionLabel ?: (collect([$household->regional, $household->state])->filter()->implode(', ') ?: 'Belum diisi') }}</dd></div>
            <div><dt>Kode pos</dt><dd @unless ($household->postal_code) class="is-empty" @endunless>{{ $household->postal_code ?: 'Belum diisi' }}</dd></div>
        </dl>
    </x-ui.card>
    </div>

    {{-- Panel samping: ringkasan dan aksi (di bawah konten utama pada layar sempit) --}}
    <aside class="hh-side" aria-label="Ringkasan dan aksi">
        <x-ui.card title="Ringkasan">
            <dl class="stat-grid hh-stats">
                <div class="stat"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="users" /></span><div><dt>Anggota</dt><dd>{{ $members->count() }}</dd></div></div>
                <div class="stat"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="wallet" /></span><div><dt>Mata uang</dt><dd>{{ $household->base_currency }}</dd></div></div>
                <div class="stat"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="clock" /></span><div><dt>Zona waktu</dt><dd class="hh-stat-text">{{ $household->timezone }}</dd></div></div>
                @if ($regionText)<div class="stat"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="map-pin" /></span><div><dt>Wilayah</dt><dd class="hh-stat-text">{{ $regionText }}</dd></div></div>@endif
            </dl>
        </x-ui.card>

        @if ($canInvite)
            <x-ui.card title="Aksi" subtitle="Tambah orang ke rumah tangga.">
                <div class="hh-actions">
                    <button type="button" class="btn btn-primary" command="show-modal" commandfor="dlg-invite"><x-ui.icon name="user-plus" size="h-4 w-4" /> Undang anggota</button>
                    <button type="button" class="btn btn-secondary" command="show-modal" commandfor="dlg-child"><x-ui.icon name="smile" size="h-4 w-4" /> Akun anak</button>
                </div>
            </x-ui.card>
        @endif
    </aside>
    </div>

    {{-- ===== Dialog ===== --}}

    @foreach ($members as $m)
        @php
            $role = $roleByMember[$m->id] ?? 'member';
            $isMe = $m->person_id === $myPersonId;
            $canAct = $canManageMembers && ! $isMe && ($isOwnerViewer || $role !== 'owner');
            $name = $m->person->full_name;
        @endphp

        @if ($canAct)
            <x-ui.dialog id="dlg-role-{{ $m->id }}" title="Ubah peran" subtitle="{{ $name }}"
                         x-data="{ value: '{{ $role }}', initial: '{{ $role }}' }" @close="value = initial">
                <form method="POST" action="{{ route('household.members.role', $m->id) }}">
                    @csrf @method('PUT')
                    <fieldset class="choice-list">
                        <legend class="sr-only">Pilih peran untuk {{ $name }}</legend>
                        @foreach ($assignable as $key)
                            @php($blocked = $key === 'owner' && ! $isOwnerViewer)
                            <label class="choice">
                                <input type="radio" name="role_key" value="{{ $key }}" x-model="value" @disabled($blocked)>
                                <span class="choice-title"><x-ui.icon :name="$roleMeta[$key]['icon']" size="h-4 w-4" /> {{ $roles[$key] }}@if ($key === $role) <span class="text-xs font-normal text-zinc-500">(saat ini)</span>@endif</span>
                                <span class="choice-help">{{ $blocked ? 'Hanya pemilik yang bisa menunjuk pemilik baru.' : $roleMeta[$key]['help'] }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                    <div class="ui-dialog__foot">
                        <button type="submit" formmethod="dialog" formnovalidate class="btn btn-secondary">Batal</button>
                        <button type="submit" class="btn btn-primary" :disabled="value === initial"><x-ui.icon name="check" size="h-4 w-4" /> Simpan peran</button>
                    </div>
                </form>
            </x-ui.dialog>
        @endif

        @if ($canAct)
            <x-ui.confirm id="dlg-remove-{{ $m->id }}" :action="route('household.members.remove', $m->id)" method="DELETE"
                          title="Keluarkan {{ $name }}?" confirm="Ya, keluarkan"
                          message="{{ $name }} tidak lagi bisa mengakses data rumah tangga ini. Identitas dan relasi keluarganya tetap tersimpan, dan {{ $name }} bisa bergabung lagi lewat undangan." />
        @elseif ($isMe)
            <x-ui.confirm id="dlg-remove-{{ $m->id }}" :action="route('household.members.remove', $m->id)" method="DELETE"
                          title="Keluar dari rumah tangga ini?" confirm="Ya, keluar"
                          message="Anda tidak lagi bisa mengakses data rumah tangga ini. Untuk bergabung kembali, Anda perlu diundang lagi." />
        @endif
    @endforeach

    @if ($canInvite)
        <x-ui.dialog id="dlg-invite" title="Undang anggota" subtitle="Tautan undangan hanya bisa dipakai oleh pemilik email yang diundang." :open="old('dialog') === 'invite'" class="ui-dialog-wide">
            <form method="POST" action="{{ route('household.invitations.store') }}" class="form-grid">
                @csrf
                <input type="hidden" name="dialog" value="invite">
                <x-ui.input id="invite-email" name="email" type="email" label="Email" required wrap="span-all" />
                <x-ui.select id="invite-role" name="role_key" label="Peran" :options="$roles" value="member" wrap="span-all" />
                <x-ui.select id="invite-relationship" name="relationship" label="Relasi yang diusulkan (opsional)" :options="$relationshipOptions" placeholder="— tanpa relasi —" />
                <x-ui.select id="invite-relationship-person" name="relationship_person_id" label="Dengan" :options="$people" placeholder="—" />
                <div class="ui-dialog__foot span-all">
                    <button type="submit" formmethod="dialog" formnovalidate class="btn btn-secondary">Batal</button>
                    <button type="submit" class="btn btn-primary"><x-ui.icon name="send" size="h-4 w-4" /> Kirim undangan</button>
                </div>
            </form>
        </x-ui.dialog>

        <x-ui.dialog id="dlg-child" title="Akun anak" subtitle="Untuk anak di bawah 18 tahun. Anda menjadi wali dan mengelola aksesnya." :open="old('dialog') === 'child'" class="ui-dialog-wide">
            <form method="POST" action="{{ route('household.children.store') }}" class="form-grid">
                @csrf
                <input type="hidden" name="dialog" value="child">
                <x-ui.input id="child-name" name="name" label="Nama anak" required wrap="span-all" />
                <x-ui.input id="child-email" name="email" type="email" label="Email anak" required />
                <x-ui.input id="child-birth-date" name="birth_date" type="date" label="Tanggal lahir" required />
                <x-ui.input id="child-password" name="password" type="password" label="Kata sandi awal" required wrap="span-all" />
                <div class="ui-dialog__foot span-all">
                    <button type="submit" formmethod="dialog" formnovalidate class="btn btn-secondary">Batal</button>
                    <button type="submit" class="btn btn-primary"><x-ui.icon name="user-plus" size="h-4 w-4" /> Buat akun anak</button>
                </div>
            </form>
        </x-ui.dialog>

        @foreach ($invitations as $inv)
            @if ($inv->status === 'awaiting_approval' && $canManageMembers)
                <x-ui.confirm id="dlg-reject-{{ $inv->id }}" :action="route('household.invitations.reject', $inv->id)"
                              title="Tolak undangan?" confirm="Ya, tolak"
                              message="Permintaan bergabung untuk {{ $inv->email }} ditolak dan orang itu tidak mendapat akses." />
            @endif
            <x-ui.confirm id="dlg-revoke-{{ $inv->id }}" :action="route('household.invitations.revoke', $inv->id)" method="DELETE"
                          title="Cabut undangan?" confirm="Ya, cabut"
                          message="Tautan undangan untuk {{ $inv->email }} tidak bisa dipakai lagi. Anda bisa mengundang ulang kapan saja." />
        @endforeach
    @endif
</x-layouts.app>
