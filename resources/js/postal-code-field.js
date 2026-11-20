/*
 * Isian kode pos yang ikut pemilih wilayah. Mendengarkan `region-village-changed` (dikirim region-picker saat
 * pilihan berubah) lalu meminta GET {endpoint dengan __CODE__}: daftar kode pos kelurahan/desa itu.
 *  - satu kode pos: mengisi otomatis bila isian kosong atau masih berisi isian otomatis sebelumnya;
 *  - lebih dari satu: menampilkan <select> pilihan (isian manual tetap bisa diketik);
 *  - tidak ada data / gagal: isian manual biasa, tanpa galat yang mengganggu.
 * Isian yang diketik pengguna tidak pernah ditimpa. Tidak berjalan saat halaman dimuat (nilai tersimpan dipertahankan).
 */
export default function postalCodeField(config = {}) {
    return {
        endpoint: config.endpoint,
        value: config.value || '',
        options: [],
        lastAuto: '',
        status: '',
        seq: 0,

        async villageChanged(code) {
            const ticket = ++this.seq;
            this.options = [];
            if (!code) {
                this.status = '';
                return;
            }
            try {
                const res = await fetch(this.endpoint.replace('__CODE__', encodeURIComponent(code)), {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (!res.ok) throw new Error(String(res.status));
                const list = (await res.json()).data || [];
                if (ticket !== this.seq) return; // jawaban usang
                this.options = list;
                if (list.length === 1) {
                    if (this.value === '' || this.value === this.lastAuto) {
                        this.value = list[0];
                        this.lastAuto = list[0];
                        this.status = `Kode pos ${list[0]} terisi otomatis dari kelurahan atau desa. Boleh diubah.`;
                    } else {
                        this.status = `Kode pos kelurahan atau desa ini: ${list[0]}. Isian Anda tidak diubah.`;
                    }
                } else if (list.length > 1) {
                    this.status = `${list.length} kode pos untuk kelurahan atau desa ini. Pilih salah satu atau ketik sendiri.`;
                } else {
                    this.status = '';
                }
            } catch (e) {
                if (ticket === this.seq) this.status = '';
            }
        },

        choose(event) {
            const v = event.target.value;
            if (v) {
                this.value = v;
                this.lastAuto = v;
            }
        },
    };
}
