<script setup>
// Log WhatsApp (khusus admin): setiap pesan yang dikirim lewat gateway WA, terkirim atau gagal.
// Dikelompokkan per nomor; klik nomor untuk melihat penerima, isi pesan, dan waktunya (kode OTP/token disamarkan).
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, reactive, ref, watch } from 'vue';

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

// Pesan per nomor: diambil saat baris nomor dibuka.
const grup = ref({}); // kunci nomor -> { buka, memuat, galat, penerima, pesan }
const kunci = (n) => n.phone || 'tanpa-nomor';
const bukaGrup = async (n) => {
    const k = kunci(n);
    if (grup.value[k]?.pesan) { grup.value[k].buka = !grup.value[k].buka; return; }
    if (grup.value[k]?.memuat) return;
    const semua = grup.value; // filter/halaman bisa berganti selagi memuat; balasan lama tidak dipakai
    semua[k] = { buka: true, memuat: true };
    try {
        const { data } = await axios.get(route('whatsapp-logs.nomor'), { params: { ...props.filters, phone: n.phone } });
        semua[k] = { buka: semua[k].buka, ...data };
    } catch {
        semua[k] = { buka: true, galat: true };
    }
};
watch(() => props.logs, () => { grup.value = {}; });
</script>

<template>
    <Head title="Log WhatsApp - SINDEN" />
    <AuthenticatedLayout>
        <div class="space-y-5 font-sans">
            <div class="bg-white p-5 sm:p-6 rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs">
                <h2 class="font-extrabold text-lg text-slate-900">Log WhatsApp</h2>
                <p class="text-xs text-slate-500 mt-0.5 max-w-2xl">
                    Setiap pesan yang dikirim sistem lewat gateway WhatsApp: OTP, notifikasi, dan aktivasi akun.
                    Klik nomor untuk melihat penerima, isi pesan, dan waktu kirimnya; kode OTP dan token disamarkan. Log lebih dari 90 hari dihapus otomatis.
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
                    <input v-model="form.search" type="search" placeholder="Nama penerima, nomor, atau judul pesan" class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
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
                <div class="px-5 py-3 border-b border-slate-100 text-xs text-slate-500">{{ (logs.total || 0).toLocaleString('id-ID') }} nomor</div>
                <ul class="divide-y divide-slate-100">
                    <li v-for="n in logs.data" :key="kunci(n)">
                        <button type="button" class="w-full px-5 py-3 flex items-center gap-3 lg:gap-6 text-left cursor-pointer hover:bg-slate-50/60" :aria-expanded="!!grup[kunci(n)]?.buka" @click="bukaGrup(n)">
                            <svg class="w-4 h-4 shrink-0 text-slate-400" :class="grup[kunci(n)]?.buka ? 'rotate-90' : ''" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" /></svg>
                            <span class="flex-1 min-w-0 lg:flex lg:items-center lg:gap-6">
                                <span class="block lg:w-40 shrink-0 text-sm font-semibold text-slate-900 tabular-nums">{{ n.phone || 'Tanpa nomor' }}</span>
                                <span class="block flex-1 min-w-0 text-sm text-slate-600 truncate">{{ n.terakhir.summary || '(tanpa judul)' }}</span>
                                <span class="block shrink-0 text-xs text-slate-500 tabular-nums">{{ dt(n.terakhir.at) }}</span>
                            </span>
                            <span class="shrink-0 flex flex-wrap justify-end gap-1.5 lg:w-60">
                                <span v-if="n.gagal" class="px-2 py-0.5 rounded-full text-[11px] font-semibold" :class="STATUS.gagal.badge">{{ n.gagal }} gagal</span>
                                <span v-if="n.tidak_pasti" class="px-2 py-0.5 rounded-full text-[11px] font-semibold" :class="STATUS.tidak_pasti.badge">{{ n.tidak_pasti }} tidak pasti</span>
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-600">{{ n.jumlah }} pesan</span>
                            </span>
                        </button>

                        <div v-if="grup[kunci(n)]?.buka" class="px-5 pb-4 lg:pl-12">
                            <p v-if="grup[kunci(n)].galat" role="alert" class="text-sm text-red-600">Pesan gagal dimuat. Klik nomornya untuk mencoba lagi.</p>
                            <p v-else-if="grup[kunci(n)].memuat" role="status" class="text-sm text-slate-500">Memuat…</p>
                            <template v-else>
                                <p v-if="n.phone" class="text-xs text-slate-600 mb-2">
                                    <template v-if="grup[kunci(n)].penerima.length">Penerima: <template v-for="(p, i) in grup[kunci(n)].penerima" :key="p.nama + p.sebagai"><template v-if="i">, </template><span class="font-semibold text-slate-900">{{ p.nama }}</span> ({{ p.sebagai }})</template></template>
                                    <template v-else>Nomor ini tidak ditemukan di data SINDEN.</template>
                                </p>
                                <ul class="rounded-xl border border-slate-200 divide-y divide-slate-100 max-h-[32rem] overflow-y-auto">
                                    <li v-for="l in grup[kunci(n)].pesan" :key="l.id" class="px-4 py-2.5 flex flex-col lg:flex-row lg:items-start gap-1 lg:gap-5">
                                        <span class="lg:w-40 shrink-0 text-xs text-slate-500 tabular-nums lg:mt-0.5">{{ dt(l.at) }}</span>
                                        <div class="flex-1 min-w-0">
                                            <p class="text-sm text-slate-800 whitespace-pre-wrap break-words">{{ l.isi || l.summary || '(tanpa judul)' }}</p>
                                            <p v-if="!l.isi" class="text-xs text-slate-500 mt-0.5">Isi lengkap pesan ini tidak tersimpan.</p>
                                            <p class="text-xs text-slate-500 mt-0.5">
                                                Asal: {{ l.source || '-' }}<template v-if="l.user"> · dipicu {{ l.user }}</template><template v-if="l.essential"> · pesan wajib</template>
                                            </p>
                                            <p v-if="l.error" class="text-xs text-red-600 mt-0.5 break-words">{{ l.error }}</p>
                                        </div>
                                        <span class="self-start shrink-0 px-2 py-0.5 rounded-full text-[11px] font-semibold" :class="STATUS[l.status]?.badge || 'bg-slate-100 text-slate-600'">
                                            {{ STATUS[l.status]?.label || l.status }}
                                        </span>
                                    </li>
                                </ul>
                                <p v-if="n.jumlah > grup[kunci(n)].pesan.length" class="text-xs text-slate-500 mt-2">Menampilkan {{ grup[kunci(n)].pesan.length }} pesan terbaru dari {{ n.jumlah }}. Pakai filter tanggal untuk melihat yang lebih lama.</p>
                            </template>
                        </div>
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
    </AuthenticatedLayout>
</template>
