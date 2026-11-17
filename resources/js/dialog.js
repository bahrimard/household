// Pelengkap untuk <dialog> bawaan (lihat components/ui/dialog.blade.php).
// Semuanya progressive enhancement: tanpa skrip ini dialog tetap bisa dibuka lewat command="show-modal"
// di peramban yang mendukung Invoker Commands, dan ditutup dengan Esc atau tombol form method="dialog".

// 1. Peramban tanpa Invoker Commands: sambungkan tombol command="show-modal|close" secara manual.
if (!('commandForElement' in HTMLButtonElement.prototype)) {
    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest('button[commandfor]') : null;
        if (!button) return;
        const target = document.getElementById(button.getAttribute('commandfor'));
        if (!(target instanceof HTMLDialogElement)) return;
        const command = button.getAttribute('command');
        if (command === 'show-modal' && !target.open) target.showModal();
        if (command === 'close' && target.open) target.close();
    });
}

// 2. Peramban tanpa closedby (Safari): klik di luar kotak dialog menutupnya. Tekan dan lepas harus di luar,
//    supaya seleksi teks yang berakhir di latar tidak menutup dialog.
if (!('closedBy' in HTMLDialogElement.prototype)) {
    const outside = (event, dialog) => {
        const r = dialog.getBoundingClientRect();
        return event.clientX < r.left || event.clientX > r.right || event.clientY < r.top || event.clientY > r.bottom;
    };
    document.querySelectorAll('dialog[closedby="any"]').forEach((dialog) => {
        let pressedOutside = false;
        dialog.addEventListener('pointerdown', (e) => { pressedOutside = outside(e, dialog); });
        dialog.addEventListener('pointerup', (e) => { if (pressedOutside && outside(e, dialog)) dialog.close(); });
    });
}

// 3. Dialog yang harus terbuka lagi setelah validasi gagal (data-autoopen).
function openAuto() {
    document.querySelectorAll('dialog[data-autoopen]').forEach((dialog) => {
        if (!dialog.open) dialog.showModal();
    });
}
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', openAuto);
else openAuto();
