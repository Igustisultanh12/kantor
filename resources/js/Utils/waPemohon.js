// Dialog nomor WhatsApp pemohon: perbaiki nomornya saja, atau simpan lalu kirim pesannya.
import axios from 'axios';
import Swal from 'sweetalert2';
import { notify } from '@/Utils/dialog';

const HASIL = {
    terkirim: ['Tracking terkirim ke WhatsApp pemohon.', 'success'],
    tidak_pasti: ['Tracking mungkin terkirim. Tanyakan ke pemohon.', 'warning'],
    gagal: ['Nomor tersimpan, tetapi WhatsApp gagal terkirim. Lihat alasannya di menu Log WhatsApp.', 'error'],
};

/** tracking: pesan posisi berkas; selain itu petunjuk unggah foto. Mengembalikan data server, atau null bila batal. */
export async function dialogWaPemohon({ url, nama, noWa, tracking }) {
    const simpan = (kirim) => async (no) => {
        try {
            return (await axios.post(url, { no_wa: no, kirim })).data;
        } catch (e) {
            const errs = e?.response?.data?.errors;
            Swal.showValidationMessage(errs ? Object.values(errs).flat().join(' ') : (e?.response?.data?.message || 'Gagal menyimpan nomor.'));
            return false;
        }
    };
    const { value, isConfirmed } = await Swal.fire({
        title: tracking ? 'Kirim tracking lewat WhatsApp' : 'Kirim permintaan foto lewat WhatsApp',
        text: tracking ? `Posisi berkas saat ini dikirim ke ${nama}.` : `Petunjuk mengunggah foto dikirim ke ${nama}.`,
        input: 'tel', inputLabel: 'Nomor WhatsApp pemohon (bisa diperbaiki)', inputValue: noWa || '', inputPlaceholder: '081234567890',
        showCancelButton: true, showDenyButton: true, returnInputValueOnDeny: true,
        confirmButtonText: 'Simpan & kirim', denyButtonText: 'Simpan nomor saja', cancelButtonText: 'Batal',
        confirmButtonColor: '#059669', denyButtonColor: '#475569',
        showLoaderOnConfirm: true, showLoaderOnDeny: true, preConfirm: simpan(true), preDeny: simpan(false),
        allowOutsideClick: () => !Swal.isLoading(),
    });
    if (!value) return null;
    if (!isConfirmed) notify('Nomor WhatsApp pemohon tersimpan.', 'success');
    else notify(...(HASIL[value.wa_hasil] || ['Petunjuk sedang dikirim ke WhatsApp pemohon.', 'success']));
    return value;
}
