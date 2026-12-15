<script setup>
// Hasil pemeriksaan data oleh pemohon lewat ADMINTEL (Skhpp.tinjauan_*). Tidak menghalangi pengesahan.
import { computed } from 'vue';

const props = defineProps({
    skhpp: { type: Object, required: true },
    rinci: { type: Boolean, default: false },
});
const tampil = computed(() => ({
    benar: { teks: 'Pemohon: sudah benar', kelas: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
    koreksi: { teks: 'Pemohon: ada koreksi', kelas: 'bg-rose-50 text-rose-700 border-rose-200' },
})[props.skhpp.tinjauan_status] || { teks: 'Pemohon: belum dicek', kelas: 'bg-slate-50 text-slate-500 border-slate-200' });
const waktu = computed(() => props.skhpp.tinjauan_at
    ? new Date(props.skhpp.tinjauan_at).toLocaleString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
</script>

<template>
    <div>
        <span class="inline-block px-2 py-0.5 rounded-full border text-[11px] font-medium normal-case whitespace-nowrap" :class="tampil.kelas" :title="skhpp.tinjauan_catatan || waktu">{{ tampil.teks }}</span>
        <div v-if="rinci && skhpp.tinjauan_status" class="mt-1 text-xs text-slate-600">
            <p v-if="skhpp.tinjauan_catatan" class="whitespace-pre-line normal-case">{{ skhpp.tinjauan_catatan }}</p>
            <p class="text-[11px] text-slate-400">{{ waktu }}</p>
        </div>
    </div>
</template>