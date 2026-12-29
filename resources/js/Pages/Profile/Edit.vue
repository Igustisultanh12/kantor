<script setup> import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DeleteUserForm from './Partials/DeleteUserForm.vue';
import UpdatePasswordForm from './Partials/UpdatePasswordForm.vue';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm.vue';
import GoogleAccountForm from './Partials/GoogleAccountForm.vue';
import DeviceSessions from './Partials/DeviceSessions.vue';
import MfaForm from './Partials/MfaForm.vue';
import PengajuanPerubahan from './Partials/PengajuanPerubahan.vue';
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const isAdmin = computed(() => Boolean(usePage().props.auth.user.is_commander));

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
    googleLoginEnabled: {
        type: Boolean,
        default: true,
    },
    phone: { type: String, default: '' },
    wajibGantiSandi: Boolean,
    pengajuan: { type: Object, default: null },
});
</script>

<template>
    <Head title="Pengaturan Profil - SINDEN" />

    <AuthenticatedLayout>
        <div class="space-y-6 font-sans">
            <!-- Header Card -->
            <div class="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl sm:rounded-3xl shadow-xs border border-[#E2E8F0] flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
                <div>
                    <h2 class="font-extrabold text-lg sm:text-xl text-slate-900 uppercase tracking-tight">Pengaturan Profil & Akun</h2>
                    <p class="text-xs text-slate-500 font-semibold mt-0.5">Manajemen Informasi Identitas Personel & Keamanan Sandi Akses</p>
                </div>
            </div>

            <div v-if="wajibGantiSandi" class="p-4 rounded-2xl bg-amber-50 border border-amber-200 text-sm text-amber-900" role="alert">
                Anda diarahkan ke halaman ini karena kata sandi awal belum diganti. <a href="#sandi" class="font-bold underline">Ganti kata sandi</a> agar login berikutnya langsung ke dashboard.
            </div>

            <div class="space-y-6">
                <!-- 0. Identitas dinas: personel hanya bisa mengajukan perubahan -->
                <div v-if="!isAdmin" class="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl sm:rounded-3xl shadow-xs border border-[#E2E8F0]">
                    <PengajuanPerubahan :pengajuan="pengajuan" class="max-w-xl" />
                </div>

                <!-- 1. Foto & kontak (Admin: juga nama, pangkat, NRP) -->
                <div class="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl sm:rounded-3xl shadow-xs border border-[#E2E8F0]">
                    <UpdateProfileInformationForm
                        :must-verify-email="mustVerifyEmail"
                        :status="status" :phone="phone" class="max-w-xl"
                    />
                </div>

                <!-- 2. Tautan Akun Google & SSO Masuk Cepat -->
                <div v-if="googleLoginEnabled" class="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl sm:rounded-3xl shadow-xs border border-[#E2E8F0]">
                    <GoogleAccountForm class="max-w-xl" />
                </div>

                <!-- 3. Pembaruan Kata Sandi -->
                <div id="sandi" class="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl sm:rounded-3xl shadow-xs border border-[#E2E8F0]">
                    <UpdatePasswordForm class="max-w-xl" />
                </div>

                <!-- 3b. Verifikasi 2 langkah (OTP WhatsApp) -->
                <div id="mfa" class="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl sm:rounded-3xl shadow-xs border border-[#E2E8F0]">
                    <MfaForm class="max-w-xl" />
                </div>

                <!-- 4. Perangkat & sesi aktif (web + Android) -->
                <div id="perangkat" class="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl sm:rounded-3xl shadow-xs border border-[#E2E8F0]">
                    <DeviceSessions />
                </div>

                <!-- 5. Hapus Akun (khusus Admin) -->
                <div v-if="isAdmin" class="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl sm:rounded-3xl shadow-xs border border-[#E2E8F0]">
                    <DeleteUserForm class="max-w-xl" />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
