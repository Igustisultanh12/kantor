<script setup>
// Nama, pangkat, dan NRP hanya bisa dilihat personel; perbaikannya diajukan ke Admin.
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { notify } from '@/Utils/dialog';
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({ pengajuan: { type: Object, default: null } });

const user = computed(() => usePage().props.auth.user);
const menunggu = computed(() => props.pengajuan?.status === 'menunggu');
const buka = ref(false);
const form = useForm({ name: '', pangkat: '', nrp: '', alasan: '' });

const mulai = () => {
    form.clearErrors();
    Object.assign(form, { name: user.value.name || '', pangkat: user.value.pangkat || '', nrp: user.value.nrp || '', alasan: '' });
    buka.value = true;
};
const kirim = () => form.post(route('profile.pengajuan'), {
    preserveScroll: true,
    onSuccess: () => { buka.value = false; notify('Pengajuan terkirim. Tunggu persetujuan Admin.', 'success'); },
});
</script>

<template>
    <section class="space-y-4">
        <header>
            <h2 class="text-lg font-bold text-gray-900 uppercase tracking-tight">Identitas Dinas</h2>
            <p class="mt-1 text-xs text-gray-500 font-semibold">Nama, pangkat, dan NRP hanya bisa diubah Admin. Bila ada yang salah, ajukan perubahannya di sini.</p>
        </header>

        <dl class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm">
            <div v-for="d in [['Nama', user.name], ['Pangkat', user.pangkat], ['NRP', user.nrp]]" :key="d[0]" class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                <dt class="text-xs text-slate-500">{{ d[0] }}</dt>
                <dd class="font-bold text-slate-900 break-words">{{ d[1] || 'Belum diisi' }}</dd>
            </div>
        </dl>

        <div v-if="pengajuan" class="p-4 rounded-2xl border text-xs space-y-1" role="status"
            :class="{ menunggu: 'bg-amber-50 border-amber-200 text-amber-800', disetujui: 'bg-emerald-50 border-emerald-200 text-emerald-800', ditolak: 'bg-rose-50 border-rose-200 text-rose-800' }[pengajuan.status]">
            <p class="font-bold">{{ { menunggu: 'Pengajuan menunggu persetujuan Admin', disetujui: 'Pengajuan terakhir disetujui', ditolak: 'Pengajuan terakhir ditolak' }[pengajuan.status] }}</p>
            <p v-for="x in pengajuan.perubahan" :key="x.label">{{ x.label }}: {{ x.lama || 'kosong' }} menjadi <b>{{ x.baru }}</b></p>
            <p v-if="pengajuan.catatan_admin">Alasan Admin: {{ pengajuan.catatan_admin }}</p>
        </div>

        <PrimaryButton v-if="!buka && !menunggu" type="button" @click="mulai">Ajukan perubahan</PrimaryButton>

        <form v-if="buka && !menunggu" class="space-y-4" @submit.prevent="kirim">
            <div v-for="f in [{ k: 'name', t: 'Nama lengkap', m: 255 }, { k: 'pangkat', t: 'Pangkat', m: 100 }, { k: 'nrp', t: 'NRP', m: 50 }]" :key="f.k">
                <InputLabel :for="`aju-${f.k}`" :value="f.t" />
                <TextInput :id="`aju-${f.k}`" v-model="form[f.k]" type="text" class="mt-1 block w-full" :maxlength="f.m" required />
                <InputError class="mt-2" :message="form.errors[f.k]" />
            </div>
            <div>
                <InputLabel for="aju-alasan" value="Alasan perubahan" />
                <textarea id="aju-alasan" v-model="form.alasan" rows="3" maxlength="500" required placeholder="Contoh: kenaikan pangkat per 1 Oktober 2026" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                <InputError class="mt-2" :message="form.errors.alasan" />
            </div>
            <div class="flex items-center gap-3">
                <PrimaryButton :disabled="form.processing">Kirim pengajuan</PrimaryButton>
                <button type="button" class="text-sm font-semibold text-slate-600 cursor-pointer" @click="buka = false">Batal</button>
            </div>
        </form>
    </section>
</template>
