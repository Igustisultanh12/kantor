<script setup>
import { ask, notify } from '@/Utils/dialog';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, computed, onMounted, onUnmounted, watch } from 'vue';
import axios from 'axios';

const props = defineProps({
    clients: Array,
    scopes: Array,
    pcs: Array,
    gembok: Object,
    baseUrl: String,
    admintelUrl: String,
});

const reload = () => router.reload({ only: ['clients', 'gembok'], preserveScroll: true });
const pesanGalat = (e, cadangan) => {
    const d = e.response?.data || {};
    const errs = d.errors ? Object.values(d.errors).flat() : [];
    return errs[0] || d.pesan || d.message || cadangan;
};

// ------------------------------------------------------------------ gembok (kata sandi + OTP WhatsApp)
const terbuka = computed(() => Boolean(props.gembok?.terbuka));
const sisa = ref(props.gembok?.sisa_detik || 0);
let timer = null;
watch(() => props.gembok?.sisa_detik, (v) => { sisa.value = v || 0; });
onMounted(() => {
    timer = setInterval(() => {
        if (sisa.value > 0) {
            sisa.value -= 1;
            if (sisa.value === 0) reload();
        }
    }, 1000);
});
onUnmounted(() => clearInterval(timer));
const sisaLabel = computed(() => `${Math.floor(sisa.value / 60)}:${String(sisa.value % 60).padStart(2, '0')}`);

const gk = ref({ buka: false, langkah: 1, password: '', kode: '', pesan: '', galat: false, proses: false, lanjut: null });
const bukaGembok = (lanjut = null) => {
    gk.value = { buka: true, langkah: 1, password: '', kode: '', pesan: '', galat: false, proses: false, lanjut };
};
const kirimOtp = async () => {
    gk.value.proses = true;
    try {
        const { data } = await axios.post(route('settings.api-clients.otp'), { password: gk.value.password });
        gk.value = { ...gk.value, langkah: 2, password: '', pesan: data.pesan, galat: false };
    } catch (e) {
        gk.value.pesan = pesanGalat(e, 'Gagal mengirim kode OTP.');
        gk.value.galat = true;
    } finally {
        gk.value.proses = false;
    }
};
const verifikasiOtp = async () => {
    gk.value.proses = true;
    try {
        await axios.post(route('settings.api-clients.verifikasi'), { kode: gk.value.kode });
        const lanjut = gk.value.lanjut;
        gk.value.buka = false;
        router.reload({ only: ['gembok'], preserveScroll: true, onSuccess: () => lanjut && lanjut() });
    } catch (e) {
        gk.value.pesan = pesanGalat(e, 'Kode OTP salah.');
        gk.value.galat = true;
    } finally {
        gk.value.proses = false;
    }
};
const kunciLagi = async () => {
    await axios.post(route('settings.api-clients.kunci'));
    reload();
};
/** Jalankan aksi bergembok; bila terkunci, buka gembok dulu lalu lanjutkan. */
const denganGembok = (aksi) => (terbuka.value ? aksi() : bukaGembok(aksi));

// ------------------------------------------------------------------ alamat ADMINTEL
const admintel = ref({ url: props.admintelUrl || '', proses: false, galat: '' });
const simpanAdmintel = (paksa = false) => denganGembok(async () => {
    const url = admintel.value.url.trim();
    if (!url && !(await ask('Kosongkan alamat ADMINTEL? Pemohon kembali memakai halaman lama di SISINDEN.', { confirmText: 'Kosongkan', danger: true }))) return;
    admintel.value.proses = true;
    admintel.value.galat = '';
    let tawarkanPaksa = false;
    try {
        const { data } = await axios.put(route('settings.api-clients.admintel'), { url, paksa });
        notify(data.pesan, 'success');
        router.reload({ only: ['admintelUrl'], preserveScroll: true, onSuccess: () => { admintel.value.url = props.admintelUrl || ''; } });
    } catch (e) {
        if (e.response?.status === 423) {
            bukaGembok(() => simpanAdmintel(paksa));
        } else {
            admintel.value.galat = pesanGalat(e, 'Gagal menyimpan alamat ADMINTEL.');
            tawarkanPaksa = Boolean(e.response?.data?.bisa_paksa);
        }
    } finally {
        admintel.value.proses = false;
    }
    if (tawarkanPaksa && (await ask(`${admintel.value.galat} Kalau tetap disimpan, pemohon diarahkan ke situs yang mungkin belum bisa dibuka. Tetap simpan?`, { confirmText: 'Tetap Simpan', danger: true }))) {
        simpanAdmintel(true);
    }
});

// ------------------------------------------------------------------ form klien
const kosong = () => ({
    id: null, name: '', description: '', scopes: [], pc_ids: [], include_files: false, include_secret: false,
    allowed_ips_text: '', webhook_url: '', expires_at: '',
});
const form = ref({ buka: false, data: kosong(), errors: {}, proses: false });
const pakaiPenyimpanan = computed(() => form.value.data.scopes.some((s) => s.startsWith('storage.')));

const formBaru = () => denganGembok(() => { form.value = { buka: true, data: kosong(), errors: {}, proses: false }; });
const formUbah = (c) => denganGembok(() => {
    form.value = {
        buka: true, errors: {}, proses: false,
        data: {
            id: c.id, name: c.name, description: c.description || '', scopes: [...c.scopes], pc_ids: [...c.pc_ids],
            include_files: c.include_files, include_secret: c.include_secret,
            allowed_ips_text: (c.allowed_ips || []).join('\n'), webhook_url: c.webhook_url || '',
            expires_at: c.expires_at ? c.expires_at.slice(0, 10) : '',
        },
    };
});

const simpan = async () => {
    const d = form.value.data;
    const body = {
        name: d.name, description: d.description || null, scopes: d.scopes, pc_ids: pakaiPenyimpanan.value ? d.pc_ids : [],
        include_files: d.include_files, include_secret: d.include_secret,
        allowed_ips: d.allowed_ips_text.split(/[\n,]+/).map((s) => s.trim()).filter(Boolean),
        webhook_url: d.webhook_url.trim() || null,
        expires_at: d.expires_at ? `${d.expires_at} 23:59:59` : null,
    };
    form.value.proses = true;
    form.value.errors = {};
    try {
        const { data } = d.id
            ? await axios.put(route('settings.api-clients.update', d.id), body)
            : await axios.post(route('settings.api-clients.store'), body);
        form.value.buka = false;
        if (data.key || data.webhook_secret) {
            tampilkanRahasia({ judul: d.id ? 'Rahasia webhook baru' : `Kunci API untuk ${data.client.name}`, key: data.key, secret: data.webhook_secret });
        } else {
            notify(data.pesan, 'success');
        }
        reload();
    } catch (e) {
        if (e.response?.status === 423) {
            form.value.buka = false;
            bukaGembok(() => { form.value.buka = true; });
        } else if (e.response?.status === 422 && e.response.data.errors) {
            form.value.errors = Object.fromEntries(Object.entries(e.response.data.errors).map(([k, v]) => [k.split('.')[0], v[0]]));
        } else {
            notify(pesanGalat(e, 'Gagal menyimpan klien API.'), 'error');
        }
    } finally {
        form.value.proses = false;
    }
};

// ------------------------------------------------------------------ kunci & rahasia (tampil sekali)
const rahasia = ref(null);
const tersalin = ref('');
const tampilkanRahasia = (r) => { rahasia.value = r; tersalin.value = ''; };
const salin = async (teks, label) => {
    try {
        await navigator.clipboard.writeText(teks);
        tersalin.value = label;
    } catch (e) {
        notify('Tidak bisa menyalin otomatis. Pilih teks lalu salin manual.', 'warning');
    }
};
const tutupRahasia = async () => {
    if (!tersalin.value && !(await ask('Kunci belum disalin. Setelah jendela ini ditutup, kunci tidak bisa ditampilkan lagi. Tutup?', { confirmText: 'Tutup', danger: true }))) return;
    rahasia.value = null;
};

// ------------------------------------------------------------------ aksi per klien
const aksi = async (nama, fn) => {
    try {
        await fn();
    } catch (e) {
        if (e.response?.status === 423) {
            bukaGembok();
        } else {
            notify(pesanGalat(e, `Gagal ${nama}.`), 'error');
        }
    }
};
const kunciBaru = (c) => denganGembok(async () => {
    if (!(await ask(`Buat kunci baru untuk "${c.name}"? Kunci lama langsung tidak berlaku dan aplikasi tersebut harus memakai kunci baru.`, { confirmText: 'Buat Kunci Baru', danger: true }))) return;
    aksi('membuat kunci', async () => {
        const { data } = await axios.post(route('settings.api-clients.rotate-key', c.id));
        tampilkanRahasia({ judul: `Kunci API baru untuk ${c.name}`, key: data.key });
        reload();
    });
});
const rahasiaBaru = (c) => denganGembok(async () => {
    if (!(await ask(`Buat rahasia webhook baru untuk "${c.name}"? Aplikasi tersebut harus memakai rahasia baru untuk memeriksa tanda tangan webhook.`, { confirmText: 'Buat Rahasia Baru' }))) return;
    aksi('membuat rahasia webhook', async () => {
        const { data } = await axios.post(route('settings.api-clients.rotate-secret', c.id));
        tampilkanRahasia({ judul: `Rahasia webhook baru untuk ${c.name}`, secret: data.webhook_secret });
    });
});
const ubahAktif = async (c) => {
    if (c.is_active) {
        if (!(await ask(`Nonaktifkan "${c.name}"? Semua permintaannya langsung ditolak sampai diaktifkan kembali.`, { confirmText: 'Nonaktifkan', danger: true }))) return;
    } else if (!terbuka.value) {
        return bukaGembok(() => ubahAktif(c));
    }
    aksi('mengubah status', async () => {
        const { data } = await axios.post(route('settings.api-clients.toggle', c.id));
        notify(data.pesan, 'success');
        reload();
    });
};
const hapus = (c) => denganGembok(async () => {
    if (!(await ask(`Hapus klien API "${c.name}" beserta log-nya? Aplikasi tersebut tidak bisa mengakses SISINDEN lagi.`, { confirmText: 'Hapus', danger: true }))) return;
    aksi('menghapus', async () => {
        const { data } = await axios.delete(route('settings.api-clients.destroy', c.id));
        notify(data.pesan, 'success');
        reload();
    });
});
const ujiWebhook = async (c) => {
    try {
        const { data } = await axios.post(route('settings.api-clients.test-webhook', c.id));
        notify(data.pesan, 'success');
    } catch (e) {
        notify(pesanGalat(e, 'Webhook gagal.'), 'error');
    }
};

// ------------------------------------------------------------------ aktivitas
const aktivitas = ref(null);
const lihatAktivitas = async (c) => {
    aktivitas.value = { client: c, memuat: true, logs: [], deliveries: [], tab: 'logs' };
    try {
        const { data } = await axios.get(route('settings.api-clients.activity', c.id));
        aktivitas.value = { ...aktivitas.value, memuat: false, ...data };
    } catch (e) {
        aktivitas.value = null;
        notify(pesanGalat(e, 'Gagal memuat aktivitas.'), 'error');
    }
};

// ------------------------------------------------------------------ tampilan
const labelScope = (k) => props.scopes.find((s) => s.key === k)?.label || k;
const namaPc = (id) => {
    const pc = props.pcs.find((p) => p.id === id);
    return pc ? `${pc.name}${pc.owner ? ` (${pc.owner})` : ''}` : `PC #${id}`;
};
const fmtWaktu = (t) => {
    if (!t) return '-';
    try { return new Date(t).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' }); } catch (e) { return t; }
};
const fmtBytes = (b) => {
    if (!b) return '0 B';
    const u = ['B', 'KB', 'MB', 'GB'];
    let i = 0;
    while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
    return `${Math.round(b * 10) / 10} ${u[i]}`;
};
const status = (c) => {
    if (!c.is_active) return { teks: 'Nonaktif', kelas: 'bg-slate-100 text-slate-600 border-slate-200' };
    if (c.is_expired) return { teks: 'Kedaluwarsa', kelas: 'bg-amber-50 text-amber-800 border-amber-200' };
    return { teks: 'Aktif', kelas: 'bg-emerald-50 text-emerald-700 border-emerald-200' };
};
const warnaStatusHttp = (s) => (s >= 500 ? 'text-rose-600' : s >= 400 ? 'text-amber-700' : 'text-emerald-700');
const inputKelas = 'w-full rounded-2xl border-slate-200 bg-slate-50 focus:bg-white focus:ring-blue-500 focus:border-blue-600 text-xs font-bold px-4 py-3 transition';
const labelKelas = 'text-[10px] font-extrabold text-slate-500 uppercase tracking-wider ms-1';
</script>

<template>
    <Head title="Integrasi API" />
    <AuthenticatedLayout>
        <div class="max-w-6xl mx-auto py-8 px-4 sm:px-6 space-y-6">
            <!-- Kepala -->
            <div class="flex flex-col md:flex-row md:items-end md:justify-between gap-4">
                <div class="space-y-1">
                    <Link :href="route('settings.index')" class="text-[11px] font-extrabold text-blue-600 uppercase tracking-wider hover:underline">&larr; Pengaturan</Link>
                    <h1 class="text-lg font-black text-slate-900 uppercase tracking-wider">Integrasi API</h1>
                    <p class="text-xs text-slate-500 font-semibold max-w-2xl">
                        Aplikasi lain yang boleh menarik data Surat &amp; Agenda, SKHPP, dan Pengajuan SC (baca saja), serta membaca dan menulis Penyimpanan PC Backup.
                        Setiap aplikasi memakai kunci sendiri dengan hak yang Anda tentukan.
                    </p>
                </div>
                <button type="button" @click="formBaru"
                    class="shrink-0 inline-flex items-center justify-center gap-2 px-5 py-3 rounded-2xl bg-blue-600 text-white text-xs font-extrabold uppercase tracking-wider hover:bg-blue-700 transition">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                    Tambah Aplikasi
                </button>
            </div>

            <!-- Alamat API & gembok -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div class="bg-white p-5 rounded-3xl border border-slate-200 shadow-xs space-y-2">
                    <p :class="labelKelas">Alamat dasar API</p>
                    <div class="flex items-center gap-2">
                        <code class="flex-1 text-xs font-mono font-bold text-slate-800 bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 break-all">{{ baseUrl }}</code>
                        <button type="button" @click="salin(baseUrl, 'url')" class="px-3 py-2.5 rounded-xl border border-slate-200 text-[10px] font-extrabold uppercase text-slate-600 hover:bg-slate-50">Salin</button>
                    </div>
                    <p class="text-[10px] text-slate-500 font-semibold">Header: <code class="font-mono">Authorization: Bearer &lt;kunci&gt;</code>. Panduan lengkap untuk pengembang aplikasi: <code class="font-mono">docs/API_V1.md</code>.</p>
                </div>

                <div class="p-5 rounded-3xl border shadow-xs flex items-start gap-3" :class="terbuka ? 'bg-emerald-50/60 border-emerald-200' : 'bg-white border-slate-200'">
                    <div class="w-10 h-10 shrink-0 rounded-2xl flex items-center justify-center" :class="terbuka ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                            <rect x="5" y="11" width="14" height="10" rx="2" />
                            <path v-if="terbuka" stroke-linecap="round" d="M8 11V7a4 4 0 0 1 7.5-2" />
                            <path v-else stroke-linecap="round" d="M8 11V7a4 4 0 0 1 8 0v4" />
                        </svg>
                    </div>
                    <div class="flex-1 space-y-1">
                        <p class="text-xs font-black text-slate-900 uppercase tracking-wider">{{ terbuka ? `Gembok terbuka (${sisaLabel})` : 'Gembok terkunci' }}</p>
                        <p class="text-[11px] text-slate-500 font-semibold">Menambah, mengubah, membuat kunci baru, mengaktifkan, dan menghapus aplikasi butuh kata sandi + OTP WhatsApp. Menonaktifkan aplikasi bisa kapan saja.</p>
                    </div>
                    <button v-if="!terbuka" type="button" @click="bukaGembok()" class="shrink-0 px-4 py-2.5 rounded-2xl bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-extrabold uppercase tracking-wider hover:bg-amber-100">Buka</button>
                    <button v-else type="button" @click="kunciLagi" class="shrink-0 px-4 py-2.5 rounded-2xl bg-slate-100 border border-slate-200 text-slate-700 text-[11px] font-extrabold uppercase tracking-wider hover:bg-slate-200">Kunci</button>
                </div>
            </div>

            <!-- Alamat ADMINTEL -->
            <form @submit.prevent="simpanAdmintel()" class="bg-white p-5 rounded-3xl border border-slate-200 shadow-xs space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <label for="admintel-url" :class="labelKelas">Alamat ADMINTEL (aplikasi pemohon)</label>
                    <span class="px-2 py-0.5 rounded-full border text-[10px] font-extrabold uppercase tracking-wider"
                        :class="admintelUrl ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-100 text-slate-600 border-slate-200'">{{ admintelUrl ? 'Dipakai' : 'Belum dipakai' }}</span>
                </div>
                <div class="flex flex-col sm:flex-row gap-2">
                    <input id="admintel-url" v-model="admintel.url" type="url" maxlength="200" placeholder="https://admintelv.my.id" :class="inputKelas" aria-describedby="admintel-ket">
                    <button :disabled="admintel.proses || admintel.url.trim() === (admintelUrl || '')"
                        class="shrink-0 px-5 py-3 rounded-2xl bg-blue-600 text-white text-xs font-extrabold uppercase tracking-wider hover:bg-blue-700 disabled:opacity-50">
                        {{ admintel.proses ? 'Memeriksa...' : 'Simpan' }}
                    </button>
                </div>
                <p v-if="admintel.galat" class="text-[11px] text-rose-600 font-semibold ms-1" role="alert">{{ admintel.galat }}</p>
                <p id="admintel-ket" class="text-[10px] text-slate-500 font-semibold ms-1">
                    Setelah diisi, QR dan WhatsApp permintaan foto mengarah ke alamat ini, dan halaman pemohon di SISINDEN dialihkan ke sana. Kosongkan untuk kembali ke halaman lama.
                </p>
            </form>

            <!-- Pembuka gembok -->
            <div v-if="gk.buka && !terbuka" class="p-5 rounded-3xl border border-amber-200 bg-amber-50/60 space-y-3">
                <p class="text-[11px] font-extrabold text-amber-900 uppercase tracking-wider">
                    {{ gk.langkah === 1 ? 'Langkah 1 dari 2: Konfirmasi kata sandi Anda' : 'Langkah 2 dari 2: Masukkan kode OTP WhatsApp' }}
                </p>
                <form v-if="gk.langkah === 1" @submit.prevent="kirimOtp" class="flex flex-col sm:flex-row gap-2">
                    <label for="api-password" class="sr-only">Kata sandi</label>
                    <input id="api-password" v-model="gk.password" type="password" autocomplete="current-password" required placeholder="Kata sandi akun Admin"
                        class="flex-1 rounded-2xl border-amber-200 bg-white focus:ring-amber-500 focus:border-amber-500 text-xs font-bold px-4 py-3">
                    <button :disabled="gk.proses || !gk.password" class="px-5 py-3 rounded-2xl bg-amber-600 text-white text-xs font-extrabold uppercase tracking-wider hover:bg-amber-700 disabled:opacity-50">
                        {{ gk.proses ? 'Mengirim...' : 'Kirim Kode OTP' }}
                    </button>
                </form>
                <form v-else @submit.prevent="verifikasiOtp" class="flex flex-col sm:flex-row gap-2">
                    <label for="api-kode" class="sr-only">Kode OTP</label>
                    <input id="api-kode" v-model="gk.kode" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required placeholder="6 digit kode"
                        class="flex-1 rounded-2xl border-amber-200 bg-white focus:ring-amber-500 focus:border-amber-500 text-sm font-extrabold tracking-[0.4em] px-4 py-3">
                    <button :disabled="gk.proses || gk.kode.length !== 6" class="px-5 py-3 rounded-2xl bg-amber-600 text-white text-xs font-extrabold uppercase tracking-wider hover:bg-amber-700 disabled:opacity-50">
                        {{ gk.proses ? 'Memeriksa...' : 'Buka Gembok' }}
                    </button>
                    <button type="button" @click="gk.langkah = 1; gk.pesan = ''" class="px-4 py-3 rounded-2xl text-[11px] font-extrabold text-amber-800 uppercase hover:underline">Kirim ulang</button>
                </form>
                <p v-if="gk.pesan" class="text-[11px] font-semibold" :class="gk.galat ? 'text-rose-600' : 'text-emerald-700'" role="status">{{ gk.pesan }}</p>
                <button type="button" @click="gk.buka = false" class="text-[11px] font-bold text-slate-500 hover:underline">Batal</button>
            </div>

            <!-- Daftar aplikasi -->
            <div v-if="!clients.length" class="bg-white p-10 rounded-3xl border border-dashed border-slate-300 text-center space-y-2">
                <p class="text-sm font-black text-slate-800">Belum ada aplikasi yang terhubung</p>
                <p class="text-xs text-slate-500 font-semibold">Tambahkan aplikasi, pilih hak aksesnya, lalu berikan kuncinya kepada pengelola aplikasi tersebut.</p>
            </div>

            <div v-for="c in clients" :key="c.id" class="bg-white p-5 rounded-3xl border border-slate-200 shadow-xs space-y-4">
                <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-3">
                    <div class="space-y-1 min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-sm font-black text-slate-900">{{ c.name }}</h2>
                            <span class="px-2 py-0.5 rounded-full border text-[10px] font-extrabold uppercase tracking-wider" :class="status(c).kelas">{{ status(c).teks }}</span>
                        </div>
                        <p v-if="c.description" class="text-xs text-slate-600">{{ c.description }}</p>
                        <p class="text-[11px] text-slate-500 font-semibold">
                            Kunci <code class="font-mono text-slate-700">{{ c.key_hint }}</code>
                            &middot; dibuat {{ fmtWaktu(c.created_at) }}<template v-if="c.created_by"> oleh {{ c.created_by }}</template>
                            <template v-if="c.expires_at"> &middot; berlaku s.d. {{ fmtWaktu(c.expires_at) }}</template>
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2 md:justify-end">
                        <button type="button" @click="formUbah(c)" class="px-3 py-2 rounded-xl border border-slate-200 text-[10px] font-extrabold uppercase tracking-wider text-slate-700 hover:bg-slate-50">Ubah</button>
                        <button type="button" @click="kunciBaru(c)" class="px-3 py-2 rounded-xl border border-slate-200 text-[10px] font-extrabold uppercase tracking-wider text-slate-700 hover:bg-slate-50">Kunci Baru</button>
                        <button type="button" @click="lihatAktivitas(c)" class="px-3 py-2 rounded-xl border border-slate-200 text-[10px] font-extrabold uppercase tracking-wider text-slate-700 hover:bg-slate-50">Aktivitas</button>
                        <button type="button" @click="ubahAktif(c)" class="px-3 py-2 rounded-xl border text-[10px] font-extrabold uppercase tracking-wider"
                            :class="c.is_active ? 'border-amber-200 text-amber-800 hover:bg-amber-50' : 'border-emerald-200 text-emerald-700 hover:bg-emerald-50'">
                            {{ c.is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                        </button>
                        <button type="button" @click="hapus(c)" class="px-3 py-2 rounded-xl border border-rose-200 text-[10px] font-extrabold uppercase tracking-wider text-rose-600 hover:bg-rose-50">Hapus</button>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-[11px]">
                    <div class="space-y-1.5">
                        <p :class="labelKelas">Hak akses</p>
                        <div class="flex flex-wrap gap-1.5">
                            <span v-for="s in c.scopes" :key="s" class="px-2 py-1 rounded-lg bg-blue-50 text-blue-800 font-bold" :title="s">{{ labelScope(s) }}</span>
                        </div>
                        <p class="text-slate-500 font-semibold">
                            {{ c.include_files ? 'Boleh unduh berkas' : 'Tanpa berkas' }} &middot;
                            <span :class="c.include_secret ? 'text-rose-600 font-extrabold' : ''">{{ c.include_secret ? 'Termasuk surat RAHASIA' : 'Tanpa surat RAHASIA' }}</span>
                        </p>
                    </div>
                    <div class="space-y-1.5">
                        <p :class="labelKelas">Penyimpanan &amp; jaringan</p>
                        <p v-if="!c.pc_ids.length" class="text-slate-500 font-semibold">Tidak ada akses penyimpanan</p>
                        <ul v-else class="space-y-0.5">
                            <li v-for="id in c.pc_ids" :key="id" class="font-bold text-slate-700">{{ namaPc(id) }}</li>
                        </ul>
                        <p class="text-slate-500 font-semibold">IP: {{ c.allowed_ips.length ? c.allowed_ips.join(', ') : 'dari mana saja' }}</p>
                    </div>
                    <div class="space-y-1.5">
                        <p :class="labelKelas">Pemakaian</p>
                        <p class="text-slate-700 font-bold">Terakhir: {{ fmtWaktu(c.last_used_at) }}<template v-if="c.last_ip"> dari {{ c.last_ip }}</template></p>
                        <p class="text-slate-500 font-semibold">24 jam: {{ c.requests_24h }} permintaan<template v-if="c.errors_24h">, <span class="text-amber-700">{{ c.errors_24h }} ditolak/galat</span></template></p>
                        <p class="text-slate-500 font-semibold break-all">
                            Webhook: {{ c.webhook_url || 'tidak dipakai' }}
                            <span v-if="c.failed_webhooks_7d" class="text-rose-600 font-extrabold"> &middot; {{ c.failed_webhooks_7d }} gagal (7 hari)</span>
                        </p>
                        <div v-if="c.webhook_url" class="flex gap-3">
                            <button type="button" @click="ujiWebhook(c)" class="text-[10px] font-extrabold uppercase text-blue-600 hover:underline">Kirim uji</button>
                            <button type="button" @click="rahasiaBaru(c)" class="text-[10px] font-extrabold uppercase text-blue-600 hover:underline">Rahasia baru</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Form tambah/ubah aplikasi -->
        <div v-if="form.buka" class="fixed inset-0 z-50 bg-slate-900/40 flex items-start justify-center overflow-y-auto p-4" @keydown.esc="form.buka = false">
            <form @submit.prevent="simpan" class="w-full max-w-2xl my-8 bg-white rounded-3xl shadow-xl p-6 space-y-5" role="dialog" aria-modal="true" aria-labelledby="judul-form-api">
                <div class="flex items-center justify-between">
                    <h2 id="judul-form-api" class="text-sm font-black text-slate-900 uppercase tracking-wider">{{ form.data.id ? 'Ubah Aplikasi' : 'Tambah Aplikasi' }}</h2>
                    <button type="button" @click="form.buka = false" class="text-slate-400 hover:text-slate-700" aria-label="Tutup">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" d="M6 6l12 12M18 6 6 18" /></svg>
                    </button>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div class="space-y-1.5 md:col-span-2">
                        <label for="api-nama" :class="labelKelas">Nama aplikasi</label>
                        <input id="api-nama" v-model="form.data.name" type="text" maxlength="120" required placeholder="Contoh: Server Arsip Lantamal V" :class="inputKelas">
                        <p v-if="form.errors.name" class="text-[11px] text-rose-600 font-semibold ms-1">{{ form.errors.name }}</p>
                    </div>
                    <div class="space-y-1.5 md:col-span-2">
                        <label for="api-ket" :class="labelKelas">Keterangan (opsional)</label>
                        <textarea id="api-ket" v-model="form.data.description" rows="2" maxlength="1000" placeholder="Pengelola, kegunaan, nomor kontak" :class="inputKelas"></textarea>
                    </div>
                </div>

                <fieldset class="space-y-2">
                    <legend :class="labelKelas">Hak akses</legend>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <label v-for="s in scopes" :key="s.key" class="flex items-start gap-2 p-3 rounded-2xl border cursor-pointer"
                            :class="form.data.scopes.includes(s.key) ? 'border-blue-300 bg-blue-50/60' : 'border-slate-200 hover:bg-slate-50'">
                            <input type="checkbox" :value="s.key" v-model="form.data.scopes" class="mt-0.5 rounded border-slate-300 text-blue-600">
                            <span class="text-[11px] font-bold text-slate-800">{{ s.label }}
                                <span v-if="s.key === 'storage.delete'" class="block text-[10px] font-semibold text-rose-600">Berkas & folder bisa dihapus permanen.</span>
                            </span>
                        </label>
                    </div>
                    <p v-if="form.errors.scopes" class="text-[11px] text-rose-600 font-semibold ms-1">{{ form.errors.scopes }}</p>
                </fieldset>

                <fieldset v-if="pakaiPenyimpanan" class="space-y-2">
                    <legend :class="labelKelas">Penyimpanan PC yang boleh diakses</legend>
                    <div class="max-h-48 overflow-y-auto rounded-2xl border border-slate-200 divide-y divide-slate-100">
                        <label v-for="pc in pcs" :key="pc.id" class="flex items-center gap-2 px-4 py-2.5 cursor-pointer hover:bg-slate-50">
                            <input type="checkbox" :value="pc.id" v-model="form.data.pc_ids" class="rounded border-slate-300 text-blue-600">
                            <span class="text-[11px] font-bold text-slate-800">{{ pc.name }}</span>
                            <span v-if="pc.owner" class="text-[11px] text-slate-500">{{ pc.owner }}</span>
                        </label>
                        <p v-if="!pcs.length" class="px-4 py-3 text-[11px] text-slate-500">Belum ada penyimpanan PC.</p>
                    </div>
                    <p v-if="form.errors.pc_ids" class="text-[11px] text-rose-600 font-semibold ms-1">{{ form.errors.pc_ids }}</p>
                </fieldset>

                <div class="space-y-2">
                    <label class="flex items-start gap-2 text-[11px] font-bold text-slate-700">
                        <input type="checkbox" v-model="form.data.include_files" class="mt-0.5 rounded border-slate-300 text-blue-600">
                        <span>Boleh mengunduh berkas data (PDF arsip surat, naskah SKHPP, pas foto SKHPP)</span>
                    </label>
                    <label class="flex items-start gap-2 text-[11px] font-bold text-slate-700">
                        <input type="checkbox" v-model="form.data.include_secret" class="mt-0.5 rounded border-slate-300 text-rose-600">
                        <span>Sertakan surat & nomor surat <span class="text-rose-600">RAHASIA</span>
                            <span class="block text-[10px] font-semibold text-slate-500">Bila tidak dicentang, surat RAHASIA tidak terlihat sama sekali oleh aplikasi ini.</span>
                        </span>
                    </label>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div class="space-y-1.5">
                        <label for="api-ip" :class="labelKelas">Batas IP (opsional)</label>
                        <textarea id="api-ip" v-model="form.data.allowed_ips_text" rows="3" placeholder="Satu per baris, mis. 103.10.20.30 atau 10.0.0.0/24" :class="inputKelas + ' font-mono'"></textarea>
                        <p v-if="form.errors.allowed_ips" class="text-[11px] text-rose-600 font-semibold ms-1">{{ form.errors.allowed_ips }}</p>
                        <p v-else class="text-[10px] text-slate-400 ms-1">Kosong = boleh dari mana saja.</p>
                    </div>
                    <div class="space-y-4">
                        <div class="space-y-1.5">
                            <label for="api-hook" :class="labelKelas">URL webhook (opsional)</label>
                            <input id="api-hook" v-model="form.data.webhook_url" type="url" maxlength="500" placeholder="https://aplikasi-lain/sisinden-webhook" :class="inputKelas">
                            <p v-if="form.errors.webhook_url" class="text-[11px] text-rose-600 font-semibold ms-1">{{ form.errors.webhook_url }}</p>
                            <p v-else class="text-[10px] text-slate-400 ms-1">Diberi tahu saat data berubah (tanpa isi data).</p>
                        </div>
                        <div class="space-y-1.5">
                            <label for="api-exp" :class="labelKelas">Berlaku sampai (opsional)</label>
                            <input id="api-exp" v-model="form.data.expires_at" type="date" :class="inputKelas">
                            <p v-if="form.errors.expires_at" class="text-[11px] text-rose-600 font-semibold ms-1">{{ form.errors.expires_at }}</p>
                        </div>
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
                    <button type="button" @click="form.buka = false" class="px-5 py-3 rounded-2xl text-xs font-extrabold uppercase tracking-wider text-slate-600 hover:bg-slate-100">Batal</button>
                    <button :disabled="form.proses" class="px-6 py-3 rounded-2xl bg-blue-600 text-white text-xs font-extrabold uppercase tracking-wider hover:bg-blue-700 disabled:opacity-50">
                        {{ form.proses ? 'Menyimpan...' : (form.data.id ? 'Simpan Perubahan' : 'Buat & Tampilkan Kunci') }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Kunci / rahasia: tampil sekali -->
        <div v-if="rahasia" class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
            <div class="w-full max-w-xl bg-white rounded-3xl shadow-xl p-6 space-y-4" role="dialog" aria-modal="true" aria-labelledby="judul-rahasia">
                <h2 id="judul-rahasia" class="text-sm font-black text-slate-900 uppercase tracking-wider">{{ rahasia.judul }}</h2>
                <p class="text-[11px] font-bold text-amber-800 bg-amber-50 border border-amber-200 rounded-2xl px-4 py-3">
                    Salin sekarang dan serahkan lewat jalur aman. Kunci ini hanya ditampilkan sekali dan tidak tersimpan dalam bentuk asli di SISINDEN.
                </p>
                <div v-if="rahasia.key" class="space-y-1.5">
                    <p :class="labelKelas">Kunci API</p>
                    <div class="flex gap-2">
                        <code class="flex-1 text-[11px] font-mono font-bold text-slate-900 bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 break-all select-all">{{ rahasia.key }}</code>
                        <button type="button" @click="salin(rahasia.key, 'key')" class="px-3 rounded-xl border border-slate-200 text-[10px] font-extrabold uppercase text-slate-700 hover:bg-slate-50">{{ tersalin === 'key' ? 'Tersalin' : 'Salin' }}</button>
                    </div>
                </div>
                <div v-if="rahasia.secret" class="space-y-1.5">
                    <p :class="labelKelas">Rahasia webhook (untuk memeriksa tanda tangan)</p>
                    <div class="flex gap-2">
                        <code class="flex-1 text-[11px] font-mono font-bold text-slate-900 bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 break-all select-all">{{ rahasia.secret }}</code>
                        <button type="button" @click="salin(rahasia.secret, 'secret')" class="px-3 rounded-xl border border-slate-200 text-[10px] font-extrabold uppercase text-slate-700 hover:bg-slate-50">{{ tersalin === 'secret' ? 'Tersalin' : 'Salin' }}</button>
                    </div>
                </div>
                <div class="flex justify-end">
                    <button type="button" @click="tutupRahasia" class="px-6 py-3 rounded-2xl bg-slate-900 text-white text-xs font-extrabold uppercase tracking-wider hover:bg-slate-700">Sudah Disalin, Tutup</button>
                </div>
            </div>
        </div>

        <!-- Aktivitas -->
        <div v-if="aktivitas" class="fixed inset-0 z-50 bg-slate-900/40 flex justify-end" @click.self="aktivitas = null">
            <div class="w-full max-w-2xl h-full bg-white shadow-xl flex flex-col" role="dialog" aria-modal="true" aria-labelledby="judul-aktivitas">
                <div class="p-5 border-b border-slate-100 flex items-center justify-between">
                    <div>
                        <h2 id="judul-aktivitas" class="text-sm font-black text-slate-900 uppercase tracking-wider">Aktivitas</h2>
                        <p class="text-[11px] text-slate-500 font-semibold">{{ aktivitas.client.name }}</p>
                    </div>
                    <button type="button" @click="aktivitas = null" class="text-slate-400 hover:text-slate-700" aria-label="Tutup">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" d="M6 6l12 12M18 6 6 18" /></svg>
                    </button>
                </div>
                <div class="px-5 pt-3 flex gap-2">
                    <button type="button" @click="aktivitas.tab = 'logs'" class="px-3 py-2 rounded-xl text-[10px] font-extrabold uppercase tracking-wider"
                        :class="aktivitas.tab === 'logs' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'">Permintaan (100 terakhir)</button>
                    <button type="button" @click="aktivitas.tab = 'hooks'" class="px-3 py-2 rounded-xl text-[10px] font-extrabold uppercase tracking-wider"
                        :class="aktivitas.tab === 'hooks' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'">Webhook (50 terakhir)</button>
                </div>
                <div class="flex-1 overflow-y-auto p-5">
                    <p v-if="aktivitas.memuat" class="text-xs text-slate-500">Memuat...</p>
                    <template v-else-if="aktivitas.tab === 'logs'">
                        <p v-if="!aktivitas.logs.length" class="text-xs text-slate-500">Belum ada permintaan.</p>
                        <table v-else class="w-full text-[11px]">
                            <thead><tr class="text-left text-[10px] uppercase tracking-wider text-slate-400">
                                <th class="py-1.5 pe-2">Waktu</th><th class="pe-2">Permintaan</th><th class="pe-2">Status</th><th class="text-right">Ukuran</th>
                            </tr></thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="(l, i) in aktivitas.logs" :key="i">
                                    <td class="py-1.5 pe-2 whitespace-nowrap text-slate-500">{{ fmtWaktu(l.at) }}</td>
                                    <td class="pe-2 font-mono text-slate-800 break-all">{{ l.method }} {{ l.path }}<span class="block text-[10px] text-slate-400">{{ l.ip }} &middot; {{ l.duration_ms }} ms</span></td>
                                    <td class="pe-2 font-extrabold" :class="warnaStatusHttp(l.status)">{{ l.status }}</td>
                                    <td class="text-right text-slate-500 whitespace-nowrap">{{ fmtBytes(l.bytes) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </template>
                    <template v-else>
                        <p v-if="!aktivitas.deliveries.length" class="text-xs text-slate-500">Belum ada kiriman webhook.</p>
                        <ul v-else class="space-y-2">
                            <li v-for="d in aktivitas.deliveries" :key="d.id" class="p-3 rounded-2xl border border-slate-200 text-[11px] space-y-0.5">
                                <div class="flex justify-between gap-2">
                                    <span class="font-extrabold text-slate-800">#{{ d.id }} {{ d.event }} <span class="font-semibold text-slate-500">{{ (d.modules || []).join(', ') }}</span></span>
                                    <span class="font-extrabold uppercase" :class="d.status === 'sent' ? 'text-emerald-700' : d.status === 'failed' ? 'text-rose-600' : 'text-amber-700'">
                                        {{ d.status === 'sent' ? 'Terkirim' : d.status === 'failed' ? 'Gagal' : 'Menunggu' }}
                                    </span>
                                </div>
                                <p class="text-slate-500">{{ fmtWaktu(d.at) }} &middot; {{ d.attempts }} percobaan<template v-if="d.response_status"> &middot; HTTP {{ d.response_status }}</template></p>
                                <p v-if="d.last_error" class="text-rose-600 break-all">{{ d.last_error }}</p>
                                <p v-if="d.status === 'pending' && d.next_attempt_at" class="text-slate-500">Dicoba lagi {{ fmtWaktu(d.next_attempt_at) }}</p>
                            </li>
                        </ul>
                    </template>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
