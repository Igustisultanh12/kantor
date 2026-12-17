<script setup>
// Petugas membalas live chat pemohon dari ADMINTEL. Data diambil sendiri (bukan lewat muat ulang Inertia) supaya
// pesan baru tetap masuk saat petugas sedang mengetik.
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { aturSuara, suaraAktif } from '@/Utils/chatPemohonSuara';
import { ask, notify } from '@/Utils/dialog';
import { Head, Link } from '@inertiajs/vue3';
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';

const props = defineProps({ awal: { type: Array, default: () => [] }, idAwal: Number });

const status = ref('terbuka');
const daftar = ref(props.awal);
const id = ref(props.idAwal || null);
const chat = ref(null);
const isi = ref('');
const mengirim = ref(false);
const kotak = ref(null);
const suara = ref(suaraAktif());
const gantiSuara = () => { suara.value = !suara.value; aturSuara(suara.value); };

const keBawah = () => nextTick(() => { if (kotak.value) kotak.value.scrollTop = kotak.value.scrollHeight; });

let urutan = 0;
const muat = async () => {
    const ini = ++urutan;
    const { data } = await axios.get(route('chat-pemohon.data'), { params: { status: status.value, id: id.value || undefined } });
    if (ini !== urutan) return; // jawaban lama: petugas sudah pindah percakapan
    const terakhir = chat.value?.id === data.chat?.id ? chat.value?.pesan.at(-1)?.id : null;
    daftar.value = data.daftar;
    chat.value = data.chat;
    if (data.chat && data.chat.pesan.at(-1)?.id !== terakhir) keBawah();
};
const perbarui = () => { if (!document.hidden) muat().catch(() => {}); }; // gagal sebentar: dicoba lagi pada giliran berikutnya
const gagal = (e, pesan) => notify(Object.values(e.response?.data?.errors || {})[0]?.[0] || pesan, 'error');

const buka = (c) => { id.value = c.id; isi.value = ''; muat().catch((e) => gagal(e, 'Gagal membuka percakapan.')); };
const tutup = () => { id.value = null; chat.value = null; urutan++; };
const pilihStatus = (s) => { status.value = s; tutup(); muat().catch((e) => gagal(e, 'Gagal memuat daftar.')); };

const kirim = async () => {
    if (!isi.value.trim() || mengirim.value) return;
    const tujuan = id.value;
    mengirim.value = true;
    try {
        await axios.post(route('chat-pemohon.balas', tujuan), { isi: isi.value });
        if (id.value === tujuan) isi.value = '';
        status.value = 'terbuka';
        perbarui();
    } catch (e) {
        gagal(e, 'Balasan gagal dikirim. Coba lagi.');
    } finally {
        mengirim.value = false;
    }
};
const ubahStatus = async (s) => {
    if (s === 'selesai' && !(await ask('Tandai percakapan ini selesai? Bila pemohon menulis lagi, percakapan terbuka kembali.', { confirmText: 'Selesai' }))) return;
    try {
        await axios.post(route('chat-pemohon.status', id.value), { status: s });
        if (s === 'selesai') tutup(); else status.value = s;
        perbarui();
    } catch (e) {
        gagal(e, 'Gagal mengubah status.');
    }
};
const enter = (e) => { if (!e.shiftKey && !e.isComposing) { e.preventDefault(); kirim(); } };

const waktu = (iso) => {
    if (!iso) return '';
    const d = new Date(iso);
    const jam = d.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
    return d.toDateString() === new Date().toDateString() ? jam : `${d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short' })}, ${jam}`;
};

const saatRealtime = (e) => { if (e.detail.modules.includes('chatpemohon')) perbarui(); };
let pewaktu;
onMounted(() => {
    if (id.value) perbarui();
    window.addEventListener('sinden:realtime', saatRealtime);
    document.addEventListener('visibilitychange', perbarui);
    pewaktu = setInterval(perbarui, 5000); // cadangan bila realtime mati
});
onBeforeUnmount(() => {
    window.removeEventListener('sinden:realtime', saatRealtime);
    document.removeEventListener('visibilitychange', perbarui);
    clearInterval(pewaktu);
});

const btn = 'inline-flex items-center justify-center h-10 px-4 rounded-xl text-sm font-semibold transition cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed';
</script>

<template>
    <Head title="Chat Pemohon - SINDEN" />
    <AuthenticatedLayout>
        <div class="py-6 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-5">
            <div class="bg-white p-5 sm:p-6 rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs">
                <div class="flex items-center justify-between gap-3">
                    <h1 class="font-extrabold text-lg text-slate-900">Chat Pemohon</h1>
                    <button type="button" class="shrink-0 h-9 px-3 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-semibold cursor-pointer" :aria-pressed="suara" @click="gantiSuara">{{ suara ? 'Suara: nyala' : 'Suara: mati' }}</button>
                </div>
                <p class="text-xs text-slate-500 mt-0.5">Pesan dari pemohon di ADMINTEL. Nama Anda tidak terlihat oleh pemohon. Percakapan yang tidak aktif 90 hari dihapus otomatis.</p>
            </div>

            <div class="bg-white rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs overflow-hidden lg:grid lg:grid-cols-[20rem_1fr] h-[calc(100dvh-17rem)] min-h-[28rem]">
                <!-- Daftar -->
                <div class="flex flex-col min-h-0 h-full lg:border-r border-slate-100" :class="id ? 'hidden lg:flex' : ''">
                    <div class="flex gap-1 p-3 border-b border-slate-100">
                        <button v-for="s in [['terbuka', 'Terbuka'], ['selesai', 'Selesai']]" :key="s[0]" type="button" class="flex-1 h-9 rounded-lg text-xs font-semibold transition cursor-pointer"
                            :class="status === s[0] ? 'bg-blue-600 text-white' : 'text-slate-600 hover:bg-slate-100'" :aria-pressed="status === s[0]" @click="pilihStatus(s[0])">{{ s[1] }}</button>
                    </div>
                    <ul class="flex-1 overflow-y-auto divide-y divide-slate-100">
                        <li v-for="c in daftar" :key="c.id">
                            <button type="button" class="w-full text-left px-4 py-3 transition cursor-pointer" :class="c.id === id ? 'bg-blue-50' : 'hover:bg-slate-50'" @click="buka(c)">
                                <span class="flex items-center justify-between gap-2">
                                    <span class="text-sm text-slate-900 truncate" :class="c.belum_dibaca ? 'font-bold' : 'font-semibold'">{{ c.nama }}</span>
                                    <span v-if="c.belum_dibaca" class="shrink-0 min-w-5 h-5 px-1.5 rounded-full bg-blue-600 text-white text-[11px] font-bold inline-flex items-center justify-center" :aria-label="`${c.belum_dibaca} pesan belum dibaca`">{{ c.belum_dibaca }}</span>
                                </span>
                                <span class="mt-1 flex items-center justify-between gap-2 text-xs">
                                    <span :class="c.terverifikasi ? 'text-emerald-700' : 'text-amber-700'">{{ c.terverifikasi ? 'Identitas cocok' : 'Tamu' }}</span>
                                    <span class="text-slate-400">{{ waktu(c.waktu) }}</span>
                                </span>
                            </button>
                        </li>
                        <li v-if="!daftar.length" class="px-4 py-10 text-center text-sm text-slate-500">{{ status === 'terbuka' ? 'Belum ada chat yang terbuka.' : 'Belum ada chat yang selesai.' }}</li>
                    </ul>
                </div>

                <!-- Percakapan -->
                <div v-if="chat" class="flex flex-col min-h-0 h-full">
                    <div class="flex flex-wrap items-center justify-between gap-2 px-4 sm:px-5 py-3 border-b border-slate-100">
                        <div class="min-w-0 flex items-center gap-2">
                            <button type="button" class="lg:hidden w-8 h-8 inline-flex items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer" aria-label="Kembali ke daftar" @click="tutup">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
                            </button>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900 truncate">{{ chat.nama }}</p>
                                <p v-if="chat.no_wa" class="text-xs text-slate-500">WA {{ chat.no_wa }}</p>
                            </div>
                        </div>
                        <div class="flex gap-1.5">
                            <Link v-if="chat.skhpp_id" :href="route('skhpp.show', chat.skhpp_id)" class="inline-flex items-center h-8 px-2.5 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-medium">Lihat SKHPP</Link>
                            <button type="button" class="h-8 px-2.5 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-medium cursor-pointer" @click="ubahStatus(chat.status === 'terbuka' ? 'selesai' : 'terbuka')">{{ chat.status === 'terbuka' ? 'Tandai selesai' : 'Buka lagi' }}</button>
                        </div>
                    </div>
                    <p v-if="!chat.terverifikasi" class="px-4 sm:px-5 py-2.5 bg-amber-50 border-b border-amber-200 text-xs text-amber-900">
                        Identitas tamu ini belum terbukti, nama dan nomornya diketik sendiri. Jangan memberikan data SKHPP atau SC siapa pun di sini.
                    </p>

                    <div ref="kotak" class="flex-1 overflow-y-auto px-4 sm:px-5 py-4 space-y-3 bg-slate-50/60" aria-live="polite">
                        <div v-for="p in chat.pesan" :key="p.id" class="flex" :class="p.petugas ? 'justify-end' : 'justify-start'">
                            <div class="max-w-[80%] rounded-2xl px-4 py-2.5" :class="p.petugas ? 'bg-blue-600 text-white' : 'bg-white border border-slate-200 text-slate-900'">
                                <p class="text-sm whitespace-pre-wrap break-words">{{ p.isi }}</p>
                                <p class="mt-1 text-[11px]" :class="p.petugas ? 'text-blue-100' : 'text-slate-400'">{{ p.petugas ? `${p.petugas} · ` : '' }}{{ waktu(p.waktu) }}</p>
                            </div>
                        </div>
                    </div>

                    <form class="flex items-end gap-2 p-3 sm:p-4 border-t border-slate-100" @submit.prevent="kirim">
                        <label for="balasan" class="sr-only">Balasan</label>
                        <textarea id="balasan" v-model="isi" rows="2" maxlength="1000" placeholder="Tulis balasan. Enter untuk mengirim, Shift+Enter untuk baris baru." class="flex-1 resize-none rounded-xl border-slate-200 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 focus:ring-blue-500" @keydown.enter="enter"></textarea>
                        <button type="submit" :class="[btn, 'bg-blue-600 hover:bg-blue-700 text-white']" :disabled="mengirim || !isi.trim()">{{ mengirim ? 'Mengirim…' : 'Kirim' }}</button>
                    </form>
                </div>
                <div v-else class="hidden lg:flex items-center justify-center p-10 text-sm text-slate-500">{{ id ? 'Memuat percakapan…' : 'Pilih percakapan di sebelah kiri.' }}</div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
