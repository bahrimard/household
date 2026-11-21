import Alpine from 'alpinejs';
import './offline';
import './loading';
import regionPicker from './region-picker';
import postalCodeField from './postal-code-field';
import './table-scroll';
import './dialog';
import './confirm';

window.Alpine = Alpine;
Alpine.data('regionPicker', regionPicker);
Alpine.data('postalCodeField', postalCodeField);
Alpine.start();

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}
