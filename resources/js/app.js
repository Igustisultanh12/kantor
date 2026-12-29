import '../css/app.css';
import '@fontsource-variable/geist-mono';
import '../css/nova.css';
import '../css/nova-dark-compat.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { aksesDitolak } from './Utils/dialog';
import { installGlobalPress, installClickBurst, vReveal, vLift, vPress } from './motion';

// Efek tekan bergaya spring + riak klik untuk semua tombol/tautan (Framer Motion).
installGlobalPress();
installClickBurst();

const appName = import.meta.env.VITE_APP_NAME || 'SI SINDEN - DENINTEL KODAERAL V';

// Draf form SKHPP (berisi NIK, alamat) disimpan di browser; dihapus begitu halaman tampil tanpa pengguna login
// (keluar sistem / sesi habis), supaya tidak tertinggal di komputer bersama.
const hapusDrafSaatKeluar = (page) => {
    if (page?.props?.auth?.user) return;
    try {
        Object.keys(localStorage).filter((k) => k.startsWith('skhpp-draf:')).forEach((k) => localStorage.removeItem(k));
    } catch { /* penyimpanan browser tidak tersedia */ }
};
router.on('navigate', (event) => hapusDrafSaatKeluar(event.detail.page));

// Akses ditolak saat berpindah halaman atau menekan tombol: SweetAlert di halaman yang sama, bukan jendela error.
router.on('invalid', (event) => {
    const { status, data } = event.detail.response;
    if (status !== 403) return;
    event.preventDefault();
    let pesan;
    try { pesan = (typeof data === 'string' ? JSON.parse(data) : data)?.message; } catch { /* bukan JSON */ }
    aksesDitolak(pesan || 'Anda tidak memiliki akses ke halaman atau tindakan ini.');
});

createInertiaApp({
    title: (title) => title ? `${title} - ${appName}` : appName,
    resolve: (name) => resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        hapusDrafSaatKeluar(props.initialPage);
        return createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .directive('reveal', vReveal)
            .directive('lift', vLift)
            .directive('press', vPress)
            .mount(el);
    },
    progress: {
        color: '#2563EB',
        showSpinner: false,
    },
});
