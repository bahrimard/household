/*
 * Umpan balik proses untuk semua form dan navigasi.
 *
 * - Tombol kirim berubah menjadi "Memproses…" + spinner dan dikunci (aria-disabled,
 *   fokus tidak hilang) sampai halaman berganti.
 * - Pengiriman ganda dicegah (klik berulang, Enter berulang).
 * - Perubahan status diumumkan ke pembaca layar lewat live region (WCAG 4.1.3).
 * - Bilah progres tipis di atas halaman untuk submit dan perpindahan halaman.
 *
 * Opt-out: atribut data-no-loading pada <form> atau <a>. Teks khusus: data-loading-text
 * pada tombol. Form yang ditangani JS sendiri (preventDefault) otomatis dilewati.
 */

const DEFAULT_TEXT = 'Memproses…';
const ANNOUNCE = 'Sedang memproses, mohon tunggu.';
const SAFETY_MS = 60_000; // jaring pengaman bila halaman tak kunjung berganti (mis. jaringan putus)

const SPINNER = '<svg class="spinner" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
    + '<circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".3" stroke-width="3"/>'
    + '<path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>';

let progressTimer = null;
let safetyTimer = null;

function liveRegion() {
    let el = document.getElementById('live-status');
    if (!el) {
        el = document.createElement('div');
        el.id = 'live-status';
        el.className = 'sr-only';
        el.setAttribute('role', 'status');
        el.setAttribute('aria-live', 'polite');
        el.setAttribute('aria-atomic', 'true');
        document.body.appendChild(el);
    }
    return el;
}

function announce(text) {
    const el = liveRegion();
    el.textContent = '';
    window.setTimeout(() => { el.textContent = text; }, 50);
}

function progressBar() {
    let bar = document.getElementById('page-progress');
    if (!bar) {
        bar = document.createElement('div');
        bar.id = 'page-progress';
        bar.setAttribute('aria-hidden', 'true');
        document.body.appendChild(bar);
    }
    return bar;
}

function showProgress(autoHideMs = 0) {
    const bar = progressBar();
    bar.classList.remove('is-done');
    bar.style.width = '0%';
    bar.classList.add('is-active');
    requestAnimationFrame(() => requestAnimationFrame(() => { bar.style.width = '85%'; }));
    window.clearTimeout(progressTimer);
    if (autoHideMs > 0) progressTimer = window.setTimeout(hideProgress, autoHideMs);
}

function hideProgress() {
    const bar = document.getElementById('page-progress');
    if (!bar) return;
    bar.classList.remove('is-active');
    bar.style.width = '0%';
}

function submitButtons(form) {
    const own = Array.from(form.querySelectorAll('button:not([type="button"]):not([type="reset"]), input[type="submit"]'));
    const external = form.id ? Array.from(document.querySelectorAll(`[form="${CSS.escape(form.id)}"]`)) : [];
    return [...new Set([...own, ...external])].filter((b) => b.tagName === 'BUTTON' || b.type === 'submit');
}

function setBusy(button, withLabel) {
    if (button.dataset.busy === 'true') return;
    button.dataset.busy = 'true';
    button.setAttribute('aria-busy', 'true');
    button.setAttribute('aria-disabled', 'true');
    if (!withLabel || button.tagName !== 'BUTTON') return;

    button.dataset.originalHtml = button.innerHTML;
    button.style.minWidth = `${button.getBoundingClientRect().width}px`; // lebar tetap, tidak melompat
    const hasText = button.textContent.trim() !== '';
    button.innerHTML = hasText
        ? `${SPINNER}<span>${button.dataset.loadingText || DEFAULT_TEXT}</span>`
        : SPINNER; // tombol ikon saja
}

function clearBusy(button) {
    if (button.dataset.busy !== 'true') return;
    delete button.dataset.busy;
    button.removeAttribute('aria-busy');
    button.removeAttribute('aria-disabled');
    if (button.dataset.originalHtml !== undefined) {
        button.innerHTML = button.dataset.originalHtml;
        delete button.dataset.originalHtml;
    }
    button.style.minWidth = '';
}

function resetAll() {
    window.clearTimeout(safetyTimer);
    hideProgress();
    document.querySelectorAll('form[data-busy="true"]').forEach((form) => {
        delete form.dataset.busy;
        submitButtons(form).forEach(clearBusy);
    });
}

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;

    // Pengiriman ganda: tahan selama form masih diproses.
    if (form.dataset.busy === 'true') {
        event.preventDefault();
        return;
    }

    // Dilewati: dibatalkan (konfirmasi "Batal", validasi) atau ditangani JS lain.
    if (event.defaultPrevented || form.hasAttribute('data-no-loading')) return;

    // Dilewati: pengiriman yang tidak berpindah halaman. Tombol "Batal" di <dialog> memakai
    // formmethod="dialog" dan hanya menutup popup; tanpa ini tombolnya terkunci tanpa akhir.
    const submitter = event.submitter || null;
    if (form.method === 'dialog' || (submitter && submitter.formMethod === 'dialog')) return;
    if ((form.target && form.target !== '_self') || (submitter && submitter.formTarget && submitter.formTarget !== '_self')) return;

    form.dataset.busy = 'true';

    // Ditunda satu tick agar nama/nilai tombol pengirim tetap ikut terkirim.
    window.setTimeout(() => {
        submitButtons(form).forEach((button) => setBusy(button, button === submitter || (!submitter && button === submitButtons(form)[0])));
    }, 0);

    showProgress();
    announce(ANNOUNCE);
    window.clearTimeout(safetyTimer);
    safetyTimer = window.setTimeout(resetAll, SAFETY_MS);
}, false);

// Perpindahan halaman lewat tautan: hanya bilah progres (tautan tak punya state tombol).
document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (!link || link.hasAttribute('data-no-loading') || link.hasAttribute('download')) return;
    if (link.target && link.target !== '_self') return;

    let url;
    try { url = new URL(link.href, window.location.href); } catch { return; }
    if (url.origin !== window.location.origin) return;
    if (!['http:', 'https:'].includes(url.protocol)) return;
    if (url.pathname === window.location.pathname && url.search === window.location.search && url.hash) return; // lompat jangkar

    showProgress(8000); // tautan bisa berupa unduhan (halaman tidak berganti): sembunyikan otomatis
}, false);

// Kembali/maju dari cache peramban (bfcache): pulihkan tombol dan bilah.
window.addEventListener('pageshow', (event) => { if (event.persisted) resetAll(); });
