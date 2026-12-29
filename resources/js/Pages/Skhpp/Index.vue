<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AuditTrailModal from '@/Components/AuditTrailModal.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { fotoSkhppUrl } from '@/Utils/skhppFoto';
import { dialogWaPemohon } from '@/Utils/waPemohon';
import { notify } from '@/Utils/dialog';
import axios from 'axios';
import { ref, computed } from 'vue';
import Swal from 'sweetalert2';
import KoreksiPemohon from '@/Components/KoreksiPemohon.vue';
import TinjauanPemohon from '@/Components/TinjauanPemohon.vue';
import PermintaanFotoPanel from './Partials/PermintaanFotoPanel.vue';

const props = defineProps({
    skhpps: Object,
    filters: Object,
    permintaanFoto: { type: Array, default: () => [] },
    agendaSurat: { type: Object, default: () => ({}) },
    koreksiPemohon: { type: Array, default: () => [] },
});

const page = usePage();
const user = computed(() => page.props.auth.user);
const isAdmin = computed(() => user.value.role === 'admin');
const isCommander = computed(() => user.value.role === 'admin' || user.value.role === 'komandan' || Boolean(user.value.is_developer));

const search = ref(props.filters?.search || '');
const statusFilter = ref(props.filters?.status || 'all');
const kategoriFilter = ref(props.filters?.kategori || 'all');

const showAuditModal = ref(false);
const auditTarget = ref('');

const openAuditTrail = (target) => {
    auditTarget.value = target;
    showAuditModal.value = true;
};

const applyFilter = () => {
    router.get(route('skhpp.index'), {
        search: search.value,
        status: statusFilter.value,
        kategori: kategoriFilter.value,
    }, { preserveState: true, replace: true });
};

const resetFilter = () => {
    search.value = '';
    statusFilter.value = 'all';
    kategoriFilter.value = 'all';
    applyFilter();
};

const approveSkhpp = (skhpp) => {
    const defaultSeq = (skhpp.nomor_urut || '');
    const katCode = (skhpp.kategori_personel === 'perusahaan') ? 'SKHPP-P (Mitra Kerja/Perusahaan)' : 'SKHPP-D (Dinas Militer & PNS)';

    Swal.fire({
        title: 'OTORISASI TTD KOMANDAN',
        html: `
            <div class="text-left text-xs space-y-3 font-sans">
                <div class="bg-blue-50 p-2.5 rounded-xl border border-blue-100">
                    <p class="font-black text-blue-600 text-[10px] uppercase mb-0.5">${katCode}</p>
                    <p class="font-bold text-slate-800">${skhpp.nama}</p>
                </div>
                
                <div>
                    <label class="block font-bold uppercase mb-1 text-slate-700 text-[10px]">Nomor Urut ${skhpp.kategori_personel === 'perusahaan' ? 'SKHPP-P' : 'SKHPP-D'} (Isi untuk Loncati Nomor)</label>
                    <input id="swal-nomor-urut" type="number" value="${defaultSeq}" class="w-full text-xs font-bold p-2.5 border rounded-xl" placeholder="Kosongkan untuk otomatis urutan selanjutnya (cth: ${skhpp.kategori_personel === 'perusahaan' ? '15' : '180'})" />
                    <span class="text-[9px] text-slate-400 mt-1 block">*Penomoran SKHPP-P dan SKHPP-D terpisah & independen.</span>
                </div>

                <div>
                    <label class="block font-bold uppercase mb-1 text-slate-700 text-[10px]">Derajat Kecepatan / Prioritas Surat</label>
                    <select id="swal-priority" class="w-full text-xs font-bold p-2.5 border rounded-xl">
                        <option value="R" selected>R (RAHASIA)  Format: R / [NOMOR] / SKHPP / [BULAN] / [TAHUN]</option>
                        <option value="B">B (BIASA)  Format: B / [NOMOR] / SKHPP / [BULAN] / [TAHUN]</option>
                        <option value="K">K (KILAT)  Format: K / [NOMOR] / SKHPP / [BULAN] / [TAHUN]</option>
                    </select>
                </div>
            </div>
        `,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'YA, SETUJU & TTD',
        cancelButtonText: 'Batal',
        confirmButtonColor: '#059669',
        preConfirm: () => {
            const seq = document.getElementById('swal-nomor-urut').value;
            const prio = document.getElementById('swal-priority').value;
            return { custom_nomor_urut: seq, priority: prio };
        }
    }).then((result) => {
        if (result.isConfirmed && result.value) {
            router.post(route('skhpp.approve', skhpp.id), result.value, {
                onSuccess: () => Swal.fire('SUKSES', 'SKHPP Resmi disetujui & ditandatangani Komandan.', 'success')
            });
        }
    });
};

const changeNomorSkhpp = (skhpp) => {
    const katCode = (skhpp.kategori_personel === 'perusahaan') ? 'SKHPP-P' : 'SKHPP-D';
    Swal.fire({
        title: `ATUR NOMOR URUT ${katCode}`,
        html: `
            <div class="text-left text-xs space-y-3 font-sans">
                <p class="text-slate-600">Atur atau ubah nomor urut khusus untuk <b>${skhpp.nama}</b> (${katCode}):</p>
                <div>
                    <label class="block font-bold uppercase mb-1 text-slate-700 text-[10px]">Nomor Urut Baru (${katCode})</label>
                    <input id="swal-new-seq" type="number" value="${skhpp.nomor_urut || ''}" class="w-full text-xs font-bold p-2.5 border rounded-xl" placeholder="Ketik nomor urut (contoh: ${skhpp.kategori_personel === 'perusahaan' ? '15' : '180'})" />
                    <span class="text-[9px] text-slate-400 mt-1 block">*Nomor urut ${katCode} berjalan independen tanpa mempengaruhi kategori lain.</span>
                </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'Simpan Nomor',
        confirmButtonColor: '#2563eb',
        preConfirm: () => {
            return document.getElementById('swal-new-seq').value;
        }
    }).then((result) => {
        if (result.isConfirmed && result.value) {
            router.post(route('skhpp.update-number', skhpp.id), {
                custom_nomor_urut: result.value
            }, {
                onSuccess: () => Swal.fire('BERHASIL DISIMPAN', `Nomor urut ${katCode} berhasil diatur ke ${result.value} tanpa memberikan TTD.`, 'success')
            });
        }
    });
};

const reSubmitTte = (skhpp) => {
    const katCode = (skhpp.kategori_personel === 'perusahaan') ? 'SKHPP-P' : 'SKHPP-D';
    Swal.fire({
        title: 'AJUKAN TTE ULANG?',
        html: `
            <div class="text-left text-xs space-y-2 font-sans">
                <p class="text-slate-600">Ajukan ulang permohonan SKHPP atas nama <b>${skhpp.nama}</b> (${katCode}) ke Komandan untuk otorisasi TTE Tanda Tangan Digital.</p>
                <p class="text-emerald-600 font-bold text-[10px]"> Status akan direset ke Pending TTD Komandan & notifikasi WA dikirim.</p>
            </div>
        `,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'YA, AJUKAN TTE ULANG',
        confirmButtonColor: '#2563eb',
        cancelButtonText: 'BATAL'
    }).then((result) => {
        if (result.isConfirmed) {
            router.post(route('skhpp.resubmit-tte', skhpp.id), {}, {
                onSuccess: () => Swal.fire('BERHASIL DIAJUKAN', `Permohonan SKHPP ${skhpp.nama} berhasil diajukan ulang ke TTD Komandan.`, 'success')
            });
        }
    });
};

// ---------- TTD manual (tanda tangan basah) ----------
const bolehTtdManual = (skhpp) => isAdmin.value || Number(skhpp.submitted_by) === Number(user.value.id);
const menungguTtdManual = (skhpp) => skhpp.ttd_mode === 'manual' && skhpp.status !== 'approved';
const aman = (teks) => String(teks ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

// Langkah 1: booking nomor & tandai menunggu tanda tangan basah, lalu tawarkan cetak.
const ajukanTtdManual = (skhpp) => {
    Swal.fire({
        title: 'AJUKAN TTD MANUAL?',
        html: `
            <div class="text-left text-xs space-y-3 font-sans">
                <p class="text-slate-600">SKHPP atas nama <b>${aman(skhpp.nama)}</b> akan ditandatangani Komandan secara manual (tanda tangan basah), bukan TTE.</p>
                <ol class="list-decimal pl-5 space-y-1 text-slate-700">
                    <li>Nomor SKHPP langsung diberikan supaya tercetak di naskah.</li>
                    <li>Cetak PDF, lalu ajukan ke Komandan untuk ditandatangani.</li>
                    <li>Unggah SKHPP yang sudah ditandatangani lewat tombol <b>Unggah TTD</b>.</li>
                </ol>
                <p class="text-amber-700 font-semibold">SKHPP baru berstatus terbit setelah berkas bertanda tangan diunggah.</p>
            </div>
        `,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Ya, Ajukan TTD Manual',
        cancelButtonText: 'Batal',
        confirmButtonColor: '#0f766e',
    }).then((result) => {
        if (!result.isConfirmed) return;
        router.post(route('skhpp.ttd-manual', skhpp.id), {}, {
            preserveScroll: true,
            onSuccess: () => Swal.fire({
                title: 'SIAP DICETAK',
                text: 'Nomor sudah diberikan. Cetak naskahnya, mintakan tanda tangan Komandan, lalu unggah hasilnya.',
                icon: 'success',
                showCancelButton: true,
                confirmButtonText: 'Cetak PDF Sekarang',
                cancelButtonText: 'Nanti',
                confirmButtonColor: '#059669',
            }).then((r) => { if (r.isConfirmed) window.open(route('skhpp.export-pdf', skhpp.id), '_blank'); }),
        });
    });
};

// Langkah 2: unggah naskah yang sudah ditandatangani → SKHPP terbit.
const unggahTtdManual = (skhpp) => {
    const hariIni = new Date().toLocaleDateString('en-CA'); // yyyy-mm-dd waktu setempat
    // Nomor ditulis tangan: nomor urut di kertas diketik di sini supaya tercatat di Agenda Surat & arsip.
    const tulisTangan = Boolean(skhpp.nomor_tulis_tangan);
    const isianNomor = tulisTangan ? `
                <div>
                    <label for="swal-nomor-tulis" class="block font-bold uppercase mb-1 text-slate-700 text-[10px]">Nomor urut yang ditulis tangan</label>
                    <div class="flex items-center gap-1.5 text-xs font-bold text-slate-600">
                        <span>R /</span>
                        <input id="swal-nomor-tulis" type="text" maxlength="8" placeholder="120 / 120a" class="w-24 text-xs font-bold p-2.5 border rounded-xl" />
                        <span>/ SKHPP / ${aman(skhpp.bulan_romawi || '…')} / ${aman(skhpp.tahun || '…')}</span>
                    </div>
                    <span class="text-[9px] text-slate-400 mt-1 block">Samakan dengan nomor yang tertulis di naskah. Nomor & tanggal ini dicatat di Agenda Surat dan arsip.</span>
                </div>` : '';
    Swal.fire({
        title: 'UNGGAH SKHPP BERTANDA TANGAN',
        html: `
            <div class="text-left text-xs space-y-3 font-sans">
                <div class="bg-teal-50 p-2.5 rounded-xl border border-teal-100">
                    <p class="font-black text-teal-700 text-[10px] uppercase mb-0.5">${tulisTangan ? 'Nomor ditulis tangan' : aman(skhpp.nomor_skhpp || 'Nomor belum ada')}</p>
                    <p class="font-bold text-slate-800">${aman(skhpp.nama)}</p>
                </div>
                <div>
                    <label for="swal-berkas-ttd" class="block font-bold uppercase mb-1 text-slate-700 text-[10px]">Berkas hasil scan (PDF — maks. 20 MB)</label>
                    <input id="swal-berkas-ttd" type="file" accept="application/pdf" class="w-full text-xs p-2 border rounded-xl" />
                    <span class="text-[9px] text-slate-400 mt-1 block">PDF ini otomatis menjadi arsip di Agenda Surat.</span>
                </div>
                ${isianNomor}
                <div>
                    <label for="swal-tanggal-ttd" class="block font-bold uppercase mb-1 text-slate-700 text-[10px]">Tanggal ditandatangani</label>
                    <input id="swal-tanggal-ttd" type="date" value="${hariIni}" max="${hariIni}" class="w-full text-xs font-bold p-2.5 border rounded-xl" />
                </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'Unggah & Terbitkan',
        cancelButtonText: 'Batal',
        confirmButtonColor: '#059669',
        preConfirm: () => {
            const berkas = document.getElementById('swal-berkas-ttd').files[0];
            const tanggal = document.getElementById('swal-tanggal-ttd').value;
            if (!berkas) return Swal.showValidationMessage('Pilih berkas SKHPP yang sudah ditandatangani.');
            if (berkas.type !== 'application/pdf') return Swal.showValidationMessage('Berkas harus berformat PDF.');
            if (berkas.size > 20 * 1024 * 1024) return Swal.showValidationMessage('Ukuran berkas melebihi 20 MB.');
            if (!tanggal) return Swal.showValidationMessage('Isi tanggal ditandatangani.');
            if (!tulisTangan) return { berkas_ttd: berkas, tanggal_ttd: tanggal };
            const nomor = document.getElementById('swal-nomor-tulis').value.trim();
            if (!nomor) return Swal.showValidationMessage('Isi nomor urut yang ditulis tangan di naskah.');
            if (!/^\d{1,6}[A-Za-z]{0,2}$/.test(nomor)) return Swal.showValidationMessage('Nomor urut hanya angka, boleh diikuti huruf (contoh: 120 atau 120a).');
            return { berkas_ttd: berkas, tanggal_ttd: tanggal, nomor_urut_tulis: nomor };
        },
    }).then((result) => {
        if (!result.isConfirmed || !result.value) return;
        router.post(route('skhpp.ttd-manual.unggah', skhpp.id), result.value, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => Swal.fire('SKHPP TERBIT', 'Berkas bertanda tangan tersimpan dan SKHPP tercatat di Agenda Surat.', 'success'),
            onError: (errors) => Swal.fire('GAGAL MENGUNGGAH', Object.values(errors)[0] || 'Periksa kembali berkas dan tanggalnya.', 'error'),
        });
    });
};

// Perbaiki nomor WhatsApp pemohon dan kirim posisi berkasnya (foto sudah pasti ada di tahap ini).
const kirimTracking = async (skhpp) => {
    try {
        const { data } = await axios.get(route('skhpp.wa', skhpp.id));
        await dialogWaPemohon({ url: route('skhpp.wa.kirim', skhpp.id), nama: skhpp.nama, noWa: data.no_wa, tracking: true });
    } catch {
        notify('Gagal membuka nomor WhatsApp pemohon. Coba lagi.', 'error');
    }
};

const rejectSkhpp = (skhpp) => {
    Swal.fire({
        title: 'TOLAK / MINTA REVISI',
        text: 'Masukkan alasan penolakan atau catatan revisi agar operator dapat mengedit data:',
        input: 'textarea',
        inputPlaceholder: 'Contoh: Data peruntukan kurang spesifik atau NRP salah...',
        showCancelButton: true,
        confirmButtonText: 'Kirim Penolakan',
        confirmButtonColor: '#dc2626',
    }).then((result) => {
        if (result.isConfirmed && result.value) {
            router.post(route('skhpp.reject', skhpp.id), {
                catatan_revisi: result.value
            }, {
                onSuccess: () => Swal.fire('DIKEMBALIKAN', 'Permohonan SKHPP dikembalikan ke operator untuk direvisi.', 'warning')
            });
        }
    });
};

const deleteSkhpp = (skhpp) => {
    Swal.fire({
        title: 'Hapus SKHPP?',
        text: `Data permohonan SKHPP atas nama ${skhpp.nama} akan dihapus permanen.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Hapus',
        confirmButtonColor: '#dc2626',
    }).then((result) => {
        if (result.isConfirmed) {
            router.delete(route('skhpp.destroy', skhpp.id), {
                onSuccess: () => Swal.fire('TERHAPUS', 'Data berhasil dihapus.', 'success')
            });
        }
    });
};

const formatDate = (dateStr) => {
    if (!dateStr) return '-';
    return new Date(dateStr).toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric'
    });
};

// Gaya sama dengan halaman Pengguna (Users/Index.vue).
const kartu = 'bg-white rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs';
const btn = 'inline-flex items-center justify-center gap-1.5 h-10 px-4 rounded-xl text-sm font-semibold transition cursor-pointer';
const label = 'block text-xs font-semibold text-slate-600 mb-1';
const masukan = 'w-full rounded-xl border-slate-200 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 focus:ring-blue-500';
const aksi = 'inline-flex items-center justify-center h-8 px-2.5 rounded-lg text-xs whitespace-nowrap transition cursor-pointer';
const aksiBiasa = `${aksi} border border-slate-200 text-slate-700 hover:bg-slate-50 font-medium`;
const aksiUtama = `${aksi} bg-blue-600 hover:bg-blue-700 text-white font-semibold`;
const aksiBahaya = `${aksi} border border-rose-200 text-rose-600 hover:bg-rose-50 font-semibold`;
const ikon = 'w-8 h-8 inline-flex items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-blue-700 cursor-pointer';

const statusTtd = (s) => {
    if (s.status === 'approved') return { teks: s.ttd_mode === 'manual' ? 'Terbit (TTD manual)' : 'Terbit (TTD QR)', kelas: 'bg-emerald-50 text-emerald-700', titik: 'bg-emerald-500' };
    if (menungguTtdManual(s)) return { teks: 'Menunggu TTD manual', kelas: 'bg-blue-50 text-blue-700', titik: 'bg-blue-500' };
    if (s.status === 'rejected') return { teks: 'Revisi / ditolak', kelas: 'bg-rose-50 text-rose-700', titik: 'bg-rose-500' };
    return { teks: 'Menunggu TTD', kelas: 'bg-amber-50 text-amber-700', titik: 'bg-amber-500' };
};
</script>

<template>
    <Head title="Penerbitan SKHPP - SINDEN" />

    <AuthenticatedLayout>
        <div class="py-6 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            
            <!-- Header -->
            <div :class="[kartu, 'p-5 sm:p-6 flex flex-col md:flex-row md:items-center justify-between gap-4']">
                <div>
                    <h1 class="font-extrabold text-lg text-slate-900">Penerbitan SKHPP</h1>
                    <p class="text-xs text-slate-500 mt-0.5">Surat Keterangan Hasil Penelitian Personel untuk militer dan sipil mitra.</p>
                </div>
                <Link :href="route('skhpp.create')" :class="[btn, 'bg-blue-600 hover:bg-blue-700 text-white']">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" /></svg>
                    Terbitkan SKHPP baru
                </Link>
            </div>

            <!-- Koreksi data dari pemohon (ADMINTEL) -->
            <section v-if="koreksiPemohon.length" aria-label="Koreksi dari pemohon" class="space-y-3">
                <KoreksiPemohon v-for="k in koreksiPemohon" :key="k.id" :skhpp="k">
                    <Link :href="route('skhpp.edit', k.id)" class="mt-3 inline-block px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold rounded-xl transition">Perbaiki data</Link>
                </KoreksiPemohon>
            </section>

            <!-- Permintaan pas foto dari pemohon (QR sekali pakai) -->
            <PermintaanFotoPanel :items="permintaanFoto" :agenda-surat="agendaSurat" />

            <!-- Filter -->
            <form :class="[kartu, 'p-5 grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-4']" @submit.prevent="applyFilter">
                <label><span :class="label">Cari personel / nomor</span>
                    <input v-model="search" type="search" placeholder="Nama, NIK, NRP, atau nomor" :class="masukan" />
                </label>
                <label><span :class="label">Kategori personel</span>
                    <select v-model="kategoriFilter" :class="masukan" @change="applyFilter">
                        <option value="all">Semua kategori</option>
                        <option value="militer">Militer TNI AL</option>
                        <option value="sipil_dinas">Sipil dinas / PNS</option>
                        <option value="perusahaan">Mitra kerja / perusahaan</option>
                    </select>
                </label>
                <label><span :class="label">Status TTD Komandan</span>
                    <select v-model="statusFilter" :class="masukan" @change="applyFilter">
                        <option value="all">Semua status</option>
                        <option value="pending">Menunggu TTD</option>
                        <option value="approved">Terbit</option>
                        <option value="rejected">Revisi / ditolak</option>
                    </select>
                </label>
                <div class="flex items-end gap-2">
                    <button type="submit" :class="[btn, 'flex-1 bg-blue-600 hover:bg-blue-700 text-white']">Cari</button>
                    <button type="button" :class="[btn, 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50']" @click="resetFilter">Reset</button>
                </div>
            </form>

            <!-- Tabel -->
            <div :class="[kartu, 'overflow-hidden']">
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse min-w-[900px]">
                        <thead>
                            <tr class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide bg-slate-50/70 border-b border-slate-100">
                                <th class="py-3 px-5">Personel</th>
                                <th class="py-3 px-4">Surat &amp; peruntukan</th>
                                <th class="py-3 px-4">Status</th>
                                <th class="py-3 px-5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="skhpp in skhpps.data" :key="skhpp.id" class="align-top hover:bg-slate-50/60 transition-colors">
                                <!-- Personel -->
                                <td class="py-4 px-5 min-w-[240px]">
                                    <div class="flex items-start gap-3">
                                        <img v-if="skhpp.foto_1" :src="fotoSkhppUrl(skhpp, 1)" :alt="`Pas foto ${skhpp.nama}`" loading="lazy" class="w-10 h-12 shrink-0 object-cover rounded-lg border border-slate-200" />
                                        <div v-else class="w-10 h-12 shrink-0 rounded-lg border border-slate-200 bg-slate-50 flex items-center justify-center text-slate-300" title="Belum ada foto">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" /></svg>
                                        </div>
                                        <div class="min-w-0">
                                            <p class="text-sm font-semibold text-slate-900">{{ skhpp.nama }}</p>
                                            <p class="text-xs text-slate-600 mt-0.5">{{ skhpp.pangkat_korps_nrp || ((skhpp.jenis_identitas || 'NIK') + ' ' + (skhpp.nik || '-')) }}</p>
                                            <p v-if="skhpp.jabatan_pekerjaan" class="text-xs text-slate-400 mt-0.5 line-clamp-2">{{ skhpp.jabatan_pekerjaan }}</p>
                                        </div>
                                    </div>
                                </td>

                                <!-- Surat & peruntukan -->
                                <td class="py-4 px-4 min-w-[210px] max-w-[280px]">
                                    <p class="text-sm font-semibold" :class="skhpp.nomor_skhpp ? 'text-slate-900' : 'text-slate-400'">{{ skhpp.nomor_skhpp || 'Belum bernomor' }}</p>
                                    <p class="text-xs text-slate-600 mt-0.5">
                                        {{ skhpp.is_pernikahan ? 'Pengajuan nikah' : (skhpp.kategori_personel === 'perusahaan' ? (skhpp.is_mitra_pks ? 'Mitra / PKS' : 'Mitra kerja / perusahaan') : 'Kedinasan / umum') }} ·{{ formatDate(skhpp.submitted_at || skhpp.created_at) }}
                                    </p>
                                    <p v-if="skhpp.peruntukan" class="text-xs text-slate-400 mt-0.5 line-clamp-2" :title="skhpp.peruntukan">{{ skhpp.peruntukan }}</p>
                                    <p v-if="skhpp.has_pengikut && skhpp.members?.length" class="text-xs font-medium text-blue-700 mt-0.5">{{ skhpp.members.length }} pengikut (ada lampiran)</p>
                                </td>

                                <!-- Status -->
                                <td class="py-4 px-4">
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold whitespace-nowrap" :class="statusTtd(skhpp).kelas">
                                        <span class="w-1.5 h-1.5 rounded-full" :class="statusTtd(skhpp).titik"></span>{{ statusTtd(skhpp).teks }}
                                    </span>
                                    <TinjauanPemohon :skhpp="skhpp" class="mt-1.5" />
                                    <p v-if="skhpp.catatan_revisi" class="text-xs text-rose-600 mt-1.5 max-w-[200px] line-clamp-2" :title="skhpp.catatan_revisi">Revisi: {{ skhpp.catatan_revisi }}</p>
                                </td>

                                <!-- Aksi. Selama menunggu TTD manual hanya tampil PDF, Word, Tracking WA, Edit, Unggah TTD, dan Tolak. -->
                                <td class="py-4 px-5">
                                    <div class="flex flex-wrap items-center justify-end gap-1.5">
                                        <button v-if="isCommander && skhpp.status !== 'approved' && !menungguTtdManual(skhpp)" type="button" :class="aksiUtama" title="Setujui & TTD QR Komandan" @click="approveSkhpp(skhpp)">TTD Komandan</button>
                                        <template v-if="skhpp.status !== 'approved' && bolehTtdManual(skhpp)">
                                            <button v-if="!menungguTtdManual(skhpp)" type="button" :class="aksiBiasa" title="Cetak, tanda tangan basah Komandan, lalu unggah hasilnya" @click="ajukanTtdManual(skhpp)">TTD manual</button>
                                            <button v-else type="button" :class="aksiUtama" title="Unggah SKHPP yang sudah ditandatangani Komandan" @click="unggahTtdManual(skhpp)">Unggah TTD</button>
                                        </template>
                                        <a v-if="skhpp.has_signed_file" :href="route('skhpp.ttd-manual.berkas', skhpp.id)" target="_blank" rel="noopener" :class="aksiBiasa" title="Buka SKHPP bertanda tangan yang diunggah">Berkas TTD</a>
                                        <a :href="route('skhpp.export-pdf', skhpp.id)" target="_blank" rel="noopener" :class="aksiBiasa" title="Buka PDF">PDF</a>
                                        <a :href="route('skhpp.export-docx', skhpp.id)" :class="aksiBiasa" title="Unduh naskah Word (.docx) yang bisa disunting">Word</a>
                                        <button type="button" :class="aksiBiasa" title="Kirim posisi berkas ke WhatsApp pemohon, atau perbaiki nomornya" @click="kirimTracking(skhpp)">Tracking WA</button>
                                        <template v-if="isAdmin && !menungguTtdManual(skhpp)">
                                            <button type="button" :class="aksiBiasa" title="Atur / loncati nomor urut SKHPP (khusus Admin)" @click="changeNomorSkhpp(skhpp)">Atur nomor</button>
                                            <button type="button" :class="aksiBiasa" title="Ajukan ulang TTE ke Komandan (khusus Admin)" @click="reSubmitTte(skhpp)">TTE ulang</button>
                                        </template>
                                        <button v-if="isCommander && skhpp.status !== 'approved'" type="button" :class="aksiBahaya" title="Tolak / minta revisi" @click="rejectSkhpp(skhpp)">Tolak</button>

                                        <Link v-if="!menungguTtdManual(skhpp)" :href="route('skhpp.show', skhpp.id)" :class="ikon" title="Detail & pratinjau" :aria-label="`Detail SKHPP ${skhpp.nama}`">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" /></svg>
                                        </Link>
                                        <Link v-if="skhpp.status === 'rejected' || skhpp.status === 'pending'" :href="route('skhpp.edit', skhpp.id)" :class="ikon" title="Edit data" :aria-label="`Edit SKHPP ${skhpp.nama}`">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
                                        </Link>
                                        <template v-if="!menungguTtdManual(skhpp)">
                                            <button type="button" :class="ikon" title="Jejak audit" :aria-label="`Jejak audit SKHPP ${skhpp.nama}`" @click="openAuditTrail(skhpp.nomor_skhpp || skhpp.nama)">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                            </button>
                                            <button type="button" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-slate-400 hover:bg-rose-50 hover:text-rose-600 cursor-pointer" title="Hapus SKHPP" :aria-label="`Hapus SKHPP ${skhpp.nama}`" @click="deleteSkhpp(skhpp)">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6M4 7h16M10 3h4a1 1 0 011 1v3H9V4a1 1 0 011-1z" /></svg>
                                            </button>
                                        </template>
                                    </div>
                                </td>
                            </tr>

                            <tr v-if="!skhpps.data?.length">
                                <td colspan="4" class="py-10 text-center text-sm text-slate-500">Belum ada SKHPP yang cocok.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="px-5 py-3 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <p class="text-xs text-slate-500">Menampilkan {{ skhpps.from || 0 }}–{{ skhpps.to || 0 }} dari {{ skhpps.total }} SKHPP</p>
                    <div v-if="skhpps.last_page > 1" class="flex flex-wrap gap-1">
                        <Link v-for="(link, index) in skhpps.links" :key="index" :href="link.url || '#'" v-html="link.label" preserve-scroll
                            :class="['min-w-8 px-2.5 py-1.5 rounded-lg text-xs transition', link.active ? 'bg-blue-600 text-white' : 'text-slate-700 hover:bg-slate-100', !link.url ? 'opacity-40 pointer-events-none' : '']" />
                    </div>
                </div>
            </div>
        </div>

        <AuditTrailModal :show="showAuditModal" :target="auditTarget" title="Jejak Audit SKHPP" @close="showAuditModal = false" />
    </AuthenticatedLayout>
</template>
