/*
 * Dropdown wilayah bertingkat (provinsi → kabupaten/kota → kecamatan → kelurahan/desa) + pencarian.
 *
 * Aksesibilitas (WCAG 2.2 AA):
 * - Empat <select> asli dengan <label> terhubung: keyboard, pembaca layar, dan papan ketik seluler bekerja bawaan.
 * - Tingkat bawah dinonaktifkan sampai tingkat di atasnya dipilih, dengan teks bantuan yang menjelaskannya.
 * - Perubahan (memuat, jumlah pilihan, galat) diumumkan lewat live region; galat memakai role="alert".
 * - Hasil pencarian berupa daftar tombol biasa (bukan combobox kustom): urutan Tab wajar, Escape membersihkan.
 * Data dari GET {endpoint}?parent=<kode> atau ?q=<kata> (lihat RegionController).
 */
const LEVELS = ['province', 'regency', 'district', 'village'];
const NAMES = {
    province: 'provinsi',
    regency: 'kabupaten atau kota',
    district: 'kecamatan',
    village: 'kelurahan atau desa',
};

export default function regionPicker(config = {}) {
    return {
        endpoint: config.endpoint,
        province: config.province || '',
        regency: config.regency || '',
        district: config.district || '',
        village: config.village || '',
        lists: { province: [], regency: [], district: [], village: [] },
        loading: { province: false, regency: false, district: false, village: false },
        query: '',
        results: [],
        searched: false,
        searching: false,
        status: '',
        error: '',
        timer: null,
        seq: 0,

        async init() {
            const wanted = { province: this.province, regency: this.regency, district: this.district, village: this.village };
            await this.load('province', null);
            for (let i = 1; i < LEVELS.length; i++) {
                const parent = wanted[LEVELS[i - 1]];
                if (!parent) break;
                await this.load(LEVELS[i], parent);
            }
            // Setelah daftar termuat, pulihkan nilai awal (opsi baru ada sekarang).
            Object.assign(this, wanted);
        },

        async request(params) {
            const url = new URL(this.endpoint, window.location.origin);
            Object.entries(params).forEach(([k, v]) => url.searchParams.set(k, v));
            const res = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!res.ok) throw new Error(String(res.status));
            return (await res.json()).data;
        },

        async load(level, parentCode) {
            this.error = '';
            this.loading[level] = true;
            try {
                this.lists[level] = await this.request(parentCode ? { parent: parentCode } : {});
                this.status = `${this.lists[level].length} pilihan ${NAMES[level]} tersedia.`;
            } catch (e) {
                this.lists[level] = [];
                this.error = `Daftar ${NAMES[level]} gagal dimuat. Periksa koneksi lalu pilih tingkat di atasnya sekali lagi.`;
            } finally {
                this.loading[level] = false;
            }
        },

        async changed(level) {
            const i = LEVELS.indexOf(level);
            for (let j = i + 1; j < LEVELS.length; j++) {
                this[LEVELS[j]] = '';
                this.lists[LEVELS[j]] = [];
            }
            const next = LEVELS[i + 1];
            if (this[level] && next) await this.load(next, this[level]);
            this.announceVillage();
        },

        /** Beri tahu isian kode pos (partial postal-code-field) bahwa kelurahan/desa berubah (kosong = dibersihkan). */
        announceVillage() {
            window.dispatchEvent(new CustomEvent('region-village-changed', { detail: { code: this.village || '' } }));
        },

        disabled(level) {
            const i = LEVELS.indexOf(level);
            return this.loading[level] || (i > 0 && !this[LEVELS[i - 1]]);
        },

        scheduleSearch() {
            window.clearTimeout(this.timer);
            this.timer = window.setTimeout(() => this.search(), 300);
        },

        async search() {
            const q = this.query.trim();
            if (q.length < 2) {
                this.results = [];
                this.searched = false;
                this.status = '';
                return;
            }
            const ticket = ++this.seq;
            this.searching = true;
            this.error = '';
            try {
                const rows = await this.request({ q, limit: 15 });
                if (ticket !== this.seq) return; // jawaban usang
                this.results = rows;
                this.searched = true;
                this.status = rows.length === 0 ? 'Tidak ada wilayah yang cocok.' : `${rows.length} wilayah cocok. Pilih salah satu.`;
            } catch (e) {
                if (ticket !== this.seq) return;
                this.results = [];
                this.error = 'Pencarian wilayah gagal. Coba lagi, atau pilih manual dari daftar di bawah.';
            } finally {
                if (ticket === this.seq) this.searching = false;
            }
        },

        async pick(item) {
            const codes = item.path_codes || [];
            LEVELS.forEach((l, i) => { this[l] = ''; if (i > 0) this.lists[l] = []; });
            for (let i = 1; i < LEVELS.length; i++) {
                if (!codes[i - 1]) break;
                await this.load(LEVELS[i], codes[i - 1]);
            }
            LEVELS.forEach((l, i) => { this[l] = codes[i] || ''; });
            this.query = '';
            this.results = [];
            this.searched = false;
            this.status = `Wilayah dipilih: ${item.label}.`;
            this.announceVillage();
            const last = LEVELS[Math.min(codes.length, LEVELS.length) - 1];
            // Tombol hasil dilepas dari DOM saat daftar dikosongkan; pindahkan fokus ke tingkat terdalam setelah DOM stabil.
            this.$nextTick(() => window.setTimeout(() => this.$refs[last]?.focus(), 60));
        },

        clearSearch() {
            this.query = '';
            this.results = [];
            this.searched = false;
            this.status = '';
        },
    };
}
