<x-layouts.app title="Rumah tangga: {{ $household->name }}" :wide="true">
    <x-ui.card title="Anggota" subtitle="Keanggotaan terpisah dari relasi keluarga dan kepemilikan aset.">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-slate-500"><tr><th scope="col" class="py-2">Nama</th><th scope="col">Peran</th><th scope="col">Bergabung</th><th scope="col"></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @foreach ($members as $m)
                    @php($role = $roleByMember[$m->id] ?? 'member')
                    <tr>
                        <td class="py-2">{{ $m->person->full_name }}@if ($m->person_id === $myPersonId) <x-ui.badge color="blue">Anda</x-ui.badge>@endif</td>
                        <td>
                            @if ($canManageMembers)
                                <form method="POST" action="{{ route('household.members.role', $m->id) }}" class="flex gap-2">
                                    @csrf @method('PUT')
                                    <select name="role_key" class="rounded-lg border-slate-300 py-1 text-sm">
                                        @foreach ($roles as $key => $label)<option value="{{ $key }}" @selected($role === $key)>{{ $label }}</option>@endforeach
                                    </select>
                                    <x-ui.button variant="secondary" class="!py-1">Simpan</x-ui.button>
                                </form>
                            @else {{ $roles[$role] ?? $role }} @endif
                        </td>
                        <td>{{ $m->joined_at->translatedFormat('d M Y') }}</td>
                        <td class="text-right">
                            @if ($canManageMembers || $m->person_id === $myPersonId)
                                <form method="POST" action="{{ route('household.members.remove', $m->id) }}" onsubmit="return confirm('Yakin?')">
                                    @csrf @method('DELETE')
                                    <button class="text-red-700 hover:underline">{{ $m->person_id === $myPersonId ? 'Keluar' : 'Keluarkan' }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </x-ui.card>

    @if ($canInvite)
        <x-ui.card title="Undang anggota">
            <form method="POST" action="{{ route('household.invitations.store') }}" class="grid gap-4 md:grid-cols-4">
                @csrf
                <x-ui.input name="email" type="email" label="Email" required />
                <x-ui.select name="role_key" label="Peran" :options="$roles" value="member" />
                <x-ui.select name="relationship" label="Relasi yang diusulkan (opsional)" :options="$relationshipOptions" placeholder="— tanpa relasi —" />
                <x-ui.select name="relationship_person_id" label="Dengan" :options="$people" placeholder="—" />
                <div class="md:col-span-4"><x-ui.button>Kirim undangan</x-ui.button></div>
            </form>

            @if (session('invitation_link'))
                <div class="mt-4 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" x-data="{ copied: false, async copy() { try { await navigator.clipboard.writeText(this.$refs.link.value); this.copied = true; setTimeout(() => this.copied = false, 2500); } catch (e) { this.$refs.link.select(); } } }">
                    <label for="invitation-link" class="font-medium">Tautan undangan (berlaku {{ \App\Modules\Family\Application\InvitationService::TTL_DAYS }} hari, hanya bisa dipakai pemilik email)</label>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <input id="invitation-link" x-ref="link" type="text" readonly value="{{ session('invitation_link') }}" class="min-w-0 flex-1" @focus="$el.select()">
                        <button type="button" class="btn btn-secondary btn-sm" @click="copy()">Salin tautan</button>
                    </div>
                    <p class="mt-2 text-xs" role="status" aria-live="polite"><span x-show="copied" x-cloak>Tautan disalin.</span></p>
                </div>
            @endif

            @if ($invitations->isNotEmpty())
                <h3 class="mt-5 text-sm font-semibold">Undangan aktif</h3>
                <ul class="mt-2 divide-y divide-slate-100 text-sm">
                    @foreach ($invitations as $inv)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span>{{ $inv->email }} · {{ $roles[$inv->role_key] ?? $inv->role_key }}
                                <x-ui.badge :color="$inv->status === 'pending' ? 'amber' : 'blue'">{{ $inv->status === 'pending' ? 'menunggu penerima' : 'menunggu persetujuan' }}</x-ui.badge>
                                <span class="text-slate-500">berlaku s.d. {{ $inv->expires_at->translatedFormat('d M') }}</span></span>
                            <span class="flex gap-3">
                                @if ($inv->status === 'awaiting_approval' && $canManageMembers)
                                    <form method="POST" action="{{ route('household.invitations.approve', $inv->id) }}">@csrf<button class="text-emerald-700 hover:underline">Setujui</button></form>
                                    <form method="POST" action="{{ route('household.invitations.reject', $inv->id) }}">@csrf<button class="text-red-700 hover:underline">Tolak</button></form>
                                @endif
                                <form method="POST" action="{{ route('household.invitations.revoke', $inv->id) }}">@csrf @method('DELETE')<button class="text-slate-500 hover:underline">Cabut</button></form>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>

        <x-ui.card title="Akun anak (dikelola wali)" subtitle="Untuk anak di bawah 18 tahun. Anda menjadi wali dan mengelola aksesnya.">
            <form method="POST" action="{{ route('household.children.store') }}" class="grid gap-4 md:grid-cols-4">
                @csrf
                <x-ui.input name="name" label="Nama anak" required />
                <x-ui.input name="email" type="email" label="Email anak" required />
                <x-ui.input name="password" type="password" label="Kata sandi awal" required />
                <x-ui.input name="birth_date" type="date" label="Tanggal lahir" required />
                <div class="md:col-span-4"><x-ui.button variant="secondary">Buat akun anak</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif

    @if ($canManage)
        <x-ui.card title="Pengaturan">
            <form method="POST" action="{{ route('household.update') }}" class="grid gap-4 md:grid-cols-2"
                  x-data="{ country: @js(old('country_code', $household->country_code)) }">
                @csrf @method('PUT')
                <x-ui.input name="name" label="Nama" :value="$household->name" required />
                @include('reference::partials.timezone-select', ['name' => 'timezone', 'label' => 'Zona waktu', 'value' => $household->timezone, 'required' => true])
                <x-ui.textarea name="description" label="Deskripsi" :value="$household->description" />
                <x-ui.select name="country_code" label="Negara" :value="$household->country_code" required :options="$countries" x-model="country" />
                <x-ui.textarea name="address" label="Alamat" :value="$household->address" help="Jalan, nomor, RT/RW." />
                <x-ui.input name="postal_code" label="Kode pos" :value="$household->postal_code" inputmode="numeric" autocomplete="postal-code" />

                @if ($regionLabel)
                    <p class="text-sm text-slate-600 md:col-span-2">Wilayah tersimpan: <strong>{{ $regionLabel }}</strong></p>
                @elseif ($household->country_code === 'ID' && ($household->state || $household->regional))
                    <p class="text-sm text-slate-600 md:col-span-2">Tercatat sebelumnya sebagai teks: <strong>{{ collect([$household->regional, $household->state])->filter()->implode(', ') }}</strong>. Pilih wilayah di bawah agar alamat terstruktur.</p>
                @endif

                <div class="contents" x-show="country === 'ID'" x-cloak>
                    @include('reference::partials.region-picker', ['value' => ['province' => $household->province_code, 'regency' => $household->regency_code, 'district' => $household->district_code, 'village' => $household->village_code]])
                </div>
                <div class="contents" x-show="country !== 'ID'" x-cloak>
                    <x-ui.input name="state" label="Provinsi / negara bagian" :value="$household->state" />
                    <x-ui.input name="regional" label="Kota / kabupaten" :value="$household->regional" />
                </div>

                <p class="text-sm text-slate-500 md:col-span-2">Mata uang dasar: <strong>{{ $household->base_currency }}</strong> (tidak dapat diubah).</p>
                <div class="md:col-span-2"><x-ui.button>Simpan</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif
</x-layouts.app>
