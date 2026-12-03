<script setup>
// Halaman publik: pemohon SKHPP mengunggah pas foto lewat link/QR sekali pakai.
// Hanya nama pemohon dan label foto yang diterima dari server.
import { computed, reactive, ref } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import AuthScene from '@/Components/AuthScene.vue';

const props = defineProps({
    settings: Object,
    token: String,
    state: String, // buka | terkirim | tidak_berlaku
    nama: String,
    labelFoto: Object,
});

const page = usePage();
const pageSettings = computed(() => props.settings || page.props.settings || {});
const errors = computed(() => page.props.errors || {});

const form = useForm({ foto_1: null, foto_2: null });
const preview = reactive({ foto_1: null, foto_2: null });
const menyiapkan = ref(false);
const kolom = computed(() => ['foto_1', 'foto_2'].filter((k) => props.labelFoto?.[k]));
const lengkap = computed(() => kolom.value.every((k) => form[k]));

// Perkecil foto di HP sebelum dikirim (hemat kuota); hasil selalu JPEG sehingga foto HEIC ikut terkonversi.
const SISI_MAKS = 1600;
const KUALITAS = 0.85;
const BATAS_BYTE = 10 * 1024 * 1024; // sama dengan batas server (max:10240 KB)
const perkecil = (file) => new Promise((resolve) => {
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
        const skala = Math.min(1, SISI_MAKS / Math.max(img.width, img.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(img.width * skala);
        canvas.height = Math.round(img.height * skala);
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        URL.revokeObjectURL(url);
        canvas.toBlob((blob) => resolve(blob ? new File([blob], 'foto.jpg', { type: 'image/jpeg' }) : file), 'image/jpeg', KUALITAS);
    };
    // Tidak bisa dibaca browser (mis. HEIC di Android): kirim apa adanya bila kecil, biar server yang menilai;
    // bila besar, tolak di sini supaya pemohon mendapat pesan yang jelas, bukan error unggahan.
    img.onerror = () => { URL.revokeObjectURL(url); resolve(file.size > BATAS_BYTE ? null : file); };
    img.src = url;
});

const pilih = async (e, k) => {
    const file = e.target.files?.[0];
    if (!file) return;
    menyiapkan.value = true;
    try {
        const kecil = await perkecil(file);
        if (!kecil) {
            form[k] = null;
            if (preview[k]) URL.revokeObjectURL(preview[k]);
            preview[k] = null;
            form.setError(k, 'Foto tidak bisa dibaca dan ukurannya lebih dari 10 MB. Pilih foto lain atau ambil foto langsung dengan kamera (format JPG).');
            e.target.value = '';
            return;
        }
        form[k] = kecil;
        if (preview[k]) URL.revokeObjectURL(preview[k]);
        preview[k] = URL.createObjectURL(kecil);
        form.clearErrors(k);
    } finally {
        menyiapkan.value = false;
    }
};

const kirim = () => form.post(route('foto-skhpp.store', props.token), { forceFormData: true, preserveScroll: true });
</script>

<template>
    <Head title="Unggah Pas Foto SKHPP" />

    <AuthScene :settings="pageSettings" fallback-logo="/images/logo.png" card-class="max-w-[520px]" tagline="Unggah pas foto untuk Surat Keterangan Hasil Penelitian Personel (SKHPP).">
        <div class="space-y-5">
            <!-- Foto sudah diterima -->
            <div v-if="state === 'terkirim'" class="p-5 rounded-2xl text-center space-y-2 border bg-emerald-500/20 border-emerald-400/40 text-emerald-100">
                <div class="w-12 h-12 bg-emerald-500 text-white rounded-full flex items-center justify-center mx-auto">
                    <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                </div>
                <h1 class="text-base font-extrabold uppercase tracking-tight text-emerald-200">Foto sudah diterima</h1>
                <p class="text-sm opacity-90">Terima kasih. Foto Anda sudah diterima petugas. Halaman ini boleh ditutup.</p>
            </div>

            <!-- Link tidak berlaku -->
            <div v-else-if="state === 'tidak_berlaku'" class="p-5 rounded-2xl text-center space-y-2 border bg-amber-500/15 border-amber-400/40 text-amber-100">
                <h1 class="text-base font-extrabold uppercase tracking-tight text-amber-200">Link tidak berlaku</h1>
                <p class="text-sm opacity-90">Link ini sudah dipakai atau sudah kedaluwarsa. Minta link baru kepada petugas.</p>
            </div>

            <!-- Form unggah -->
            <form v-else class="space-y-5" @submit.prevent="kirim">
                <div class="text-center space-y-1">
                    <p class="text-xs font-bold uppercase tracking-wider text-slate-300">Pas foto atas nama</p>
                    <h1 class="text-lg font-extrabold text-white">{{ nama }}</h1>
                    <p class="text-xs text-slate-300">Gunakan foto formal, wajah terlihat jelas, latar polos.</p>
                </div>

                <p v-if="errors.link" class="p-3 rounded-xl text-sm font-semibold bg-rose-500/20 border border-rose-400/40 text-rose-100">{{ errors.link }}</p>

                <div v-for="k in kolom" :key="k" class="space-y-2">
                    <label :for="`pas-${k}`" class="block text-xs font-bold uppercase tracking-wider text-slate-200">{{ labelFoto[k] }}</label>
                    <label :for="`pas-${k}`" class="flex flex-col items-center justify-center gap-2 w-full min-h-[180px] rounded-2xl border-2 border-dashed cursor-pointer transition"
                        :class="form.errors[k] ? 'border-rose-400 bg-rose-500/10' : 'border-white/25 bg-white/5 hover:bg-white/10'">
                        <img v-if="preview[k]" :src="preview[k]" :alt="labelFoto[k]" class="max-h-56 rounded-xl object-contain" />
                        <span v-else class="text-sm font-semibold text-slate-200">Ketuk untuk memilih atau memotret</span>
                        <span v-if="preview[k]" class="text-xs text-slate-300 underline">Ganti foto</span>
                    </label>
                    <input :id="`pas-${k}`" type="file" accept="image/*" class="sr-only" @change="pilih($event, k)" />
                    <p v-if="form.errors[k]" class="text-sm font-semibold text-rose-300">{{ form.errors[k] }}</p>
                </div>

                <button type="submit" :disabled="!lengkap || form.processing || menyiapkan"
                    class="w-full py-3.5 rounded-2xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-extrabold uppercase tracking-wider transition disabled:opacity-50 disabled:cursor-not-allowed">
                    {{ form.processing ? 'Mengirim…' : menyiapkan ? 'Menyiapkan foto…' : 'Kirim Foto' }}
                </button>
                <p class="text-[11px] text-center text-slate-400">Link ini hanya bisa dipakai sekali. Foto hanya digunakan untuk SKHPP Anda.</p>
            </form>
        </div>
    </AuthScene>
</template>
