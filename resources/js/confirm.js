// Konfirmasi seragam untuk aksi yang menghapus, mencabut, melepas, atau memutus.
//
// Berlaku otomatis untuk form yang:
//   - memakai onsubmit="return confirm('...')" (pesan lama dipakai ulang, confirm() bawaan peramban dimatikan),
//   - menimpa metode dengan DELETE,
//   - atau tombol kirimnya btn-danger / berlabel Hapus, Cabut, Keluarkan, Putuskan, Nonaktifkan, dst.
// Pengecualian: form di dalam <dialog> (sudah punya konfirmasi sendiri) dan form ber-atribut data-no-confirm.
// Tanpa JavaScript form tetap terkirim apa adanya (progressive enhancement); server tetap memegang otorisasi.

const DESTRUCTIVE_LABEL = /^(hapus|cabut|keluarkan|keluar|putuskan|nonaktifkan|akhiri|tolak|lepas|bersihkan|buang|singkirkan|copot|tutup akun)/i;
const NOT_DESTRUCTIVE = /^(batalkan penghapusan|batalkan)$/i;
const CONFIRM_CALL = /confirm\(\s*(['"])((?:\\.|(?!\1).)*)\1\s*\)/s;

function upgradeInlineConfirms(root = document) {
    root.querySelectorAll('form[onsubmit*="confirm("]').forEach((form) => {
        const match = form.getAttribute('onsubmit').match(CONFIRM_CALL);
        if (!match) return;
        form.dataset.confirm = match[2].replace(/\\(['"\\])/g, '$1');
        form.removeAttribute('onsubmit');
    });
}

function labelOf(submitter) {
    if (!submitter) return '';
    return (submitter.getAttribute('aria-label') || submitter.textContent || '').replace(/\s+/g, ' ').trim();
}

function needsConfirm(form, submitter) {
    if (form.dataset.noConfirm !== undefined || form.closest('dialog') || form.dataset.confirmed === '1') return false;
    if (form.dataset.confirm) return true;
    const label = labelOf(submitter);
    if (NOT_DESTRUCTIVE.test(label)) return false;
    const method = form.querySelector('input[name="_method"]');
    if (method && method.value.toUpperCase() === 'DELETE') return true;
    if (submitter && submitter.classList.contains('btn-danger')) return true;
    return DESTRUCTIVE_LABEL.test(label);
}

function openConfirm(form, submitter) {
    const label = labelOf(submitter);
    const message = form.dataset.confirm || 'Tindakan ini menghapus, mencabut, atau melepas data dan mungkin tidak bisa dibatalkan.';

    const dialog = document.createElement('dialog');
    dialog.className = 'ui-dialog';
    dialog.setAttribute('closedby', 'any');
    dialog.setAttribute('aria-labelledby', 'auto-confirm-title');
    dialog.setAttribute('aria-describedby', 'auto-confirm-text');
    dialog.innerHTML = `
        <header class="ui-dialog__head"><div class="min-w-0"><h2 id="auto-confirm-title"></h2></div></header>
        <div class="ui-dialog__body">
            <div class="flex items-start gap-3">
                <span class="confirm-mark" aria-hidden="true"><svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M12 9v4m0 4h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/></svg></span>
                <p id="auto-confirm-text" class="min-w-0 text-sm leading-relaxed text-zinc-600"></p>
            </div>
            <div class="ui-dialog__foot">
                <button type="button" class="btn btn-secondary" data-cancel autofocus>Batal</button>
                <button type="button" class="btn btn-danger" data-ok></button>
            </div>
        </div>`;
    dialog.querySelector('#auto-confirm-title').textContent = label ? `${label}?` : 'Lanjutkan tindakan ini?';
    dialog.querySelector('#auto-confirm-text').textContent = message;
    dialog.querySelector('[data-ok]').textContent = label ? `Ya, ${label.charAt(0).toLowerCase()}${label.slice(1)}` : 'Ya, lanjutkan';

    dialog.querySelector('[data-cancel]').addEventListener('click', () => dialog.close());
    dialog.querySelector('[data-ok]').addEventListener('click', () => {
        form.dataset.confirmed = '1';
        dialog.close();
        submitter ? form.requestSubmit(submitter) : form.requestSubmit();
        setTimeout(() => { delete form.dataset.confirmed; }, 0);
    });
    dialog.addEventListener('close', () => dialog.remove());
    document.body.appendChild(dialog);
    dialog.showModal();
}

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (!needsConfirm(form, event.submitter)) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    openConfirm(form, event.submitter);
}, true);

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => upgradeInlineConfirms());
else upgradeInlineConfirms();
