<script setup>
// Isi koreksi yang dikirim pemohon lewat ADMINTEL. Hilang sendiri setelah petugas menyimpan perbaikan data.
defineProps({ skhpp: { type: Object, required: true } });
const waktu = (iso) => iso ? new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '';
</script>

<template>
    <div v-if="skhpp.tinjauan_status === 'koreksi'" class="p-5 bg-amber-50 border border-amber-200 rounded-3xl" role="status">
        <p class="text-sm font-bold text-amber-900">Koreksi dari pemohon: {{ skhpp.nama }}</p>
        <p class="mt-1.5 text-sm text-slate-900 whitespace-pre-line normal-case">{{ skhpp.tinjauan_catatan }}</p>
        <p class="mt-1 text-xs text-amber-800">Dikirim {{ waktu(skhpp.tinjauan_at) }}</p>
        <slot />
    </div>
</template>