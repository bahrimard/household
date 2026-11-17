// Tabel yang tidak punya pembungkus gulir dibungkus otomatis supaya tidak melebarkan halaman di layar sempit.
// Mengikuti pola responsive-table: wadah role="region" bernama, bisa difokus keyboard (tabindex=0).
const SCROLLERS = '[class*="overflow-x-"], [class*="overflow-auto"], .table-scroll';

function nameFor(table) {
    const caption = table.querySelector('caption');
    if (caption && caption.textContent.trim()) return caption.textContent.trim();
    const card = table.closest('section');
    const heading = card && card.querySelector('h2, h3');
    return heading ? `Tabel ${heading.textContent.trim()}` : 'Tabel data';
}

export function wrapTables(root = document) {
    root.querySelectorAll('table').forEach((table) => {
        if (table.closest(SCROLLERS) || table.dataset.noScroll !== undefined) return;
        const wrap = document.createElement('div');
        wrap.className = 'table-scroll';
        wrap.setAttribute('role', 'region');
        wrap.setAttribute('tabindex', '0');
        wrap.setAttribute('aria-label', nameFor(table));
        table.parentNode.insertBefore(wrap, table);
        wrap.appendChild(table);
    });
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => wrapTables());
else wrapTables();
