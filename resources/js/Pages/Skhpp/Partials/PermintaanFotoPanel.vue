<script setup>
// Panel petugas: permintaan pas foto SKHPP yang diunggah pemohon lewat QR/link sekali pakai.
// Pembaruan tanpa refresh: dengarkan sinyal realtime "skhpp" (resources/js/Utils/realtime.js),
// dengan cadangan cek berkala selama jendela QR menunggu foto.
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import QrcodeVue from 'qrcode.vue';
import Swal from 'sweetalert2';
import { ask, notify } from '@/Utils/dialog';
import { JENIS_IDENTITAS } from '@/Utils/skhppIdentitas';

const props = defineProps({
    items: { type: Array, default: () => [] },
    // { dinas: { kode, nama, jenis: [{id, name}] }, perusahaan: {...} } — sama dengan form SKHPP
    agendaSurat: { type: Object, default: () => ({}) },
});

const CEK_BERKALA_MS = 10000;

const muatUlangDaftar = () => router.reload({ only: ['permintaanFoto'], preserveScroll: true, preserveState: true });
const pesanGagal = (e, cadangan) => {
    const errs = e?.response?.data?.errors;
    return errs ? Object.values(errs).flat().join(' ') : (e?.response?.data?.message || cadangan);
};
const tanggalJam = (iso) => iso ? new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '-';

// ---------- Buat permintaan baru ----------
const kosong = () => ({ nama: '', jenis_identitas: 'NRP', nomor_identitas: '', tanggal_lahir: '', no_wa: '', pengantar_dari: '', pengantar_nomor: '', pengantar_tanggal: '', kegiatan: '', is_pernikahan: false, format: 'dinas', letter_sub_category_id: '' });
const formBaru = reactive(kosong());
const agendaBaru = computed(() => props.agendaSurat[formBaru.format] || { kode: '', nama: '', jenis: [] });
// Jenis surat milik format lain tidak berlaku lagi saat format diganti.
const pilihFormatBaru = (nilai) => {
    if (formBaru.format !== nilai) formBaru.letter_sub_category_id = '';
    if (!formBaru.nomor_identitas) formBaru.jenis_identitas = nilai === 'perusahaan' ? 'NIK' : 'NRP';
    formBaru.format = nilai;
};
const errorsBaru = ref({});
const bukaBaru = ref(false);
const menyimpan = ref(false);

const mulaiBaru = () => { Object.assign(formBaru, kosong()); errorsBaru.value = {}; bukaBaru.value = true; };

const simpanBaru = async () => {
    menyimpan.value = true;
    errorsBaru.value = {};
    try {
        const { data } = await axios.post(route('skhpp.photo-requests.store'), { ...formBaru, letter_sub_category_id: formBaru.letter_sub_category_id || null });
        bukaBaru.value = false;
        tampilkanQr(data);
        muatUlangDaftar();
    } catch (e) {
        if (e?.response?.status === 422) errorsBaru.value = e.response.data.errors || {};
        else notify(pesanGagal(e, 'Gagal membuat permintaan foto.'), 'error');
    } finally {
        menyimpan.value = false;
    }
};

// ---------- Jendela QR (status diperbarui tanpa refresh) ----------
const qr = ref(null); // data permintaan (toPetugasArray)
let timer = null;

const muatStatus = async () => {
    if (!qr.value) return;
    try {
        const { data } = await axios.get(route('skhpp.photo-requests.show', qr.value.id));
        const baruDiterima = qr.value.status !== 'foto_diterima' && data.status === 'foto_diterima';
        qr.value = data;
        if (baruDiterima) { berhentiMenunggu(); muatUlangDaftar(); }
        // Ditutup petugas lain (dibatalkan / sudah jadi SKHPP) saat jendela terbuka: berhenti cek, tampilkan "tidak berlaku".
        if (!['menunggu_foto', 'foto_diterima'].includes(data.status)) { berhentiMenunggu(); muatUlangDaftar(); }
    } catch { /* jaringan: dicoba lagi pada sinyal/cek berikutnya */ }
};

const saatRealtime = (e) => { if (e?.detail?.modules?.includes('skhpp')) muatStatus(); };

const mulaiMenunggu = () => {
    berhentiMenunggu();
    window.addEventListener('sinden:realtime', saatRealtime);
    timer = setInterval(muatStatus, CEK_BERKALA_MS);
};
const berhentiMenunggu = () => {
    window.removeEventListener('sinden:realtime', saatRealtime);
    clearInterval(timer);
    timer = null;
};

// Cadangan bila realtime mati: selama ada permintaan menunggu foto, daftar dicek berkala walau jendela QR tertutup.
let timerDaftar = null;
watch(() => props.items.some((i) => i.status === 'menunggu_foto'), (menunggu) => {
    clearInterval(timerDaftar);
    timerDaftar = menunggu ? setInterval(() => { if (!document.hidden && !qr.value) muatUlangDaftar(); }, CEK_BERKALA_MS) : null;
}, { immediate: true });
onBeforeUnmount(() => clearInterval(timerDaftar));

const tampilkanQr = (item) => {
    qr.value = item;
    if (item.status === 'menunggu_foto') mulaiMenunggu();
};
const tutupQr = () => { berhentiMenunggu(); qr.value = null; };
onBeforeUnmount(berhentiMenunggu);

const tersalin = ref(false);
const salinLink = async () => {
    try {
        await navigator.clipboard.writeText(qr.value.link);
        tersalin.value = true;
        setTimeout(() => { tersalin.value = false; }, 2000);
    } catch {
        notify('Tidak bisa menyalin otomatis. Salin link secara manual.', 'warning');
    }
};

// ---------- Aksi per permintaan ----------
const linkBaru = async (item) => {
    const lanjut = await ask(item.status === 'foto_diterima'
        ? 'Buat link baru? Foto yang sudah masuk akan diganti oleh foto dari link baru, dan link lama tidak berlaku lagi.'
        : 'Buat link baru? Link lama langsung tidak berlaku.', { confirmText: 'Buat link baru', danger: false });
    if (!lanjut) return;
    try {
        const { data } = await axios.post(route('skhpp.photo-requests.relink', item.id));
        tampilkanQr(data);
        muatUlangDaftar();
    } catch (e) {
        notify(pesanGagal(e, 'Gagal membuat link baru.'), 'error');
    }
};

// Foto kurang pas: hapus foto di server, kembali menunggu foto, dan tampilkan QR baru.
const fotoUlang = async (item) => {
    if (!await ask(`Minta foto ulang untuk ${item.nama}? Foto yang sudah masuk akan dihapus dari server dan QR/link baru dibuat.`, { confirmText: 'Hapus foto & buat QR baru', danger: true })) return;
    try {
        const { data } = await axios.post(route('skhpp.photo-requests.again', item.id));
        tampilkanQr(data);
        muatUlangDaftar();
    } catch (e) {
        notify(pesanGagal(e, 'Gagal meminta foto ulang.'), 'error');
    }
};

const unggahUntuk = ref(null);
const unggahFoto = reactive({ foto_1: null, foto_2: null });
const errorsUnggah = ref({});
const mengunggah = ref(false);
const mulaiUnggah = (item) => { unggahUntuk.value = item; unggahFoto.foto_1 = null; unggahFoto.foto_2 = null; errorsUnggah.value = {}; };
const kirimUnggah = async () => {
    const fd = new FormData();
    if (unggahFoto.foto_1) fd.append('foto_1', unggahFoto.foto_1);
    if (unggahFoto.foto_2) fd.append('foto_2', unggahFoto.foto_2);
    mengunggah.value = true;
    errorsUnggah.value = {};
    try {
        await axios.post(route('skhpp.photo-requests.upload', unggahUntuk.value.id), fd);
        unggahUntuk.value = null;
        muatUlangDaftar();
    } catch (e) {
        if (e?.response?.status === 422 && e.response.data.errors) errorsUnggah.value = e.response.data.errors;
        else notify(pesanGagal(e, 'Gagal mengunggah foto.'), 'error');
    } finally {
        mengunggah.value = false;
    }
};

const batalkan = async (item) => {
    if (!await ask(`Batalkan permintaan foto atas nama ${item.nama}? Foto yang sudah masuk akan dihapus.`, { confirmText: 'Batalkan permintaan' })) return;
    try {
        await axios.delete(route('skhpp.photo-requests.destroy', item.id));
        muatUlangDaftar();
    } catch (e) {
        notify(pesanGagal(e, 'Gagal membatalkan permintaan.'), 'error');
    }
};

// ---------- WhatsApp petunjuk ke pemohon ----------
const STATUS_WA = {
    mengirim: ['WhatsApp sedang dikirim…', 'text-slate-500'],
    terkirim: ['Petunjuk terkirim ke WhatsApp pemohon', 'text-emerald-700'],
    tidak_pasti: ['WhatsApp mungkin terkirim. Tanyakan ke pemohon', 'text-amber-700'],
    gagal: ['WhatsApp gagal terkirim', 'text-rose-700'],
};
const statusWa = (item) => STATUS_WA[item.wa_status] || ['WhatsApp belum dikirim', 'text-slate-500'];
const kirimWa = async (item) => {
    const { value } = await Swal.fire({
        title: 'Kirim petunjuk lewat WhatsApp', text: `Petunjuk mengunggah foto dikirim ke ${item.nama}.`,
        input: 'tel', inputLabel: 'Nomor WhatsApp pemohon', inputValue: item.no_wa || '', inputPlaceholder: '081234567890', showCancelButton: true,
        confirmButtonText: 'Kirim', cancelButtonText: 'Batal', confirmButtonColor: '#059669', showLoaderOnConfirm: true,
        preConfirm: async (no) => {
            try {
                return (await axios.post(route('skhpp.photo-requests.wa', item.id), { no_wa: no })).data;
            } catch (e) {
                return Swal.showValidationMessage(pesanGagal(e, 'Gagal mengirim WhatsApp.'));
            }
        },
    });
    if (!value) return;
    if (qr.value?.id === value.id) qr.value = value;
    notify('Petunjuk sedang dikirim ke WhatsApp pemohon.', 'success');
    muatUlangDaftar();
};

// Pemohon yang terlalu banyak salah mengisi nomor/tanggal lahir di ADMINTEL terkunci sementara.
const bukaKunci = async () => {
    const { value: nomor } = await Swal.fire({
        title: 'Buka kunci pemohon',
        text: 'Untuk pemohon yang terkunci karena terlalu banyak salah mengisi nomor atau tanggal lahir di ADMINTEL.',
        input: 'text', inputPlaceholder: 'NIK / NRP / NIP / NIM', showCancelButton: true,
        confirmButtonText: 'Buka kunci', cancelButtonText: 'Batal', confirmButtonColor: '#059669',
        inputValidator: (v) => (v.trim() ? undefined : 'Isi nomor identitas pemohon.'),
    });
    if (!nomor) return;
    try {
        await axios.post(route('skhpp.pemohon.buka-kunci'), { nomor: nomor.trim() });
        notify('Kunci dibuka. Pemohon bisa mencoba masuk lagi.', 'success');
    } catch (e) {
        notify(pesanGagal(e, 'Gagal membuka kunci.'), 'error');
    }
};

const lanjutkan = (item) => router.visit(route('skhpp.create', { permintaan: item.id }));

const labelStatus = (item) => item.status === 'foto_diterima' ? 'Foto diterima' : (item.link_kedaluwarsa ? 'Link kedaluwarsa' : 'Menunggu foto');
const warnaStatus = (item) => item.status === 'foto_diterima'
    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
    : (item.link_kedaluwarsa ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-amber-50 text-amber-700 border-amber-200');

const masukan = 'w-full text-xs font-semibold px-4 py-2.5 rounded-xl border-slate-200 focus:border-emerald-500 focus:ring-emerald-500';
const labelKecil = 'block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1.5';
const tombolKecil = 'h-8 px-2.5 rounded-lg text-xs font-medium transition cursor-pointer';
const adaItem = computed(() => props.items.length > 0);
</script>

<template>
    <div class="bg-white p-5 rounded-2xl sm:rounded-3xl shadow-xs border border-[#E2E8F0] space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 class="text-base font-bold text-slate-900">Foto dari pemohon</h2>
                <p class="text-xs text-slate-500">Isi data singkat, tunjukkan QR ke pemohon, lalu foto masuk ke sini tanpa perlu memuat ulang halaman.</p>
            </div>
            <div class="flex flex-wrap gap-2 sm:shrink-0 sm:justify-end">
            <button type="button" @click="bukaKunci" class="inline-flex items-center h-10 px-4 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-sm font-semibold transition cursor-pointer">Buka kunci pemohon</button>
            <button type="button" @click="mulaiBaru" class="inline-flex items-center gap-1.5 h-10 px-4 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold transition cursor-pointer">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h2m4 0v6m-4 0h4"></path></svg>
                SKHPP baru (foto dari pemohon)
            </button>
            </div>
        </div>

        <div v-if="adaItem" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
            <div v-for="item in items" :key="item.id" class="p-4 rounded-2xl border border-slate-200 space-y-3">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-slate-900 truncate">{{ item.nama }}</p>
                        <p class="text-[11px] text-slate-500 truncate">{{ [item.pengantar_dari, item.pengantar_nomor].filter(Boolean).join(' · ') || 'Data surat belum diisi' }}</p>
                    </div>
                    <span class="shrink-0 px-2 py-0.5 rounded-full border text-[11px] font-semibold" :class="warnaStatus(item)">{{ labelStatus(item) }}</span>
                </div>
                <p v-if="item.status === 'menunggu_foto'" class="text-[11px] font-semibold" :class="statusWa(item)[1]">{{ statusWa(item)[0] }}</p>
                <div v-if="item.foto_1_url" class="flex gap-2">
                    <img :src="item.foto_1_url" :alt="`${item.label_foto.foto_1} ${item.nama}`" class="w-16 h-20 object-cover rounded-lg border border-slate-200" />
                    <img v-if="item.foto_2_url" :src="item.foto_2_url" :alt="`${item.label_foto.foto_2} ${item.nama}`" class="w-16 h-20 object-cover rounded-lg border border-slate-200" />
                </div>
                <div class="flex flex-wrap gap-1.5">
                    <button v-if="item.link" type="button" @click="tampilkanQr(item)" :class="tombolKecil" class="border border-slate-200 bg-white hover:bg-slate-50 text-slate-700">Tampilkan QR</button>
                    <button v-if="item.status === 'foto_diterima'" type="button" @click="fotoUlang(item)" :class="tombolKecil" class="bg-amber-50 hover:bg-amber-100 text-amber-700">Minta foto ulang</button>
                    <button v-else type="button" @click="linkBaru(item)" :class="tombolKecil" class="border border-slate-200 bg-white hover:bg-slate-50 text-slate-700">Buat link baru</button>
                    <button v-if="item.status === 'menunggu_foto'" type="button" @click="kirimWa(item)" :class="tombolKecil" class="border border-slate-200 bg-white hover:bg-slate-50 text-slate-700">Kirim WA</button>
                    <button type="button" @click="mulaiUnggah(item)" :class="tombolKecil" class="border border-slate-200 bg-white hover:bg-slate-50 text-slate-700">{{ item.status === 'foto_diterima' ? 'Unggah ulang (petugas)' : 'Unggah foto sendiri' }}</button>
                    <button type="button" @click="lanjutkan(item)" :class="tombolKecil" class="bg-blue-600 hover:bg-blue-700 text-white">Lanjutkan ke SKHPP</button>
                    <button type="button" @click="batalkan(item)" :class="tombolKecil" class="text-rose-600 hover:bg-rose-50">Batalkan</button>
                </div>
            </div>
        </div>

        <!-- Dialog di-teleport ke body: induk layout membuat posisi fixed terpotong di dalam kartu -->
        <Teleport to="body">
        <!-- Dialog: buat permintaan -->
        <div v-if="bukaBaru" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/50" role="dialog" aria-modal="true" aria-labelledby="judul-permintaan-baru" @keydown.esc="bukaBaru = false">
            <form @submit.prevent="simpanBaru" class="w-full max-w-lg bg-white rounded-3xl p-6 space-y-4 shadow-xl max-h-[90vh] overflow-y-auto">
                <h3 id="judul-permintaan-baru" class="text-base font-black text-slate-900 uppercase tracking-tight">SKHPP Baru: foto dari pemohon</h3>
                <div>
                    <span :class="labelKecil">Format SKHPP</span>
                    <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Format SKHPP">
                        <button v-for="f in [{ v: 'dinas', t: 'SKHPP-D (Dinas)' }, { v: 'perusahaan', t: 'SKHPP-P (Mitra Kerja)' }]" :key="f.v" type="button"
                            role="radio" :aria-checked="formBaru.format === f.v" @click="pilihFormatBaru(f.v)"
                            class="px-3 py-2.5 rounded-xl border text-xs font-bold transition"
                            :class="formBaru.format === f.v ? 'bg-emerald-50 border-emerald-500 text-emerald-700' : 'border-slate-200 text-slate-600 hover:bg-slate-50'">{{ f.t }}</button>
                    </div>
                </div>
                <div>
                    <label for="pf-jenis" :class="labelKecil">Jenis surat ({{ agendaBaru.nama || agendaBaru.kode }})</label>
                    <select id="pf-jenis" v-model="formBaru.letter_sub_category_id" :class="masukan">
                        <option value="">Belum dipilih (bisa dipilih nanti di form SKHPP)</option>
                        <option v-for="j in agendaBaru.jenis" :key="j.id" :value="j.id">{{ j.name }}</option>
                    </select>
                    <p v-if="errorsBaru.letter_sub_category_id" class="mt-1 text-xs text-rose-600">{{ errorsBaru.letter_sub_category_id[0] }}</p>
                </div>
                <div>
                    <label for="pf-nama" :class="labelKecil">Nama pemohon</label>
                    <input id="pf-nama" v-model="formBaru.nama" type="text" required :class="masukan" />
                    <p v-if="errorsBaru.nama" class="mt-1 text-xs text-rose-600">{{ errorsBaru.nama[0] }}</p>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label for="pf-jenis-id" :class="labelKecil">Jenis identitas</label>
                        <select id="pf-jenis-id" v-model="formBaru.jenis_identitas" :class="masukan">
                            <option v-for="j in JENIS_IDENTITAS" :key="j" :value="j">{{ j }}</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label for="pf-nomor-id" :class="labelKecil">Nomor {{ formBaru.jenis_identitas }}</label>
                        <input id="pf-nomor-id" v-model="formBaru.nomor_identitas" type="text" required maxlength="50" autocomplete="off" :class="masukan" />
                        <p v-if="errorsBaru.nomor_identitas" class="mt-1 text-xs text-rose-600">{{ errorsBaru.nomor_identitas[0] }}</p>
                    </div>
                </div>
                <div>
                    <label for="pf-lahir" :class="labelKecil">Tanggal lahir pemohon</label>
                    <input id="pf-lahir" v-model="formBaru.tanggal_lahir" type="date" required :class="masukan" />
                    <p v-if="errorsBaru.tanggal_lahir" class="mt-1 text-xs text-rose-600">{{ errorsBaru.tanggal_lahir[0] }}</p>
                    <p class="mt-1 text-[11px] text-slate-500">Nomor identitas dan tanggal lahir dipakai pemohon untuk masuk ke ADMINTEL. Pastikan sesuai kartu identitas.</p>
                </div>
                <div>
                    <label for="pf-wa" :class="labelKecil">WhatsApp pemohon</label>
                    <input id="pf-wa" v-model="formBaru.no_wa" type="tel" inputmode="tel" maxlength="25" placeholder="081234567890" autocomplete="off" :class="masukan" />
                    <p v-if="errorsBaru.no_wa" class="mt-1 text-xs text-rose-600">{{ errorsBaru.no_wa[0] }}</p>
                    <p class="mt-1 text-[11px] text-slate-500">Petunjuk mengunggah foto langsung dikirim ke nomor ini. Bila kosong, tunjukkan QR atau kirim link sendiri.</p>
                </div>
                <p class="text-[11px] text-slate-500">Data surat di bawah boleh dikosongkan dan diisi petugas nanti di form SKHPP.</p>
                <div>
                    <label for="pf-dari" :class="labelKecil">Surat dari</label>
                    <input id="pf-dari" v-model="formBaru.pengantar_dari" type="text" placeholder="Contoh: Dandenma Kodaeral V" :class="masukan" />
                    <p v-if="errorsBaru.pengantar_dari" class="mt-1 text-xs text-rose-600">{{ errorsBaru.pengantar_dari[0] }}</p>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="pf-nomor" :class="labelKecil">Nomor surat</label>
                        <input id="pf-nomor" v-model="formBaru.pengantar_nomor" type="text" :class="masukan" />
                        <p v-if="errorsBaru.pengantar_nomor" class="mt-1 text-xs text-rose-600">{{ errorsBaru.pengantar_nomor[0] }}</p>
                    </div>
                    <div>
                        <label for="pf-tanggal" :class="labelKecil">Tanggal surat</label>
                        <input id="pf-tanggal" v-model="formBaru.pengantar_tanggal" type="date" :class="masukan" />
                        <p v-if="errorsBaru.pengantar_tanggal" class="mt-1 text-xs text-rose-600">{{ errorsBaru.pengantar_tanggal[0] }}</p>
                    </div>
                </div>
                <div>
                    <label for="pf-kegiatan" :class="labelKecil">Peruntukan (kegiatan)</label>
                    <input id="pf-kegiatan" v-model="formBaru.kegiatan" type="text" placeholder="Contoh: Seleksi Diktukpa LVI/56 TA. 2026" :class="masukan" />
                    <p v-if="errorsBaru.kegiatan" class="mt-1 text-xs text-rose-600">{{ errorsBaru.kegiatan[0] }}</p>
                </div>
                <label class="flex items-center gap-2 text-xs font-semibold text-slate-700">
                    <input v-model="formBaru.is_pernikahan" type="checkbox" class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500" />
                    SKHPP pernikahan (2 foto: calon suami & calon istri)
                </label>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="bukaBaru = false" class="px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold uppercase rounded-2xl">Batal</button>
                    <button type="submit" :disabled="menyimpan" class="px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black uppercase rounded-2xl disabled:opacity-50">{{ menyimpan ? 'Menyimpan…' : 'Buat QR' }}</button>
                </div>
            </form>
        </div>

        <!-- Dialog: QR -->
        <div v-if="qr" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/50" role="dialog" aria-modal="true" aria-labelledby="judul-qr" @keydown.esc="tutupQr">
            <div class="w-full max-w-md bg-white rounded-3xl p-6 space-y-4 shadow-xl text-center">
                <h3 id="judul-qr" class="text-base font-black text-slate-900 uppercase tracking-tight">{{ qr.nama }}</h3>

                <template v-if="qr.status === 'foto_diterima'">
                    <p class="inline-block px-3 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-xs font-black uppercase">Foto diterima</p>
                    <div class="flex justify-center gap-3">
                        <img :src="qr.foto_1_url" :alt="qr.label_foto.foto_1" class="w-32 h-40 object-cover rounded-xl border border-slate-200" />
                        <img v-if="qr.foto_2_url" :src="qr.foto_2_url" :alt="qr.label_foto.foto_2" class="w-32 h-40 object-cover rounded-xl border border-slate-200" />
                    </div>
                    <div class="flex justify-center gap-2">
                        <button type="button" @click="tutupQr" class="px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold uppercase rounded-2xl">Tutup</button>
                        <button type="button" @click="fotoUlang(qr)" class="px-5 py-2.5 bg-amber-50 hover:bg-amber-100 text-amber-700 text-xs font-black uppercase rounded-2xl">Minta foto ulang</button>
                        <button type="button" @click="lanjutkan(qr)" class="px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black uppercase rounded-2xl">Lanjutkan ke SKHPP</button>
                    </div>
                </template>

                <template v-else-if="qr.link">
                    <p class="text-xs text-slate-500">Minta pemohon memindai QR ini dengan kamera HP, atau kirimkan link-nya. Link hanya bisa dipakai sekali.</p>
                    <div class="inline-block p-3 bg-white border-4 border-slate-900 rounded-2xl">
                        <qrcode-vue :value="qr.link" :size="220" level="M" />
                    </div>
                    <p class="text-[11px] text-slate-500 break-all">{{ qr.link }}</p>
                    <p class="text-xs font-semibold" :class="statusWa(qr)[1]" role="status">{{ statusWa(qr)[0] }} <button type="button" class="underline" @click="kirimWa(qr)">{{ qr.wa_status ? 'Kirim ulang' : 'Kirim sekarang' }}</button></p>
                    <p class="text-[11px] text-slate-400">Berlaku sampai {{ tanggalJam(qr.expires_at) }} · Menunggu foto…</p>
                    <div class="flex justify-center gap-2">
                        <button type="button" @click="salinLink" class="px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white text-xs font-black uppercase rounded-2xl">{{ tersalin ? 'Tersalin' : 'Salin link' }}</button>
                        <button type="button" @click="tutupQr" class="px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold uppercase rounded-2xl">Tutup</button>
                    </div>
                </template>

                <template v-else>
                    <p class="text-xs text-slate-500">{{ qr.status === 'batal' ? 'Permintaan ini sudah dibatalkan.'
                        : qr.status === 'selesai' ? 'Permintaan ini sudah dilanjutkan menjadi SKHPP.'
                        : 'Link sudah tidak berlaku. Buat link baru dari daftar permintaan.' }}</p>
                    <button type="button" @click="tutupQr" class="px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold uppercase rounded-2xl">Tutup</button>
                </template>
            </div>
        </div>

        <!-- Dialog: unggah foto oleh petugas -->
        <div v-if="unggahUntuk" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/50" role="dialog" aria-modal="true" aria-labelledby="judul-unggah" @keydown.esc="unggahUntuk = null">
            <form @submit.prevent="kirimUnggah" class="w-full max-w-md bg-white rounded-3xl p-6 space-y-4 shadow-xl">
                <h3 id="judul-unggah" class="text-base font-black text-slate-900 uppercase tracking-tight">Unggah foto: {{ unggahUntuk.nama }}</h3>
                <div>
                    <label for="pu-foto1" :class="labelKecil">{{ unggahUntuk.label_foto.foto_1 }}</label>
                    <input id="pu-foto1" type="file" accept="image/jpeg,image/png" required @change="unggahFoto.foto_1 = $event.target.files[0] || null" class="block w-full text-xs text-slate-500" />
                    <p v-if="errorsUnggah.foto_1" class="mt-1 text-xs text-rose-600">{{ errorsUnggah.foto_1[0] }}</p>
                </div>
                <div v-if="unggahUntuk.label_foto.foto_2">
                    <label for="pu-foto2" :class="labelKecil">{{ unggahUntuk.label_foto.foto_2 }}</label>
                    <input id="pu-foto2" type="file" accept="image/jpeg,image/png" required @change="unggahFoto.foto_2 = $event.target.files[0] || null" class="block w-full text-xs text-slate-500" />
                    <p v-if="errorsUnggah.foto_2" class="mt-1 text-xs text-rose-600">{{ errorsUnggah.foto_2[0] }}</p>
                </div>
                <p class="text-[11px] text-slate-500">Link QR untuk permintaan ini akan ditutup setelah foto tersimpan.</p>
                <div class="flex justify-end gap-2">
                    <button type="button" @click="unggahUntuk = null" class="px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold uppercase rounded-2xl">Batal</button>
                    <button type="submit" :disabled="mengunggah" class="px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black uppercase rounded-2xl disabled:opacity-50">{{ mengunggah ? 'Mengunggah…' : 'Simpan foto' }}</button>
                </div>
            </form>
        </div>
        </Teleport>
    </div>
</template>
