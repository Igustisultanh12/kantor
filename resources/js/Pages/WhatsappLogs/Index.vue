<script setup>
// Log WhatsApp (khusus admin): setiap pesan yang dikirim lewat gateway WA, terkirim atau gagal.
// Klik nomor untuk melihat pemilik nomor dan isi pesan (kode OTP/token disamarkan).
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, reactive, ref } from 'vue';

const props = defineProps({
    logs: Object,
    filters: Object,
    counts: Object,
    belumMigrasi: Boolean,
});

const form = reactive({
    search: props.filters.search || '',
    status: props.filters.status || '',
    from: props.filters.from || '',
    to: props.filters.to || '',
});

const query = () => Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '' && v !== null));
const apply = () => router.get(route('whatsapp-logs.index'), query(), { preserveState: true, preserveScroll: true, replace: true });
const reset = () => { Object.keys(form).forEach((k) => (form[k] = '')); apply(); };
const pilihStatus = (s) => { form.status = form.status === s ? '' : s; apply(); };
const hasFilter = computed(() => Object.values(form).some((v) => v !== '' && v !== null));

const dt = (iso) => (iso ? new Date(iso).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'medium' }) : '-');

const STATUS = {
    terkirim: { label: 'Terkirim', badge: 'bg-emerald-50 text-emerald-700', card: 'border-emerald-200' },
    tidak_pasti: { label: 'Tidak pasti', badge: 'bg-amber-50 text-amber-700', card: 'border-amber-200' },
    gagal: { label: 'Gagal', badge: 'bg-red-50 text-red-700', card: 'border-red-200' },
};

// Rincian pesan: diambil saat nomor diklik.
const terbuka = ref(false);
const pesan = ref(null);
const rincian = ref(null);
const galat = ref(false);
const buka = async (l) => {
    pesan.value = l;
    rincian.value = null;
    galat.value = false;
    terbuka.value = true;
    try {
        const { data } = await axios.get(route('whatsapp-logs.show', l.id));
        if (pesan.value === l) rincian.value = data; // abaikan balasan untuk pesan yang sudah ditinggalkan
    } catch {
        if (pesan.value === l) galat.value = true;
    }
};
</script>

<template>
    <Head title="Log WhatsApp - SINDEN" />
    <AuthenticatedLayout>
        <div class="space-y-5 font-sans">
            <div class="bg-white p-5 sm:p-6 rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs">
                <h2 class="font-extrabold text-lg text-slate-900">Log WhatsApp</h2>
                <p class="text-xs text-slate-500 mt-0.5 max-w-2xl">
                    Setiap pesan yang dikirim sistem lewat gateway WhatsApp: OTP, notifikasi, dan aktivasi akun.
                    Klik nomor untuk melihat nama penerima dan isi pesan; kode OTP dan token disamarkan. Log lebih dari 90 hari dihapus otomatis.
                </p>
            </div>

            <div v-if="belumMigrasi" class="bg-amber-50 border border-amber-200 text-amber-800 text-sm rounded-2xl p-4">
                Tabel log belum dibuat. Jalankan <code class="font-mono">php artisan migrate</code> di server.
            </div>

            <!-- Ringkasan -->
            <div class="grid grid-cols-3 gap-3">
                <button
                    v-for="(s, key) in STATUS"
                    :key="key"
                    type="button"
                    class="bg-white rounded-2xl border p-4 text-left cursor-pointer transition hover:shadow-sm"
                    :class="form.status === key ? s.card + ' ring-2 ring-offset-1 ring-blue-500/30' : 'border-[#E2E8F0]'"
                    :aria-pressed="form.status === key"
                    @click="pilihStatus(key)"
                >
                    <p class="text-xs font-semibold text-slate-500">{{ s.label }}</p>
                    <p class="text-2xl font-extrabold text-slate-900 tabular-nums mt-1">{{ (counts[key] || 0).toLocaleString('id-ID') }}</p>
                </button>
            </div>

            <!-- Filter -->
            <form class="bg-white p-4 sm:p-5 rounded-2xl border border-[#E2E8F0] grid grid-cols-2 md:grid-cols-5 gap-3 items-end" @submit.prevent="apply">
                <label class="col-span-2 text-xs font-semibold text-slate-600">Cari
                    <input v-model="form.search" type="search" placeholder="Nomor, judul pesan, asal, error, nama" class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                </label>
                <label class="text-xs font-semibold text-slate-600">Status
                    <select v-model="form.status" class="mt-1 w-full rounded-xl border-slate-200 text-sm">
                        <option value="">Semua</option>
                        <option value="terkirim">Terkirim</option>
                        <option value="tidak_pasti">Tidak pasti</option>
                        <option value="gagal">Gagal</option>
                    </select>
                </label>
                <label class="text-xs font-semibold text-slate-600">Dari
                    <input v-model="form.from" type="date" class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                </label>
                <label class="text-xs font-semibold text-slate-600">Sampai
                    <input v-model="form.to" type="date" class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                </label>
                <div class="col-span-2 md:col-span-5 flex gap-2 justify-end">
                    <button v-if="hasFilter" type="button" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-50 cursor-pointer" @click="reset">Hapus filter</button>
                    <button type="submit" class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold cursor-pointer">Terapkan</button>
                </div>
            </form>

            <!-- Daftar -->
            <div class="bg-white rounded-2xl border border-[#E2E8F0] overflow-hidden">
                <div class="px-5 py-3 border-b border-slate-100 text-xs text-slate-500">{{ logs.total?.toLocaleString('id-ID') || 0 }} pesan</div>
                <ul class="divide-y divide-slate-100">
                    <li v-for="l in logs.data" :key="l.id" class="px-5 py-3.5 flex flex-col lg:flex-row lg:items-start gap-2 lg:gap-6">
                        <div class="lg:w-40 shrink-0 text-xs text-slate-500 tabular-nums">{{ dt(l.at) }}</div>
                        <div class="lg:w-40 shrink-0 text-sm font-semibold tabular-nums">
                            <button type="button" class="text-blue-700 hover:underline cursor-pointer text-left" aria-haspopup="dialog" @click="buka(l)">{{ l.phone || 'Tanpa nomor' }}</button>
                        </div>
                        <div class="flex-1 min-w-0">
                            <p class="text-sm text-slate-800 break-words">{{ l.summary || '(tanpa judul)' }}</p>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Asal: {{ l.source || '-' }}<template v-if="l.user"> · dipicu {{ l.user }}</template><template v-if="l.essential"> · pesan wajib</template>
                            </p>
                            <p v-if="l.error" class="text-xs text-red-600 mt-1 break-words">{{ l.error }}</p>
                        </div>
                        <span class="self-start shrink-0 px-2 py-0.5 rounded-full text-[11px] font-semibold" :class="STATUS[l.status]?.badge || 'bg-slate-100 text-slate-600'">
                            {{ STATUS[l.status]?.label || l.status }}
                        </span>
                    </li>
                    <li v-if="logs.data.length === 0" class="px-5 py-10 text-center text-sm text-slate-500">
                        Belum ada pesan{{ hasFilter ? ' yang cocok dengan filter' : '' }}.
                    </li>
                </ul>

                <nav v-if="logs.last_page > 1" class="px-5 py-3 border-t border-slate-100 flex flex-wrap gap-1.5" aria-label="Halaman">
                    <button
                        v-for="link in logs.links"
                        :key="link.label"
                        type="button"
                        :disabled="!link.url"
                        class="min-w-9 px-2.5 py-1.5 rounded-lg text-xs cursor-pointer disabled:opacity-40 disabled:cursor-default"
                        :class="link.active ? 'bg-blue-600 text-white' : 'text-slate-700 hover:bg-slate-100'"
                        @click="link.url && router.visit(link.url, { preserveScroll: true })"
                        v-html="link.label"
                    ></button>
                </nav>
            </div>
        </div>

        <Modal :show="terbuka" max-width="lg" @close="terbuka = false">
            <div v-if="pesan" class="p-5 sm:p-6 space-y-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="font-extrabold text-base text-slate-900 tabular-nums">{{ pesan.phone || 'Tanpa nomor' }}</h2>
                        <p class="text-xs text-slate-500 mt-0.5">{{ dt(pesan.at) }}</p>
                    </div>
                    <span class="shrink-0 px-2 py-0.5 rounded-full text-[11px] font-semibold" :class="STATUS[pesan.status]?.badge || 'bg-slate-100 text-slate-600'">
                        {{ STATUS[pesan.status]?.label || pesan.status }}
                    </span>
                </div>

                <p v-if="galat" role="alert" class="text-sm text-red-600">Rincian pesan gagal dimuat. Tutup lalu coba lagi.</p>
                <p v-else-if="!rincian" role="status" class="text-sm text-slate-500">Memuat…</p>
                <template v-else>
                    <section>
                        <h3 class="text-xs font-semibold text-slate-500">Penerima</h3>
                        <ul v-if="rincian.penerima.length" class="mt-1 space-y-1">
                            <li v-for="p in rincian.penerima" :key="p.nama + p.sebagai" class="text-sm">
                                <span class="font-semibold text-slate-900">{{ p.nama }}</span>
                                <span class="text-xs text-slate-500"> · {{ p.sebagai }}</span>
                            </li>
                        </ul>
                        <p v-else class="mt-1 text-sm text-slate-500">Nomor ini tidak ditemukan di data SINDEN.</p>
                    </section>
                    <section>
                        <h3 class="text-xs font-semibold text-slate-500">Isi pesan</h3>
                        <p v-if="rincian.isi" class="mt-1 max-h-80 overflow-y-auto rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-800 whitespace-pre-wrap break-words">{{ rincian.isi }}</p>
                        <p v-else class="mt-1 text-sm text-slate-500">Isi pesan ini tidak tersimpan. Hanya pesan yang dikirim setelah fitur ini dipasang yang isinya bisa dilihat.</p>
                    </section>
                </template>

                <div class="flex justify-end">
                    <button type="button" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-50 cursor-pointer" @click="terbuka = false">Tutup</button>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
