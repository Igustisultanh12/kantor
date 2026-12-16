<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import axios from 'axios';
import Swal from 'sweetalert2';

const props = defineProps({
    dokumen: { type: Array, default: () => [] },
    bolehUnggah: Boolean,
});

const TERIMA = '.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx';
const MAKS = 20 * 1024 * 1024;

// ---------- Daftar ----------
const cari = ref('');
const kategori = ref('');
const daftarKategori = computed(() => [...new Set(props.dokumen.map((d) => d.kategori))]);
const saranKategori = computed(() => [...new Set([...daftarKategori.value, 'Soal SC', 'RH SC', 'Format Surat'])]);
const grup = computed(() => {
    const kata = cari.value.toLowerCase().split(/\s+/).filter(Boolean);
    const cocok = props.dokumen.filter((d) => (!kategori.value || d.kategori === kategori.value)
        && kata.every((k) => `${d.judul} ${d.kategori} ${d.ekstensi}`.toLowerCase().includes(k)));
    return daftarKategori.value.map((nama) => ({ nama, isi: cocok.filter((d) => d.kategori === nama) })).filter((g) => g.isi.length);
});

const ukuran = (b) => (b >= 1048576 ? `${(b / 1048576).toLocaleString('id-ID', { maximumFractionDigits: 1 })} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
const tanggal = (t) => (t ? new Date(t).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) : '-');
const warna = (e) => ({ pdf: 'bg-rose-50 text-rose-700', xls: 'bg-emerald-50 text-emerald-700', ppt: 'bg-amber-50 text-amber-700' }[e.slice(0, 3)] || 'bg-blue-50 text-blue-700');

const muatUlang = () => router.reload({ only: ['dokumen'] });
const pesanGagal = (e) => {
    const r = e.response;
    if (r?.status === 413) return 'Ukuran berkas melebihi batas server.';
    if (r?.status === 422) return Object.values(r.data.errors || {})[0]?.[0] || r.data.message;
    if (r?.status === 403) return 'Anda tidak memiliki akses untuk tindakan ini.';
    return r ? 'Server gagal memproses. Coba lagi.' : 'Koneksi terputus. Coba lagi.';
};

// ---------- Unggah (berkas dikirim satu per satu) ----------
const buka = ref(''); // '' | 'unggah' | 'ubah'
const proses = ref(false);
const kategoriBaru = ref('');
const antrean = ref([]);
const seret = ref(false);
const sisa = computed(() => antrean.value.filter((a) => a.status !== 'selesai').length);

const bukaUnggah = () => {
    antrean.value = [];
    kategoriBaru.value = kategori.value;
    buka.value = 'unggah';
};
const tambah = (files) => {
    if (proses.value) return;
    for (const berkas of files) {
        if (antrean.value.some((a) => a.berkas.name === berkas.name && a.berkas.size === berkas.size)) continue;
        // "~$..." adalah berkas kunci sementara buatan Word, bukan dokumen.
        if (berkas.name.startsWith('~$')) continue;
        const jenisSah = TERIMA.split(',').some((e) => berkas.name.toLowerCase().endsWith(e));
        const galat = !jenisSah ? 'Jenis berkas harus PDF, Word, Excel, atau PowerPoint.' : berkas.size > MAKS ? 'Ukuran berkas maksimal 20 MB.' : '';
        antrean.value.push({ berkas, judul: berkas.name.replace(/\.[^.]+$/, ''), status: galat ? 'gagal' : 'menunggu', galat });
    }
};
const pilih = (ev) => { tambah(ev.target.files); ev.target.value = ''; };
const jatuh = (ev) => { seret.value = false; tambah(ev.dataTransfer.files); };

const unggah = async () => {
    proses.value = true;
    for (const a of antrean.value) {
        if (a.status === 'selesai') continue;
        a.status = 'mengunggah';
        a.galat = '';
        const data = new FormData();
        data.append('kategori', kategoriBaru.value.trim());
        data.append('judul', a.judul.trim());
        data.append('berkas', a.berkas);
        try {
            await axios.post(route('pusat-dokumen.store'), data);
            a.status = 'selesai';
        } catch (e) {
            a.status = 'gagal';
            a.galat = pesanGagal(e);
        }
    }
    proses.value = false;
    muatUlang();
    if (!sisa.value) {
        buka.value = '';
        Swal.fire({ icon: 'success', title: `${antrean.value.length} dokumen tersimpan`, timer: 1800, showConfirmButton: false });
    }
};

// ---------- Ubah & hapus ----------
const form = reactive({ id: null, judul: '', kategori: '', berkas: null, galat: '' });
const bukaUbah = (d) => {
    Object.assign(form, { id: d.id, judul: d.judul, kategori: d.kategori, berkas: null, galat: '' });
    buka.value = 'ubah';
};
const simpan = async () => {
    proses.value = true;
    form.galat = '';
    const data = new FormData();
    data.append('judul', form.judul.trim());
    data.append('kategori', form.kategori.trim());
    if (form.berkas) data.append('berkas', form.berkas);
    try {
        await axios.post(route('pusat-dokumen.update', form.id), data);
        buka.value = '';
        muatUlang();
    } catch (e) {
        form.galat = pesanGagal(e);
    } finally {
        proses.value = false;
    }
};
const hapus = async (d) => {
    const r = await Swal.fire({
        title: 'Hapus dokumen?', text: `"${d.judul}" akan dihapus permanen dan tidak bisa diunduh lagi.`, icon: 'warning',
        showCancelButton: true, confirmButtonText: 'Hapus', cancelButtonText: 'Batal', confirmButtonColor: '#dc2626',
    });
    if (!r.isConfirmed) return;
    try {
        await axios.delete(route('pusat-dokumen.destroy', d.id));
        muatUlang();
    } catch (e) {
        Swal.fire('Gagal menghapus', pesanGagal(e), 'error');
    }
};
const tutup = () => { if (!proses.value) buka.value = ''; };

// Gaya sama dengan halaman SKHPP & Pengguna.
const kartu = 'bg-white rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs';
const btn = 'inline-flex items-center justify-center gap-1.5 h-10 px-4 rounded-xl text-sm font-semibold transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed';
const utama = `${btn} bg-blue-600 hover:bg-blue-700 text-white`;
const biasa = `${btn} border border-slate-200 bg-white text-slate-700 hover:bg-slate-50`;
const label = 'block text-xs font-semibold text-slate-600 mb-1';
const masukan = 'w-full rounded-xl border-slate-200 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 focus:ring-blue-500';
const aksi = 'inline-flex items-center justify-center h-9 px-3 rounded-lg text-xs whitespace-nowrap transition cursor-pointer font-semibold';
</script>

<template>
    <Head title="Pusat Dokumen - SINDEN" />

    <AuthenticatedLayout>
        <div class="py-6 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <div :class="[kartu, 'p-5 sm:p-6 flex flex-col md:flex-row md:items-center justify-between gap-4']">
                <div>
                    <h1 class="font-extrabold text-lg text-slate-900">Pusat Dokumen</h1>
                    <p class="text-xs text-slate-500 mt-0.5">Format dokumen siap unduh, seperti soal SC dan RH.</p>
                </div>
                <button v-if="bolehUnggah" type="button" :class="utama" @click="bukaUnggah">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" /></svg>
                    Tambah dokumen
                </button>
            </div>

            <div v-if="dokumen.length" :class="[kartu, 'p-5 grid grid-cols-1 sm:grid-cols-3 gap-4']">
                <label class="sm:col-span-2"><span :class="label">Cari dokumen</span>
                    <input v-model="cari" type="search" placeholder="Nama dokumen, misalnya: nikah" :class="masukan" />
                </label>
                <label><span :class="label">Kategori</span>
                    <select v-model="kategori" :class="masukan">
                        <option value="">Semua kategori</option>
                        <option v-for="k in daftarKategori" :key="k" :value="k">{{ k }}</option>
                    </select>
                </label>
            </div>

            <section v-for="g in grup" :key="g.nama" :class="[kartu, 'overflow-hidden']" :aria-label="g.nama">
                <h2 class="px-5 py-3 text-sm font-bold text-slate-900 border-b border-slate-100">{{ g.nama }} <span class="font-medium text-slate-500">({{ g.isi.length }})</span></h2>
                <ul class="divide-y divide-slate-100">
                    <li v-for="d in g.isi" :key="d.id" class="px-5 py-3 flex flex-col sm:flex-row sm:items-center gap-3 hover:bg-slate-50/60 transition-colors">
                        <div class="flex items-center gap-3 min-w-0 flex-1">
                            <span :class="['w-12 shrink-0 py-2 rounded-lg text-center text-[11px] font-bold uppercase', warna(d.ekstensi)]">{{ d.ekstensi }}</span>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900 break-words">{{ d.judul }}</p>
                                <p class="text-xs text-slate-500 mt-0.5">{{ ukuran(d.ukuran) }} · {{ tanggal(d.diperbarui) }}<template v-if="d.pengunggah"> · {{ d.pengunggah }}</template></p>
                            </div>
                        </div>
                        <div class="flex items-center gap-1.5 shrink-0">
                            <template v-if="d.boleh_ubah">
                                <button type="button" :class="[aksi, 'border border-slate-200 text-slate-700 hover:bg-slate-50']" :aria-label="`Ubah ${d.judul}`" @click="bukaUbah(d)">Ubah</button>
                                <button type="button" :class="[aksi, 'border border-rose-200 text-rose-600 hover:bg-rose-50']" :aria-label="`Hapus ${d.judul}`" @click="hapus(d)">Hapus</button>
                            </template>
                            <a :href="route('pusat-dokumen.unduh', d.id)" :class="[aksi, 'bg-blue-600 hover:bg-blue-700 text-white']" :aria-label="`Unduh ${d.judul}`">Unduh</a>
                        </div>
                    </li>
                </ul>
            </section>

            <div v-if="!grup.length" :class="[kartu, 'py-12 px-5 text-center text-sm text-slate-500']">
                <template v-if="dokumen.length">Tidak ada dokumen yang cocok.</template>
                <template v-else>Belum ada dokumen.<template v-if="bolehUnggah"> Klik "Tambah dokumen" untuk mengunggah yang pertama.</template></template>
            </div>
        </div>

        <datalist id="saran-kategori"><option v-for="k in saranKategori" :key="k" :value="k" /></datalist>

        <Modal :show="buka === 'unggah'" max-width="xl" @close="tutup">
            <form class="p-5 sm:p-6 space-y-4" @submit.prevent="unggah">
                <h2 class="font-extrabold text-base text-slate-900">Tambah dokumen</h2>
                <label class="block"><span :class="label">Kategori</span>
                    <input v-model="kategoriBaru" list="saran-kategori" required maxlength="60" :disabled="proses" placeholder="Pilih atau ketik kategori baru" :class="masukan" />
                </label>
                <label
                    :class="['block rounded-2xl border-2 border-dashed p-6 text-center cursor-pointer transition focus-within:border-blue-500', seret ? 'border-blue-500 bg-blue-50' : 'border-slate-300 hover:border-blue-400']"
                    @dragover.prevent="seret = true" @dragleave="seret = false" @drop.prevent="jatuh"
                >
                    <span class="block text-sm font-semibold text-slate-800">Pilih berkas atau seret ke sini</span>
                    <span class="block text-xs text-slate-500 mt-1">Bisa beberapa sekaligus. PDF, Word, Excel, atau PowerPoint, maksimal 20 MB per berkas.</span>
                    <input type="file" multiple :accept="TERIMA" :disabled="proses" class="sr-only" @change="pilih" />
                </label>

                <ul v-if="antrean.length" class="max-h-64 overflow-y-auto space-y-2" aria-live="polite">
                    <li v-for="(a, i) in antrean" :key="a.berkas.name + a.berkas.size">
                        <div class="flex items-center gap-2">
                            <input v-model="a.judul" required maxlength="150" :disabled="proses || a.status === 'selesai'" :aria-label="`Nama dokumen untuk ${a.berkas.name}`" :class="[masukan, 'min-w-0']" />
                            <span v-if="a.status === 'selesai'" class="text-xs font-semibold text-emerald-700 shrink-0">Tersimpan</span>
                            <span v-else-if="a.status === 'mengunggah'" class="text-xs font-semibold text-blue-700 shrink-0">Mengunggah…</span>
                            <button v-else-if="!proses" type="button" :class="[aksi, 'text-rose-600 hover:bg-rose-50']" :aria-label="`Keluarkan ${a.berkas.name}`" @click="antrean.splice(i, 1)">Keluarkan</button>
                        </div>
                        <p v-if="a.galat" class="text-xs text-rose-600 mt-1">{{ a.galat }}</p>
                    </li>
                </ul>

                <div class="flex justify-end gap-2">
                    <button type="button" :class="biasa" :disabled="proses" @click="tutup">Tutup</button>
                    <button type="submit" :class="utama" :disabled="proses || !sisa">{{ proses ? 'Mengunggah…' : sisa ? `Unggah ${sisa} berkas` : 'Unggah' }}</button>
                </div>
            </form>
        </Modal>

        <Modal :show="buka === 'ubah'" max-width="lg" @close="tutup">
            <form class="p-5 sm:p-6 space-y-4" @submit.prevent="simpan">
                <h2 class="font-extrabold text-base text-slate-900">Ubah dokumen</h2>
                <label class="block"><span :class="label">Nama dokumen</span><input v-model="form.judul" required maxlength="150" :class="masukan" /></label>
                <label class="block"><span :class="label">Kategori</span><input v-model="form.kategori" list="saran-kategori" required maxlength="60" :class="masukan" /></label>
                <label class="block"><span :class="label">Ganti berkas (opsional)</span>
                    <input type="file" :accept="TERIMA" class="w-full text-xs p-2 border border-slate-200 rounded-xl" @change="form.berkas = $event.target.files[0] || null" />
                </label>
                <p v-if="form.galat" role="alert" class="text-xs text-rose-600">{{ form.galat }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" :class="biasa" :disabled="proses" @click="tutup">Batal</button>
                    <button type="submit" :class="utama" :disabled="proses">{{ proses ? 'Menyimpan…' : 'Simpan' }}</button>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
