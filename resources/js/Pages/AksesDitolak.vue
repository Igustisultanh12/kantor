<script setup>
// Alamat yang tidak boleh dibuka personel (403): pesan SweetAlert, lalu kembali ke dashboard.
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { aksesDitolak } from '@/Utils/dialog';
import { Head, Link, router } from '@inertiajs/vue3';
import { onMounted } from 'vue';

const props = defineProps({ pesan: { type: String, required: true } });

onMounted(async () => {
    const { isConfirmed } = await aksesDitolak(props.pesan, 'Ke dashboard');
    if (isConfirmed) router.visit(route('dashboard'));
});
</script>

<template>
    <Head title="Akses ditolak" />
    <AuthenticatedLayout>
        <div class="py-16 text-center space-y-3">
            <p class="text-sm text-slate-600">{{ pesan }}</p>
            <Link :href="route('dashboard')" class="text-sm font-semibold text-blue-700 underline">Ke dashboard</Link>
        </div>
    </AuthenticatedLayout>
</template>
