/**
 * Dukungan offline dasar (PRD §17.5): draf transaksi dan antrean media disimpan lokal, lalu disinkronkan
 * saat online. Setiap draf membawa idempotency key sehingga pengiriman ganda tidak membuat transaksi ganda.
 */
const KEY = 'hh.drafts.v1';

const read = () => {
    try {
        return JSON.parse(localStorage.getItem(KEY) || '[]');
    } catch {
        return [];
    }
};
const write = (items) => {
    try {
        localStorage.setItem(KEY, JSON.stringify(items));
    } catch {
        /* penyimpanan penuh/diblokir: abaikan, pengguna tetap bisa mengirim saat online */
    }
};

const uuid = () =>
    (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = (Math.random() * 16) | 0;
        return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
    }));

window.hhOffline = {
    queue(url, payload, householdId) {
        const items = read();
        items.push({ id: uuid(), url, payload, householdId, queuedAt: Date.now() });
        write(items);
        return items.length;
    },
    pending() {
        return read().length;
    },
    async sync() {
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        let items = read();
        const remaining = [];
        for (const item of items) {
            try {
                const res = await fetch(item.url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': token,
                        'Idempotency-Key': item.id,
                        'X-Household-Id': item.householdId,
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify(item.payload),
                });
                // 2xx dan 409 (sudah diproses) = selesai; 4xx lain = buang agar tidak macet; 5xx/jaringan = coba lagi.
                if (!(res.ok || res.status === 409 || (res.status >= 400 && res.status < 500))) remaining.push(item);
            } catch {
                remaining.push(item);
            }
        }
        write(remaining);
        window.dispatchEvent(new CustomEvent('hh:synced', { detail: { pending: remaining.length } }));
        return remaining.length;
    },
};

window.addEventListener('online', () => window.hhOffline.sync());
