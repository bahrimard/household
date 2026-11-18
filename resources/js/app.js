import Alpine from 'alpinejs';
import './offline';
import './loading';
import regionPicker from './region-picker';
import './table-scroll';
import './dialog';
import './confirm';

window.Alpine = Alpine;
Alpine.data('regionPicker', regionPicker);
Alpine.start();

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}
