import Alpine from 'alpinejs';
import './offline';
import regionPicker from './region-picker';

window.Alpine = Alpine;
Alpine.data('regionPicker', regionPicker);
Alpine.start();

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}
