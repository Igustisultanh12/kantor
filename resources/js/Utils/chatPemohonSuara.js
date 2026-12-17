// Suara notifikasi bila pemohon mengirim pesan lewat live chat ADMINTEL, di halaman SISINDEN mana pun yang sedang dibuka.
import axios from 'axios';
import Swal from 'sweetalert2';
import { router } from '@inertiajs/vue3';
import { playNotificationSound, siapkanSuara } from '@/Utils/sound';

const JEDA_MS = 10000; // cadangan bila realtime mati
const KUNCI_TERAKHIR = 'sinden.chatPemohon.terakhir';
const KUNCI_BISU = 'sinden.chatPemohon.bisu';

const baca = (k) => { try { return localStorage.getItem(k); } catch { return null; } };
const tulis = (k, v) => { try { localStorage.setItem(k, v); } catch { /* penyimpanan browser tidak tersedia */ } };

export const suaraAktif = () => baca(KUNCI_BISU) !== '1';
export const aturSuara = (aktif) => { tulis(KUNCI_BISU, aktif ? '0' : '1'); if (aktif) playNotificationSound(); };

let pewaktu = null;
let pengguna = null;
let memeriksa = false;
let terakhir = null;

const periksa = async () => {
    if (memeriksa || !pewaktu) return;
    memeriksa = true;
    try {
        const { data } = await axios.get('/chat-pemohon/terbaru');
        // Dibaca dari penyimpanan bersama: bila beberapa tab terbuka, cukup satu yang berbunyi.
        const tersimpan = baca(KUNCI_TERAKHIR);
        const lama = tersimpan === null ? terakhir : Number(tersimpan);
        terakhir = data.id;
        tulis(KUNCI_TERAKHIR, String(data.id));
        if (lama !== null && data.id > lama) beriTahu(data);
    } catch (e) {
        // Tidak berhak (Anggota Sintel) atau sesi habis: berhenti. Gangguan jaringan: dicoba lagi.
        if ([401, 403, 419].includes(e.response?.status)) berhenti();
    } finally {
        memeriksa = false;
    }
};

const beriTahu = ({ chat, nama }) => {
    if (suaraAktif()) {
        playNotificationSound();
        setTimeout(playNotificationSound, 650);
    }
    // Jangan menutup dialog yang sedang dibuka petugas.
    if (window.location.pathname === '/chat-pemohon' || (Swal.isVisible() && !Swal.getPopup()?.classList.contains('swal2-toast'))) return;
    Swal.fire({
        toast: true, position: 'top-end', icon: 'info', timer: 8000, timerProgressBar: true,
        titleText: `Pesan baru dari ${nama || 'pemohon'}`, // titleText, bukan title: nama diketik sendiri oleh pemohon
        showConfirmButton: true, confirmButtonText: 'Buka chat', confirmButtonColor: '#2563eb',
    }).then((r) => { if (r.isConfirmed) router.visit(`/chat-pemohon?id=${chat}`); });
};

const saatRealtime = (e) => { if (e.detail.modules.includes('chatpemohon')) periksa(); };

function berhenti() {
    clearInterval(pewaktu);
    pewaktu = null;
    window.removeEventListener('sinden:realtime', saatRealtime);
}

/** Aman dipanggil di setiap halaman; hanya berjalan sekali per pengguna. */
export function mulaiSuaraChatPemohon(page) {
    const id = page?.props?.auth?.user?.id;
    if (!id || id === pengguna) return;
    berhenti();
    pengguna = id;
    siapkanSuara();
    window.addEventListener('sinden:realtime', saatRealtime);
    pewaktu = setInterval(periksa, JEDA_MS);
    periksa();
}

router.on('navigate', (ev) => {
    if (!ev?.detail?.page?.props?.auth?.user) { berhenti(); pengguna = null; }
});