/*
 * Isian kode pos dua arah, diletakkan tepat setelah pilihan Negara dan sebelum pemilih wilayah.
 *
 * Jalur A (kode pos lebih dulu): saat pengguna mengetik tepat 5 digit, GET {lookupEndpoint}: semua kelurahan/desa yang
 * memakai kode pos itu. Hasilnya dikirim ke region-picker lewat `postal-code-matches`; picker mengisi otomatis tingkat
 * yang unik dan hanya menawarkan kandidat yang cocok untuk tingkat yang ambigu. Tidak ditemukan: pesan jelas, tidak ada
 * wilayah yang diubah.
 * Jalur B (wilayah lebih dulu): saat `region-village-changed` membawa kode kelurahan/desa, GET {villageEndpoint}: kode
 * pos kelurahan itu menjadi saran <datalist> (satu kode pos: terisi otomatis). Sebelum kelurahan dipilih daftarnya kosong.
 *
 * Isian tetap kolom teks biasa: nilai manual (data lama atau kode yang tak ada di referensi) selalu sah dan tidak pernah
 * ditimpa. Pencarian hanya berjalan untuk negara Indonesia (`active`) dan hanya dari ketikan pengguna, bukan dari isian
 * otomatis. Tidak berjalan saat halaman dimuat (nilai tersimpan dipertahankan).
 */
export default function postalCodeField(config = {}) {
    return {
        lookupEndpoint: config.lookupEndpoint,
        villageEndpoint: config.villageEndpoint,
        value: config.value || '',
        active: true,
        options: [],
        lastAuto: '',
        lastLookup: '',
        status: '',
        kind: 'info', // info | error
        loading: false,
        seq: 0,
        controller: null,

        setActive(country) {
            this.active = country === 'ID';
        },

        async getJson(url) {
            this.controller?.abort();
            this.controller = new AbortController();
            const res = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: this.controller.signal,
            });
            if (!res.ok) throw new Error(String(res.status));
            return res.json();
        },

        /** Dipanggil dari ketikan pengguna (event input), bukan dari isian otomatis. */
        async typed() {
            const v = this.value.trim();
            if (!this.active || !/^\d{5}$/.test(v)) {
                // Bukan 5 digit: lepaskan batasan kode pos dan bersihkan pesan lama.
                this.seq++;
                this.controller?.abort();
                this.loading = false;
                if (this.lastLookup) window.dispatchEvent(new CustomEvent('postal-code-matches', { detail: { matches: [], postal: '' } }));
                this.lastLookup = '';
                this.status = '';
                this.kind = 'info';
                return;
            }
            if (v === this.lastLookup) return;
            this.lastLookup = v;
            const ticket = ++this.seq;
            this.loading = true;
            this.kind = 'info';
            this.status = `Mencari wilayah untuk kode pos ${v}…`;
            try {
                const body = await this.getJson(this.lookupEndpoint.replace('__POSTAL__', encodeURIComponent(v)));
                if (ticket !== this.seq) return; // jawaban usang
                const list = body.data || [];
                const truncated = Boolean(body.meta && body.meta.truncated);
                if (list.length === 0) {
                    this.kind = 'error';
                    this.status = `Kode pos ${v} tidak ditemukan di data wilayah. Periksa angkanya, atau pilih wilayah di bawah lalu pilih kode posnya. Isian ini tetap boleh disimpan apa adanya.`;
                    window.dispatchEvent(new CustomEvent('postal-code-matches', { detail: { matches: [], postal: v } }));
                } else if (truncated) {
                    this.status = `Kode pos ${v} mencakup terlalu banyak kelurahan atau desa (${body.meta.total}) untuk diisi otomatis. Pilih wilayah manual di bawah.`;
                    window.dispatchEvent(new CustomEvent('postal-code-matches', { detail: { matches: [], postal: v } }));
                } else {
                    this.status = `Kode pos ${v} dipakai ${list.length} kelurahan atau desa.`;
                    window.dispatchEvent(new CustomEvent('postal-code-matches', { detail: { matches: list, postal: v } }));
                }
            } catch (e) {
                if (e.name === 'AbortError' || ticket !== this.seq) return;
                this.lastLookup = '';
                this.kind = 'error';
                this.status = 'Pencarian kode pos gagal. Periksa koneksi lalu ketik ulang kode pos, atau pilih wilayah manual.';
            } finally {
                if (ticket === this.seq) this.loading = false;
            }
        },

        /** Kelurahan/desa berubah (kosong = dibersihkan): perbarui saran kode pos. */
        async villageChanged(code) {
            const ticket = ++this.seq;
            this.options = [];
            this.controller?.abort();
            if (!this.active) return;
            if (!code) {
                if (this.value !== '' && this.value === this.lastAuto) this.value = '';
                this.lastAuto = '';
                this.loading = false;
                if (!this.lastLookup) { this.status = ''; this.kind = 'info'; } // hasil pencarian kode pos tetap tampil
                return;
            }
            this.loading = true;
            this.kind = 'info';
            this.status = 'Memuat kode pos kelurahan atau desa…';
            try {
                const list = (await this.getJson(this.villageEndpoint.replace('__CODE__', encodeURIComponent(code)))).data || [];
                if (ticket !== this.seq) return; // jawaban usang
                this.options = list;
                const auto = this.value === '' || this.value === this.lastAuto;
                if (list.length === 1) {
                    if (auto) {
                        this.value = list[0];
                        this.lastAuto = list[0];
                        this.status = `Kode pos ${list[0]} terisi otomatis dari kelurahan atau desa. Boleh diubah.`;
                    } else if (this.value === list[0]) {
                        this.status = `Kode pos ${list[0]} sesuai dengan kelurahan atau desa ini.`;
                    } else {
                        this.status = `Kode pos kelurahan atau desa ini: ${list[0]}. Isian Anda tidak diubah.`;
                    }
                } else if (list.length > 1) {
                    if (auto) { this.value = ''; this.lastAuto = ''; }
                    this.status = this.value && list.includes(this.value)
                        ? `Kode pos ${this.value} sesuai dengan kelurahan atau desa ini.`
                        : `${list.length} kode pos untuk kelurahan atau desa ini. Pilih salah satu dari daftar kode pos.`;
                } else {
                    if (auto) { this.value = ''; this.lastAuto = ''; }
                    this.status = 'Kode pos kelurahan atau desa ini belum ada di data. Isi sendiri bila Anda tahu.';
                }
            } catch (e) {
                if (e.name === 'AbortError' || ticket !== this.seq) return;
                this.status = '';
            } finally {
                if (ticket === this.seq) this.loading = false;
            }
        },
    };
}
