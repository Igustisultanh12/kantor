<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage, router, Link } from '@inertiajs/vue3';
// PERBAIKAN: Menambahkan watch, onMounted dan onUnmounted
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import axios from 'axios'; 
import Swal from 'sweetalert2';
import html2pdf from 'html2pdf.js'; // Library Sakti untuk Cetak Tanpa RAM Server

const props = defineProps({
    users: Object, // Data pagination (10 orang)
    allUsers: Array, // Data lengkap untuk Rekap PDF
    pendingSpPersonnel: Array, // Data antrean dari SP Jaga PDF
    pengajuanPerubahan: { type: Array, default: () => [] }, // nama/pangkat/NRP yang diajukan personel
});

const memproses = ref(false);
const kirimKeputusan = (nama, p, data, pesan) => router.post(route(nama, p.id), data, {
    preserveScroll: true,
    onStart: () => { memproses.value = true; },
    onFinish: () => { memproses.value = false; },
    onSuccess: () => Swal.fire('Selesai', pesan, 'success'),
    onError: (e) => Swal.fire('Gagal', Object.values(e)[0] || 'Pengajuan gagal diproses.', 'error'),
});
const setujuiPerubahan = async (p) => {
    const { isConfirmed } = await Swal.fire({
        title: 'Setujui perubahan?', text: `${p.personel}: ${p.perubahan.map((x) => `${x.label} menjadi ${x.baru}`).join(', ')}.`,
        icon: 'question', showCancelButton: true, confirmButtonText: 'Setujui', cancelButtonText: 'Batal', confirmButtonColor: '#2563eb',
    });
    if (isConfirmed) kirimKeputusan('users.pengajuan.setujui', p, {}, 'Data personel sudah diperbarui.');
};
const tolakPerubahan = async (p) => {
    const { value } = await Swal.fire({
        title: 'Tolak pengajuan?', input: 'textarea', inputLabel: 'Alasan penolakan (dibaca personel)', showCancelButton: true,
        confirmButtonText: 'Tolak', cancelButtonText: 'Batal', confirmButtonColor: '#dc2626',
        inputValidator: (v) => (v.trim() ? undefined : 'Isi alasan penolakan.'),
    });
    if (value) kirimKeputusan('users.pengajuan.tolak', p, { catatan_admin: value }, 'Pengajuan ditolak.');
};

const user = computed(() => usePage().props.auth.user);

// Mapping Role Satuan untuk tampilan yang lebih rapi di PDF
const roleLabels = {
    admin: 'ADMINISTRATOR SISTEM',
    komandan: 'KOMANDAN (APPROVER)',
    wadan: 'WAKIL KOMANDAN',
    pasops: 'PASOPS',
    danunit1: 'DAN UNIT I / LID',
    danunit2: 'DAN UNIT II / PAMGAL',
    danunitteknis: 'DAN UNIT TEKNIS',
    kaurmintel: 'KAUR MINTEL',
    paurset: 'PAUR SET',
    staf: 'STAF ADMINISTRASI',
    personel: 'PERSONEL SATUAN',
    anggotasintel: 'ANGGOTA SINTEL'
};

// Gaya bersama semua modal & formulir di halaman ini (selaras dengan tampilan Nova).
const ui = {
    overlay: 'fixed inset-0 z-[100] bg-slate-900/40 backdrop-blur-sm flex items-start sm:items-center justify-center p-4 overflow-y-auto',
    panel: 'bg-white w-full rounded-2xl shadow-xl border border-slate-200 my-auto flex flex-col',
    head: 'flex items-start justify-between gap-4 px-6 py-4 border-b border-slate-100',
    title: 'text-base font-bold text-slate-900',
    sub: 'text-xs text-slate-500 mt-0.5',
    body: 'px-6 py-5',
    foot: 'flex flex-wrap items-center justify-end gap-2 px-6 py-4 border-t border-slate-100 bg-slate-50/60 rounded-b-2xl',
    close: 'w-8 h-8 shrink-0 inline-flex items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 cursor-pointer',
    label: 'block text-xs font-semibold text-slate-600 mb-1',
    input: 'w-full rounded-xl border-slate-200 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 focus:ring-blue-500',
    btn: 'inline-flex items-center justify-center gap-1.5 h-10 px-4 rounded-xl text-sm font-semibold transition cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed',
    primary: 'bg-blue-600 hover:bg-blue-700 text-white',
    secondary: 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50',
    danger: 'border border-rose-200 bg-white text-rose-600 hover:bg-rose-50',
};

// State Management
// --- FITUR DETAIL PERSONEL & MATRIKS HAK AKSES ---
const showDetailModal = ref(false);
const detailUser = ref(null);

const showPersonnelDetail = (u) => {
    detailUser.value = u;
    showDetailModal.value = true;
};

const printSingleTokenPdf = (userId) => {
    window.open(route('users.print-token-pdf', { ids: userId }), '_blank');
};

// Kirim ulang token aktivasi ke WhatsApp (hanya untuk akun yang belum aktivasi).
const resendingId = ref(null);
const resendActivation = async (u) => {
    const ok = await Swal.fire({
        title: 'Kirim ulang aktivasi?',
        text: `Token aktivasi akan dikirim ke WhatsApp ${u.pangkat || ''} ${u.name}${u.phone ? ` (${u.phone})` : ''}.`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#059669',
        cancelButtonColor: '#94a3b8',
        confirmButtonText: 'Kirim',
        cancelButtonText: 'Batal',
    });
    if (!ok.isConfirmed) return;

    resendingId.value = u.id;
    try {
        const res = await axios.post(route('users.resend-activation', u.id));
        Swal.fire({
            title: res.data.status === 'tidak_pasti' ? 'Kemungkinan terkirim' : 'Terkirim',
            text: res.data.message,
            icon: res.data.status === 'tidak_pasti' ? 'info' : 'success',
            confirmButtonColor: '#2563eb',
        });
    } catch (err) {
        const msg = err.response?.status === 429
            ? 'Terlalu sering. Tunggu sebentar lalu coba lagi.'
            : (err.response?.data?.message || 'Gagal mengirim ulang aktivasi.');
        Swal.fire({ title: 'Gagal', text: msg, icon: 'error', confirmButtonColor: '#2563eb' });
    } finally {
        resendingId.value = null;
    }
};
const showPasswordModal = ref(false);
const showEditModal = ref(false);
const showAddModal = ref(false); 
const showPreview = ref(false);
const previewImage = ref(null);
const selectedUser = ref(null);

// Form untuk verifikasi password admin (Suspend/Verifikasi)
const form = useForm({
    password: '',
});

// Form untuk Edit Data
const editForm = useForm({
    id: '',
    name: '',
    email: '',
    pangkat: '',
    nrp: '',
    phone: '',
    password: '',
    mfa_enabled: false,
});

// Form untuk Tambah Personel Baru (Otomatis)
const addForm = useForm({
    name: '',
    pangkat: '',
    nrp: '',
    email: '',
    phone: '',
    role: 'personel',
    mfa_enabled: false,
});

// Fitur Autogenerate Email Personel
const isEmailManuallyEdited = ref(false);

const autoGenerateEmail = () => {
    if (isEmailManuallyEdited.value && addForm.email) return;
    const rawNrp = (addForm.nrp || '').toLowerCase().replace(/[^a-z0-9]/g, '');
    if (rawNrp) {
        addForm.email = `${rawNrp}@sinden.my.id`;
    } else if (addForm.name) {
        const cleanName = (addForm.name || '')
            .toLowerCase()
            .trim()
            .replace(/['`]/g, '')
            .replace(/[^a-z0-9]+/g, '.');
        if (cleanName) {
            addForm.email = `${cleanName}@sinden.my.id`;
        }
    }
};

watch(() => addForm.nrp, () => {
    autoGenerateEmail();
});

watch(() => addForm.name, () => {
    autoGenerateEmail();
});

watch(showAddModal, (newVal) => {
    if (newVal) {
        isEmailManuallyEdited.value = false;
        autoGenerateEmail();
    }
});

/**
 * FITUR BARU: LOGIKA CETAK METODE SULTAN (HTML2PDF)
 */
const formatLongDate = (date) => {
    if (!date) return '';
    return new Date(date).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
};

const openPreview = () => {
    const element = document.getElementById('area-rekap-personel');
    const opt = {
        margin: [0.5, 0.5, 0.5, 0.5],
        html2canvas: { scale: 2, useCORS: true, width: 1100 },
    };

    html2pdf().set(opt).from(element).outputImg().then((img) => {
        previewImage.value = img.src;
        showPreview.value = true;
    });
};

const downloadPDF = () => {
    const element = document.getElementById('area-rekap-personel');
    const opt = {
        margin:       [0.5, 0.5, 0.5, 0.5],
        filename:      `Rekap_Personel_Sinden_${new Date().getTime()}.pdf`,
        image:        { type: 'jpeg', quality: 0.98 },
        html2canvas:  { scale: 2, useCORS: true, width: 1100, windowWidth: 1100 },
        jsPDF:        { unit: 'in', format: 'a4', orientation: 'landscape' }
    };
    html2pdf().set(opt).from(element).save();
};

// --- FITUR BULK REGISTRASI PERSONEL ---
const showBulkModal = ref(false);
const isSubmittingBulk = ref(false);
const bulkRows = ref([
    { name: '', pangkat: '', nrp: '', email: '', phone: '', role: 'personel' }
]);

const loadPendingSpPersonnel = () => {
    if (props.pendingSpPersonnel && props.pendingSpPersonnel.length > 0) {
        bulkRows.value = JSON.parse(JSON.stringify(props.pendingSpPersonnel));
        showBulkModal.value = true;
    }
};

const openBulkModal = () => {
    bulkRows.value = [
        { name: '', pangkat: '', nrp: '', email: '', phone: '', role: 'personel' },
        { name: '', pangkat: '', nrp: '', email: '', phone: '', role: 'personel' }
    ];
    showBulkModal.value = true;
};

const addBulkRow = () => {
    bulkRows.value.push({ name: '', pangkat: '', nrp: '', email: '', phone: '', role: 'personel' });
};

const removeBulkRow = (index) => {
    if (bulkRows.value.length > 1) {
        bulkRows.value.splice(index, 1);
    }
};

const submitBulk = async () => {
    const invalidRow = bulkRows.value.find(r => !r.name || !r.name.trim() || !r.pangkat || !r.pangkat.trim() || !r.nrp || !r.nrp.trim());
    if (invalidRow) {
        Swal.fire('FORM BELUM LENGKAP', 'Mohon lengkapi Nama, Pangkat, dan NRP/PNS untuk setiap baris personel.', 'warning');
        return;
    }

    try {
        isSubmittingBulk.value = true;
        const res = await axios.post(route('users.store-bulk'), { users: bulkRows.value });
        if (res.data && res.data.success) {
            showBulkModal.value = false;
            
            Swal.fire({
                title: 'PENDAFTARAN MASAL BERHASIL',
                text: `${res.data.message} Dokumen Kode Verifikasi (Token) PDF akan dibuka untuk dicetak.`,
                icon: 'success',
                confirmButtonText: 'CETAK TOKEN PDF SEKARANG',
                confirmButtonColor: '#4f46e5'
            }).then(() => {
                window.open(res.data.pdf_url, '_blank');
                router.reload();
            });
        }
    } catch (err) {
        const errMsg = err.response?.data?.message || 'Gagal memproses pendaftaran masal. Cek kembali NRP/Email agar tidak ganda.';
        Swal.fire('PROSES GAGAL', errMsg, 'error');
    } finally {
        isSubmittingBulk.value = false;
    }
};

/**
 * FITUR: TAMBAH PERSONEL BARU
 */
const submitAdd = () => {
    addForm.post(route('users.store'), {
        onSuccess: () => {
            showAddModal.value = false;
            addForm.reset();
            isEmailManuallyEdited.value = false;
            Swal.fire({
                title: 'BERHASIL',
                text: 'Akun dibuat. Detail login dikirim via WhatsApp ke personel.',
                icon: 'success',
                confirmButtonColor: '#4f46e5'
            });
        },
        onError: (err) => {
            Swal.fire('GAGAL', 'Cek kembali data. Pastikan NRP/Email/WA belum terdaftar.', 'error');
        }
    });
};

/**
 * RESET PASSWORD: Request Token
 */
const requestToken = async (user) => {
    const result = await Swal.fire({
        title: 'REQUEST TOKEN?',
        text: `Generate token reset password untuk ${user.name}?`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#f59e0b',
        cancelButtonColor: '#94a3b8',
        confirmButtonText: 'YA, GENERATE',
        cancelButtonText: 'BATAL'
    });

    if (result.isConfirmed) {
        Swal.fire({
            title: 'MEMPROSES...',
            text: 'Sedang men-generate token reset password...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        try {
            const res = await axios.post(route('users.generate-token', user.id));
            const token = res.data?.token || res.data?.flash?.token;
            if (token) {
                Swal.fire({
                    title: 'TOKEN BERHASIL DIBUAT',
                    html: `
                        <div class="bg-indigo-50 p-6 rounded-3xl border-2 border-dashed border-indigo-200 my-4 text-center">
                            <p class="text-[11px] font-extrabold uppercase text-gray-500 mb-0.5">Personel: ${user.pangkat || ''} ${user.name}</p>
                            <p class="text-[10px] font-bold text-gray-400 mb-3">NRP/NIP: ${user.nrp || '-'}</p>
                            <div class="text-4xl font-black tracking-[0.3em] text-indigo-600 select-all cursor-pointer font-mono py-3 bg-white rounded-2xl shadow-inner border border-indigo-100">${token}</div>
                        </div>
                        <p class="text-[10px] uppercase font-bold text-gray-400">Berikan kode ini kepada personel.<br>Berlaku selama 5 menit untuk reset password.</p>
                        <div class="mt-4 flex justify-center gap-2">
                            <button type="button" id="copyTokenBtn" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-black uppercase tracking-wider transition-all shadow-md inline-flex items-center gap-1.5 cursor-pointer">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                                <span id="copyTokenText">SALIN TOKEN</span>
                            </button>
                        </div>
                    `,
                    icon: 'success',
                    confirmButtonColor: '#4f46e5',
                    confirmButtonText: 'TUTUP',
                    didOpen: () => {
                        const copyBtn = document.getElementById('copyTokenBtn');
                        const copyText = document.getElementById('copyTokenText');
                        if (copyBtn && copyText) {
                            copyBtn.addEventListener('click', () => {
                                navigator.clipboard.writeText(token).then(() => {
                                    copyText.innerText = 'BERHASIL DISALIN!';
                                    copyBtn.classList.remove('bg-indigo-600', 'hover:bg-indigo-700');
                                    copyBtn.classList.add('bg-emerald-600', 'hover:bg-emerald-700');
                                    setTimeout(() => {
                                        copyText.innerText = 'SALIN TOKEN';
                                        copyBtn.classList.remove('bg-emerald-600', 'hover:bg-emerald-700');
                                        copyBtn.classList.add('bg-indigo-600', 'hover:bg-indigo-700');
                                    }, 2500);
                                }).catch(() => {
                                    copyText.innerText = 'GAGAL SALIN';
                                });
                            });
                        }
                    }
                });
            } else {
                Swal.fire('BERHASIL', res.data?.message || 'Token berhasil dibuat.', 'success');
            }
        } catch (err) {
            console.error(err);
            const errMsg = err.response?.data?.message || 'Gagal generate token. Pastikan sistem terhubung.';
            Swal.fire('GAGAL', errMsg, 'error');
        }
    }
};

/**
 * FITUR: ADMIN UBAH PASSWORD PERSONEL LANGSUNG
 */
const openChangePasswordModal = async (user) => {
    if (!user) return;
    const { value: formValues } = await Swal.fire({
        title: 'UBAH PASSWORD PERSONEL',
        html: `
            <div class="text-left mb-3">
                <div class="bg-indigo-50/80 p-3.5 rounded-2xl border border-indigo-100 mb-4">
                    <p class="text-[11px] font-black text-indigo-950 uppercase tracking-tight">${user.pangkat || ''} ${user.name}</p>
                    <p class="text-[10px] font-bold text-indigo-600">NRP/NIP: ${user.nrp || '-'} | Email: ${user.email}</p>
                </div>
                <label class="block text-[10px] font-black uppercase text-gray-500 mb-1">Password Baru *</label>
                <input id="swal-input-password" type="password" placeholder="Minimal 6 karakter" class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-indigo-500 mb-3" />
                
                <label class="block text-[10px] font-black uppercase text-gray-500 mb-1">Konfirmasi Password Baru *</label>
                <input id="swal-input-confirm" type="password" placeholder="Ulangi password baru" class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                
                <div class="mt-2 text-right">
                    <button type="button" id="swal-toggle-pwd" class="text-[10px] text-indigo-600 font-bold hover:underline cursor-pointer">Lihat / Sembunyikan Password</button>
                </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonColor: '#4f46e5',
        cancelButtonColor: '#94a3b8',
        confirmButtonText: 'SIMPAN PASSWORD',
        cancelButtonText: 'BATAL',
        didOpen: () => {
            const pwdInput = document.getElementById('swal-input-password');
            const confirmInput = document.getElementById('swal-input-confirm');
            const toggleBtn = document.getElementById('swal-toggle-pwd');
            if (toggleBtn && pwdInput && confirmInput) {
                toggleBtn.addEventListener('click', () => {
                    const isPassword = pwdInput.type === 'password';
                    pwdInput.type = isPassword ? 'text' : 'password';
                    confirmInput.type = isPassword ? 'text' : 'password';
                    toggleBtn.innerText = isPassword ? 'Sembunyikan Password' : 'Lihat Password';
                });
            }
            if (pwdInput) pwdInput.focus();
        },
        preConfirm: () => {
            const password = document.getElementById('swal-input-password').value;
            const confirm = document.getElementById('swal-input-confirm').value;
            if (!password) {
                Swal.showValidationMessage('Password baru wajib diisi.');
                return false;
            }
            if (password.length < 6) {
                Swal.showValidationMessage('Password minimal 6 karakter.');
                return false;
            }
            if (password !== confirm) {
                Swal.showValidationMessage('Konfirmasi password tidak cocok.');
                return false;
            }
            return { password };
        }
    });

    if (formValues && formValues.password) {
        Swal.fire({
            title: 'MEMPERBARUI PASSWORD...',
            text: `Sedang mengupdate password untuk ${user.name}...`,
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        try {
            const res = await axios.post(route('users.change-password', user.id), {
                password: formValues.password
            });
            Swal.fire({
                title: 'BERHASIL!',
                text: res.data?.message || `Password untuk ${user.name} berhasil diperbarui. Personel dapat login dengan password baru tersebut.`,
                icon: 'success',
                confirmButtonColor: '#4f46e5'
            });
        } catch (err) {
            console.error(err);
            const errMsg = err.response?.data?.message || err.response?.data?.errors?.password?.[0] || 'Gagal mengubah password.';
            Swal.fire('GAGAL', errMsg, 'error');
        }
    }
};

/**
 * EDIT DATA
 */
const startEdit = (user) => {
    selectedUser.value = user;
    editForm.id = user.id;
    editForm.name = user.name;
    editForm.email = user.email;
    editForm.pangkat = user.pangkat;
    editForm.nrp = user.nrp;
    editForm.phone = user.phone;
    editForm.password = '';
    editForm.mfa_enabled = Boolean(user.mfa_enabled);
    showEditModal.value = true;
};

const submitEdit = () => {
    editForm.put(route('users.update', editForm.id), {
        onSuccess: () => {
            showEditModal.value = false;
            editForm.password = '';
            Swal.fire('BERHASIL', 'Data personel telah diperbarui.', 'success');
        },
        onError: (err) => {
            const msg = Object.values(err)[0] || 'Gagal memperbarui data personel.';
            Swal.fire('GAGAL', msg, 'error');
        }
    });
};

/**
 * KONFIRMASI: Verifikasi Password Admin
 */
const startConfirmation = (user) => {
    selectedUser.value = user;
    showPasswordModal.value = true;
};

const submitConfirmation = () => {
    form.patch(route('users.toggle', selectedUser.value.id), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            showPasswordModal.value = false;
            form.reset();
            if (detailUser.value && selectedUser.value && detailUser.value.id === selectedUser.value.id) {
                detailUser.value.is_active = !detailUser.value.is_active;
            }
            const Toast = Swal.mixin({
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 2500,
                timerProgressBar: true
            });
            Toast.fire({
                icon: 'success',
                title: 'Status otoritas akun personel berhasil diperbarui.'
            });
        },
        onError: (errors) => {
            Swal.fire('GAGAL', errors.password || 'Otoritas ditolak.', 'error');
        }
    });
};

const deleteUser = (user) => {
    Swal.fire({
        title: 'HAPUS PERSONEL?',
        text: "Akun akan dihapus permanen dari sistem!",
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc2626',
        confirmButtonText: 'HAPUS AKUN'
    }).then((result) => {
        if (result.isConfirmed) {
            router.delete(route('users.destroy', user.id), {
                onSuccess: () => Swal.fire('Dihapus', 'Data telah dibersihkan.', 'success')
            });
        }
    });
};

const toggleMitraAccess = (user) => {
    if (!user) return;
    const prev = Boolean(user.can_access_mitra);
    user.can_access_mitra = !prev;
    if (detailUser.value && detailUser.value.id === user.id) {
        detailUser.value.can_access_mitra = user.can_access_mitra;
    }
    if (props.users?.data) {
        const found = props.users.data.find(u => u.id === user.id);
        if (found) found.can_access_mitra = user.can_access_mitra;
    }

    router.post(route('users.toggle-mitra-access', user.id), {}, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            const Toast = Swal.mixin({
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 2000,
                timerProgressBar: true
            });
            Toast.fire({
                icon: 'success',
                title: `Akses Modul Mitra: ${user.can_access_mitra ? 'DIBERIKAN (AKTIF)' : 'DINONAKTIFKAN'}`
            });
        },
        onError: () => {
            user.can_access_mitra = prev;
            if (detailUser.value && detailUser.value.id === user.id) detailUser.value.can_access_mitra = prev;
            if (props.users?.data) {
                const found = props.users.data.find(u => u.id === user.id);
                if (found) found.can_access_mitra = prev;
            }
            Swal.fire('GAGAL', 'Gagal memperbarui hak akses Modul Mitra.', 'error');
        }
    });
};

// Hak akses khusus yang dulu diberikan berdasarkan NAMA (kini flag database, hanya Admin).
const ACCESS_FLAGS = [
    { key: 'can_access_cash', label: 'Buku Kas Detasemen', desc: 'Melihat & mengelola Buku Kas.' },
    { key: 'can_access_commander', label: 'Rekening Komandan', desc: 'Melihat & mengelola Rekening Komandan.' },
    { key: 'can_manage_sp_jaga', label: 'Admin SP Jaga', desc: 'Menyusun & mengelola SP Jaga.' },
    { key: 'can_sign_sp_jaga', label: 'Penandatangan SP Jaga', desc: 'Mengesahkan (TTE) SP Jaga sebagai Pasiops.' },
    { key: 'is_developer', label: 'Pengembang Sistem', desc: 'Hak setara Admin di seluruh modul.' },
];

// Hak akses yang bisa dinyalakan/dimatikan di modal Detail (fungsi dipanggil saat render, setelah semua didefinisikan).
const detailToggles = () => [
    { key: 'can_manage_koperasi', label: 'Pengurus Simpan Pinjam', desc: 'Verifikasi pinjaman, angsuran, kas & kuitansi koperasi.', fn: toggleKoperasiAccess },
    { key: 'can_access_technical_cash', label: 'Buku Kas Unit Teknis', desc: 'Pencatatan arus kas operasional unit teknis.', fn: toggleTechnicalCashAccess },
    { key: 'can_access_mitra', label: 'Modul Keuangan Mitra', desc: 'Verifikasi & pencatatan pembayaran kontribusi mitra.', fn: toggleMitraAccess },
    { key: 'can_access_ibu_beti', label: 'Rekening Ibu Beti', desc: 'Mutasi kas & laporan Rekening Ibu Beti.', fn: toggleIbuBetiAccess },
    { key: 'mfa_enabled', label: 'OTP WhatsApp saat login', desc: 'Wajib memasukkan kode 6 digit dari WhatsApp saat login.', fn: toggleMfaAccess },
    ...ACCESS_FLAGS.map((f) => ({ ...f, fn: (u) => toggleAccessFlag(u, f) })),
];

const toggleAccessFlag = (user, flag) => {
    if (!user) return;
    const prev = Boolean(user[flag.key]);
    user[flag.key] = !prev;
    router.post(route('users.toggle-access-flag', user.id), { flag: flag.key }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: 2000 })
            .fire({ icon: 'success', title: `${flag.label}: ${user[flag.key] ? 'AKTIF' : 'NONAKTIF'}` }),
        onError: () => {
            user[flag.key] = prev;
            Swal.fire('GAGAL', `Gagal memperbarui hak akses ${flag.label}.`, 'error');
        },
    });
};

const toggleKoperasiAccess = (user) => {
    if (!user) return;
    const prev = Boolean(user.can_manage_koperasi);
    user.can_manage_koperasi = !prev;
    if (detailUser.value && detailUser.value.id === user.id) {
        detailUser.value.can_manage_koperasi = user.can_manage_koperasi;
    }
    if (props.users?.data) {
        const found = props.users.data.find(u => u.id === user.id);
        if (found) found.can_manage_koperasi = user.can_manage_koperasi;
    }

    router.post(route('users.toggle-koperasi-access', user.id), {}, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            const Toast = Swal.mixin({
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 2000,
                timerProgressBar: true
            });
            Toast.fire({
                icon: 'success',
                title: `Pengurus Koperasi: ${user.can_manage_koperasi ? 'AKTIF (PENGURUS)' : 'NONAKTIF'}`
            });
        },
        onError: () => {
            user.can_manage_koperasi = prev;
            if (detailUser.value && detailUser.value.id === user.id) detailUser.value.can_manage_koperasi = prev;
            if (props.users?.data) {
                const found = props.users.data.find(u => u.id === user.id);
                if (found) found.can_manage_koperasi = prev;
            }
            Swal.fire('GAGAL', 'Gagal memperbarui hak akses Pengurus Simpan Pinjam.', 'error');
        }
    });
};

const toggleTechnicalCashAccess = (user) => {
    if (!user) return;
    const prev = Boolean(user.can_access_technical_cash);
    user.can_access_technical_cash = !prev;
    if (detailUser.value && detailUser.value.id === user.id) {
        detailUser.value.can_access_technical_cash = user.can_access_technical_cash;
    }
    if (props.users?.data) {
        const found = props.users.data.find(u => u.id === user.id);
        if (found) found.can_access_technical_cash = user.can_access_technical_cash;
    }

    router.post(route('users.toggle-technical-cash-access', user.id), {}, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            const Toast = Swal.mixin({
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 2000,
                timerProgressBar: true
            });
            Toast.fire({
                icon: 'success',
                title: `Akses Kas Teknis: ${user.can_access_technical_cash ? 'DIBERIKAN (AKTIF)' : 'DINONAKTIFKAN'}`
            });
        },
        onError: () => {
            user.can_access_technical_cash = prev;
            if (detailUser.value && detailUser.value.id === user.id) detailUser.value.can_access_technical_cash = prev;
            if (props.users?.data) {
                const found = props.users.data.find(u => u.id === user.id);
                if (found) found.can_access_technical_cash = prev;
            }
            Swal.fire('GAGAL', 'Gagal memperbarui hak akses Buku Kas Unit Teknis.', 'error');
        }
    });
};

const toggleIbuBetiAccess = (user) => {
    if (!user) return;
    const prev = Boolean(user.can_access_ibu_beti);
    user.can_access_ibu_beti = !prev;
    if (detailUser.value && detailUser.value.id === user.id) {
        detailUser.value.can_access_ibu_beti = user.can_access_ibu_beti;
    }
    if (props.users?.data) {
        const found = props.users.data.find(u => u.id === user.id);
        if (found) found.can_access_ibu_beti = user.can_access_ibu_beti;
    }

    router.post(route('users.toggle-ibu-beti-access', user.id), {}, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            const Toast = Swal.mixin({
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 2000,
                timerProgressBar: true
            });
            Toast.fire({
                icon: 'success',
                title: `Akses Rekening Ibu Beti: ${user.can_access_ibu_beti ? 'DIBERIKAN (AKTIF)' : 'DINONAKTIFKAN'}`
            });
        },
        onError: () => {
            user.can_access_ibu_beti = prev;
            if (detailUser.value && detailUser.value.id === user.id) detailUser.value.can_access_ibu_beti = prev;
            if (props.users?.data) {
                const found = props.users.data.find(u => u.id === user.id);
                if (found) found.can_access_ibu_beti = prev;
            }
            Swal.fire('GAGAL', 'Gagal memperbarui hak akses Rekening Ibu Beti.', 'error');
        }
    });
};

const toggleMfaAccess = (user) => {
    if (!user) return;
    const prev = Boolean(user.mfa_enabled);
    user.mfa_enabled = !prev;
    if (detailUser.value && detailUser.value.id === user.id) {
        detailUser.value.mfa_enabled = user.mfa_enabled;
    }
    if (props.users?.data) {
        const found = props.users.data.find(u => u.id === user.id);
        if (found) found.mfa_enabled = user.mfa_enabled;
    }

    router.post(route('users.toggle-mfa', user.id), {}, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            const Toast = Swal.mixin({
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 2000,
                timerProgressBar: true
            });
            Toast.fire({
                icon: 'success',
                title: `M2F OTP WhatsApp (${user.name}): ${user.mfa_enabled ? 'AKTIF' : 'NONAKTIF'}`
            });
        },
        onError: () => {
            user.mfa_enabled = prev;
            if (detailUser.value && detailUser.value.id === user.id) detailUser.value.mfa_enabled = prev;
            if (props.users?.data) {
                const found = props.users.data.find(u => u.id === user.id);
                if (found) found.mfa_enabled = prev;
            }
            Swal.fire('GAGAL', 'Gagal memperbarui status M2F OTP WhatsApp.', 'error');
        }
    });
};

const getStatusClass = (status) => {
    return status ? 'bg-emerald-50 text-emerald-600 border-emerald-100 shadow-sm' : 'bg-rose-50 text-rose-600 border-rose-100 shadow-sm';
};

// --- AUTO REFRESH (Opsional) ---
let interval = null;
onMounted(() => {
    // interval = setInterval(() => router.reload({ only: ['users'] }), 10000);
});
onUnmounted(() => {
    if (interval) clearInterval(interval);
});
</script>

<template>
    <Head title="Otoritas Akses Personel" />

    <AuthenticatedLayout>
        <div class="space-y-6 font-sans">
            
            <!-- Page Header Card -->
            <div class="bg-white p-5 sm:p-6 rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
                <div>
                    <h2 class="font-extrabold text-lg text-slate-900">Otoritas Akses Personel</h2>
                    <p class="text-xs text-slate-500 mt-0.5">Kelola akun personel, peran, aktivasi, dan hak akses fitur.</p>
                </div>

                <div class="flex flex-wrap gap-2 w-full md:w-auto">
                    <button type="button" :class="[ui.btn, ui.secondary]" @click="openPreview">Pratinjau rekap</button>
                    <a :href="route('users.print-token-pdf')" target="_blank" rel="noopener" :class="[ui.btn, ui.secondary]">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V2h12v7M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v8H6z" /></svg>
                        Cetak token PDF
                    </a>
                    <button type="button" :class="[ui.btn, ui.secondary]" @click="openBulkModal">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                        Tambah banyak
                    </button>
                    <button type="button" :class="[ui.btn, ui.primary]" @click="showAddModal = true">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" /></svg>
                        Tambah personel
                    </button>
                </div>
            </div>

            <!-- BANNER ANTREAN PERSONEL DARI SP JAGA -->
            <div v-if="pendingSpPersonnel && pendingSpPersonnel.length > 0" class="p-5 rounded-2xl bg-amber-50 border border-amber-200 flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                <div>
                    <p class="text-sm font-semibold text-slate-900">
                        {{ pendingSpPersonnel.length }} personel dari SP Jaga belum terdaftar
                    </p>
                    <p class="text-xs text-slate-600 mt-0.5 max-w-2xl">
                        Nama, pangkat, dan NRP ditemukan di dokumen SP Jaga Siaga Sintel tetapi belum punya akun. Muat ke pendaftaran masal, lalu cukup lengkapi nomor WhatsApp.
                    </p>
                </div>
                <button type="button" :class="[ui.btn, 'shrink-0 bg-amber-500 hover:bg-amber-600 text-slate-950']" @click="loadPendingSpPersonnel">
                    Muat {{ pendingSpPersonnel.length }} personel
                </button>
            </div>

            <!-- Pengajuan perubahan nama / pangkat / NRP -->
            <section v-if="pengajuanPerubahan.length" class="bg-white p-5 rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs space-y-3" aria-labelledby="judul-pengajuan">
                <h3 id="judul-pengajuan" class="text-sm font-bold text-slate-900">Pengajuan perubahan data ({{ pengajuanPerubahan.length }})</h3>
                <div v-for="p in pengajuanPerubahan" :key="p.id" class="p-4 rounded-2xl border border-slate-200 flex flex-col md:flex-row md:items-center justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-slate-900">{{ p.personel }}</p>
                        <p v-for="x in p.perubahan" :key="x.label" class="text-xs text-slate-600 mt-0.5">{{ x.label }}: <s>{{ x.lama || 'kosong' }}</s> menjadi <b class="text-slate-900">{{ x.baru }}</b></p>
                        <p class="text-xs text-slate-500 mt-1 break-words">Alasan: {{ p.alasan }}</p>
                    </div>
                    <div class="flex gap-2 shrink-0">
                        <button type="button" :disabled="memproses" :class="[ui.btn, ui.danger]" @click="tolakPerubahan(p)">Tolak</button>
                        <button type="button" :disabled="memproses" :class="[ui.btn, ui.primary]" @click="setujuiPerubahan(p)">Setujui</button>
                    </div>
                </div>
            </section>

            <!-- Table Card -->
            <div class="bg-white rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse min-w-[960px]">
                        <thead>
                            <tr class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide bg-slate-50/70 border-b border-slate-100">
                                <th class="py-3 px-5">Personel</th>
                                <th class="py-3 px-4">Status</th>
                                <th class="py-3 px-4">Hak akses</th>
                                <th class="py-3 px-5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="user in users.data" :key="user.id" class="align-top hover:bg-slate-50/60 transition-colors">
                                <!-- Personel -->
                                <td class="py-4 px-5 min-w-[220px]">
                                    <button type="button" class="text-left text-sm font-semibold text-slate-900 hover:text-blue-700 hover:underline cursor-pointer" @click="showPersonnelDetail(user)">{{ user.name }}</button>
                                    <p class="text-xs text-slate-600 mt-0.5">{{ user.pangkat || 'Pangkat belum diisi' }} · NRP {{ user.nrp || '-' }}</p>
                                    <p class="text-xs text-slate-400 mt-0.5 truncate max-w-[260px]">{{ user.email }}<template v-if="user.phone"> · WA {{ user.phone }}</template></p>
                                </td>

                                <!-- Status -->
                                <td class="py-4 px-4 whitespace-nowrap">
                                    <span v-if="user.is_active" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Aktif
                                    </span>
                                    <span v-else-if="user.belum_aktivasi" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-amber-50 text-amber-700">
                                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>Belum aktivasi
                                    </span>
                                    <span v-else class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-rose-50 text-rose-700">
                                        <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>Suspend
                                    </span>
                                </td>

                                <!-- Hak akses: klik untuk menyalakan / mematikan -->
                                <td class="py-4 px-4">
                                    <div class="flex flex-wrap gap-1.5 max-w-[300px]">
                                        <button
                                            v-for="a in [
                                                { label: 'Mitra', on: user.can_access_mitra, fn: toggleMitraAccess, title: 'Hak akses Modul Mitra' },
                                                { label: 'Kas Teknis', on: user.can_access_technical_cash, fn: toggleTechnicalCashAccess, title: 'Hak akses Buku Kas Unit Teknis' },
                                                { label: 'Koperasi', on: user.can_manage_koperasi, fn: toggleKoperasiAccess, title: 'Pengurus Simpan Pinjam (Koperasi)' },
                                                { label: 'Ibu Beti', on: user.can_access_ibu_beti, fn: toggleIbuBetiAccess, title: 'Hak akses Rekening Ibu Beti' },
                                                { label: 'OTP WA', on: user.mfa_enabled, fn: toggleMfaAccess, title: 'Verifikasi login 2 langkah lewat WhatsApp' },
                                            ]"
                                            :key="a.label"
                                            type="button"
                                            class="inline-flex items-center gap-1.5 px-2 py-1 rounded-lg border text-[11px] font-medium transition cursor-pointer"
                                            :class="a.on ? 'bg-blue-50 border-blue-200 text-blue-700 hover:bg-blue-100' : 'bg-white border-slate-200 text-slate-500 hover:bg-slate-50'"
                                            :title="`${a.title}: ${a.on ? 'aktif' : 'mati'} (klik untuk mengubah)`"
                                            :aria-pressed="!!a.on"
                                            @click="a.fn(user)"
                                        >
                                            <span class="w-1.5 h-1.5 rounded-full" :class="a.on ? 'bg-blue-500' : 'bg-slate-300'"></span>{{ a.label }}
                                        </button>
                                    </div>
                                </td>

                                <!-- Aksi -->
                                <td class="py-4 px-5">
                                    <div class="flex flex-wrap items-center justify-end gap-1.5">
                                        <button v-if="user.belum_aktivasi" type="button" class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold cursor-pointer disabled:opacity-60" :disabled="resendingId === user.id" title="Kirim ulang token aktivasi ke WhatsApp personel" @click="resendActivation(user)">
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z" /></svg>
                                            {{ resendingId === user.id ? 'Mengirim...' : 'Kirim ulang aktivasi' }}
                                        </button>
                                        <button v-if="!user.is_active" type="button" class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-medium cursor-pointer" title="Cetak token aktivasi (PDF)" @click="printSingleTokenPdf(user.id)">
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V2h12v7M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v8H6z" /></svg>
                                            PDF
                                        </button>
                                        <button type="button" class="h-8 px-2.5 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-medium cursor-pointer" title="Buat token reset password 6 digit" @click="requestToken(user)">Token reset</button>
                                        <button type="button" class="h-8 px-2.5 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 text-xs font-medium cursor-pointer" title="Ubah password akun secara langsung" @click="openChangePasswordModal(user)">Ubah sandi</button>
                                        <button
                                            type="button"
                                            class="h-8 px-3 rounded-lg text-xs font-semibold cursor-pointer transition"
                                            :class="user.is_active ? 'border border-rose-200 text-rose-600 hover:bg-rose-50' : 'bg-blue-600 hover:bg-blue-700 text-white'"
                                            @click="startConfirmation(user)"
                                        >{{ user.is_active ? 'Suspend' : 'Aktifkan' }}</button>

                                        <span class="w-px h-5 bg-slate-200 mx-0.5" aria-hidden="true"></span>
                                        <button type="button" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-blue-700 cursor-pointer" title="Detail & matriks akses" aria-label="Detail personel" @click="showPersonnelDetail(user)">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" /></svg>
                                        </button>
                                        <button type="button" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-blue-700 cursor-pointer" title="Edit data personel" aria-label="Edit personel" @click="startEdit(user)">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
                                        </button>
                                        <button type="button" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-slate-400 hover:bg-rose-50 hover:text-rose-600 cursor-pointer" title="Hapus personel" aria-label="Hapus personel" @click="deleteUser(user)">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6M4 7h16M10 3h4a1 1 0 011 1v3H9V4a1 1 0 011-1z" /></svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="users.data.length === 0">
                                <td colspan="4" class="py-10 text-center text-sm text-slate-500">Belum ada personel.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="px-5 py-3 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <p class="text-xs text-slate-500">Menampilkan {{ users.from || 0 }}–{{ users.to || 0 }} dari {{ users.total }} personel</p>
                    <div class="flex flex-wrap gap-1">
                        <Link v-for="(link, index) in users.links" :key="index"
                            :href="link.url || '#'" v-html="link.label" preserve-scroll
                            :class="[
                                'min-w-8 px-2.5 py-1.5 rounded-lg text-xs transition',
                                link.active ? 'bg-blue-600 text-white' : 'text-slate-700 hover:bg-slate-100',
                                !link.url ? 'opacity-40 pointer-events-none' : ''
                            ]"
                        />
                    </div>
                </div>
        </div>
        </div>

        <div style="position: absolute; left: -9999px;">
            <div id="area-rekap-personel" class="p-10 bg-white text-black" style="width: 1050px; font-family: Arial, sans-serif;">
                <div class="inline-table uppercase mb-10 text-left text-base font-bold">
                    <p class="leading-none tracking-tight">KOMANDO DAERAH TNI ANGKATAN LAUT</p>
                    <p class="leading-none tracking-tight text-center mt-1">DETASEMEN INTELIJEN</p>
                    <div class="border-b-[2px] border-black mt-2 w-full"></div>
                </div>

                <div class="text-center mb-8 uppercase text-base">
                    <h3 class="font-bold underline tracking-widest leading-none">REKAPITULASI OTORITAS AKSES PERSONEL DIGITAL</h3>
                    <p class="font-normal mt-2 text-sm">Status Data: Per {{ formatLongDate(new Date()) }}</p>
                </div>

                <table class="w-full border-collapse border-[1.5px] border-black text-[10px]">
                    <thead>
                        <tr class="bg-gray-100 uppercase font-bold text-center">
                            <th class="border border-black px-2 py-3 w-[5%]">NO</th>
                            <th class="border border-black px-3 py-3 text-left w-[25%]">NAMA LENGKAP</th>
                            <th class="border border-black px-3 py-3 text-center w-[15%]">PANGKAT</th>
                            <th class="border border-black px-3 py-3 text-center w-[15%]">NRP/NIP</th>
                            <th class="border border-black px-3 py-3 text-left w-[20%]">EMAIL / AKSES</th>
                            <th class="border border-black px-3 py-3 w-[10%]">ROLE</th>
                            <th class="border border-black px-3 py-3 w-[10%]">STATUS</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(u, index) in allUsers" :key="u.id">
                            <td class="border border-black px-2 py-2 text-center">{{ index + 1 }}</td>
                            <td class="border border-black px-3 py-2 font-bold uppercase">{{ u.name }}</td>
                            <td class="border border-black px-3 py-2 text-center uppercase">{{ u.pangkat || '-' }}</td>
                            <td class="border border-black px-3 py-2 text-center font-mono">{{ u.nrp || '-' }}</td>
                            <td class="border border-black px-3 py-2" style="text-transform: none;">{{ u.email }}</td>
                            <td class="border border-black px-3 py-2 text-center uppercase">{{ roleLabels[u.role] || u.role }}</td>
                            <td class="border border-black px-3 py-2 text-center font-bold">{{ u.is_active ? 'TERVERIFIKASI' : 'SUSPEND' }}</td>
                        </tr>
                    </tbody>
                </table>

                <div class="mt-16 flex justify-end text-center text-sm">
                    <div class="w-72">
                        <p class="mb-20 uppercase">Surabaya, {{ formatLongDate(new Date()) }}<br>Admin Otoritas,</p>
                        <p class="font-bold underline leading-none uppercase">{{ $page.props.auth.user.name }}</p>
                        <p class="font-normal mt-1 uppercase">{{ $page.props.auth.user.pangkat || 'STAF' }}</p>
                        <p class="font-normal mt-0.5 uppercase">{{ $page.props.auth.user.nrp ? 'NRP. ' + $page.props.auth.user.nrp : '' }}</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL PRATINJAU REKAP -->
        <div v-if="showPreview" :class="[ui.overlay, 'z-[200]']" role="dialog" aria-modal="true" aria-label="Pratinjau rekap personel">
            <div :class="[ui.panel, 'max-w-6xl h-[90vh]']">
                <div :class="ui.head">
                    <div>
                        <h3 :class="ui.title">Pratinjau rekap personel</h3>
                        <p :class="ui.sub">Kertas A4 mendatar</p>
                    </div>
                    <button type="button" :class="ui.close" aria-label="Tutup" @click="showPreview = false">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>
                <div class="flex-1 overflow-y-auto bg-slate-100 p-4 md:p-8 flex justify-center items-start">
                    <img :src="previewImage" alt="Pratinjau rekap personel" class="shadow-lg border border-slate-200 bg-white max-w-full h-auto" />
                </div>
                <div :class="ui.foot">
                    <button type="button" :class="[ui.btn, ui.secondary]" @click="showPreview = false">Batal</button>
                    <button type="button" :class="[ui.btn, ui.primary]" @click="downloadPDF(); showPreview = false">Unduh PDF rekap</button>
                </div>
            </div>
        </div>

        <!-- MODAL TAMBAH PERSONEL -->
        <div v-if="showAddModal" :class="ui.overlay" role="dialog" aria-modal="true" aria-labelledby="judul-tambah">
            <form :class="[ui.panel, 'max-w-xl']" @submit.prevent="submitAdd">
                <div :class="ui.head">
                    <div>
                        <h3 id="judul-tambah" :class="ui.title">Tambah personel</h3>
                        <p :class="ui.sub">Token aktivasi dikirim otomatis ke WhatsApp personel.</p>
                    </div>
                    <button type="button" :class="ui.close" aria-label="Tutup" @click="showAddModal = false">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>
                <div :class="[ui.body, 'grid grid-cols-2 gap-4']">
                    <label class="col-span-2"><span :class="ui.label">Nama lengkap</span>
                        <input v-model="addForm.name" type="text" placeholder="Nama sesuai data dinas" :class="ui.input" required />
                    </label>
                    <label><span :class="ui.label">Pangkat</span>
                        <input v-model="addForm.pangkat" type="text" placeholder="Serda" :class="ui.input" required />
                    </label>
                    <label><span :class="ui.label">NRP / NIP</span>
                        <input v-model="addForm.nrp" type="text" placeholder="Nomor identitas" :class="ui.input" required />
                    </label>
                    <label class="col-span-2"><span :class="ui.label">Peran</span>
                        <select v-model="addForm.role" :class="ui.input">
                            <option v-for="(label, val) in roleLabels" :key="val" :value="val">{{ label }}</option>
                        </select>
                    </label>
                    <label><span :class="[ui.label, 'flex items-center justify-between']">Email <span class="text-[11px] font-medium text-blue-600">terisi otomatis</span></span>
                        <input v-model="addForm.email" type="email" placeholder="dari NRP / nama" :class="ui.input" required @input="isEmailManuallyEdited = true" />
                    </label>
                    <label><span :class="ui.label">Nomor WhatsApp</span>
                        <input v-model="addForm.phone" type="tel" placeholder="0812xxxxxxxx" :class="ui.input" required />
                    </label>
                    <div class="col-span-2 flex items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3">
                        <div>
                            <p class="text-sm font-semibold text-slate-800">OTP WhatsApp saat login</p>
                            <p class="text-xs text-slate-500">Wajib memasukkan kode dari WhatsApp setiap login.</p>
                        </div>
                        <button type="button" role="switch" :aria-checked="!!addForm.mfa_enabled" aria-label="OTP WhatsApp saat login" class="relative inline-flex h-6 w-11 shrink-0 rounded-full transition cursor-pointer" :class="addForm.mfa_enabled ? 'bg-blue-600' : 'bg-slate-300'" @click="addForm.mfa_enabled = !addForm.mfa_enabled">
                            <span class="inline-block h-5 w-5 mt-0.5 rounded-full bg-white shadow transition-transform" :class="addForm.mfa_enabled ? 'translate-x-[22px]' : 'translate-x-0.5'"></span>
                        </button>
                    </div>
                </div>
                <div :class="ui.foot">
                    <button type="button" :class="[ui.btn, ui.secondary]" @click="showAddModal = false">Batal</button>
                    <button type="submit" :class="[ui.btn, ui.primary]" :disabled="addForm.processing">{{ addForm.processing ? 'Menyimpan...' : 'Buat akun & kirim WA' }}</button>
                </div>
            </form>
        </div>

        <!-- MODAL EDIT PERSONEL -->
        <div v-if="showEditModal" :class="ui.overlay" role="dialog" aria-modal="true" aria-labelledby="judul-edit">
            <form :class="[ui.panel, 'max-w-xl']" @submit.prevent="submitEdit">
                <div :class="ui.head">
                    <div>
                        <h3 id="judul-edit" :class="ui.title">Edit data personel</h3>
                        <p :class="ui.sub">{{ editForm.name }}</p>
                    </div>
                    <button type="button" :class="ui.close" aria-label="Tutup" @click="showEditModal = false">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>
                <div :class="[ui.body, 'grid grid-cols-2 gap-4']">
                    <label class="col-span-2"><span :class="ui.label">Nama lengkap</span>
                        <input v-model="editForm.name" type="text" :class="ui.input" />
                    </label>
                    <label><span :class="ui.label">Pangkat</span>
                        <input v-model="editForm.pangkat" type="text" :class="ui.input" />
                    </label>
                    <label><span :class="ui.label">NRP / NIP</span>
                        <input v-model="editForm.nrp" type="text" :class="ui.input" />
                    </label>
                    <label><span :class="ui.label">Email</span>
                        <input v-model="editForm.email" type="email" :class="ui.input" />
                    </label>
                    <label><span :class="ui.label">Nomor WhatsApp</span>
                        <input v-model="editForm.phone" type="tel" :class="ui.input" />
                    </label>
                    <label class="col-span-2"><span :class="ui.label">Kata sandi baru <span class="font-normal text-slate-400">(kosongkan bila tidak diubah)</span></span>
                        <input v-model="editForm.password" type="password" placeholder="Biarkan kosong" :class="ui.input" autocomplete="new-password" />
                    </label>
                    <div class="col-span-2 flex items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3">
                        <div>
                            <p class="text-sm font-semibold text-slate-800">OTP WhatsApp saat login</p>
                            <p class="text-xs text-slate-500">Kode dikirim ke nomor WhatsApp personel setiap login.</p>
                        </div>
                        <button type="button" role="switch" :aria-checked="!!editForm.mfa_enabled" aria-label="OTP WhatsApp saat login" class="relative inline-flex h-6 w-11 shrink-0 rounded-full transition cursor-pointer" :class="editForm.mfa_enabled ? 'bg-blue-600' : 'bg-slate-300'" @click="editForm.mfa_enabled = !editForm.mfa_enabled">
                            <span class="inline-block h-5 w-5 mt-0.5 rounded-full bg-white shadow transition-transform" :class="editForm.mfa_enabled ? 'translate-x-[22px]' : 'translate-x-0.5'"></span>
                        </button>
                    </div>
                </div>
                <div :class="ui.foot">
                    <button type="button" :class="[ui.btn, ui.secondary]" @click="showEditModal = false">Batal</button>
                    <button type="submit" :class="[ui.btn, ui.primary]" :disabled="editForm.processing">{{ editForm.processing ? 'Menyimpan...' : 'Simpan perubahan' }}</button>
                </div>
            </form>
        </div>

        <!-- MODAL KONFIRMASI KATA SANDI ADMIN (AKTIFKAN / SUSPEND) -->
        <div v-if="showPasswordModal" :class="[ui.overlay, 'z-[110]']" role="dialog" aria-modal="true" aria-labelledby="judul-konfirmasi">
            <form :class="[ui.panel, 'max-w-sm']" @submit.prevent="submitConfirmation">
                <div :class="ui.head">
                    <div>
                        <h3 id="judul-konfirmasi" :class="ui.title">{{ selectedUser?.is_active ? 'Suspend akun' : 'Aktifkan akun' }}</h3>
                        <p :class="ui.sub">{{ selectedUser?.name }} · masukkan kata sandi Anda untuk melanjutkan.</p>
                    </div>
                    <button type="button" :class="ui.close" aria-label="Tutup" @click="showPasswordModal = false">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>
                <div :class="ui.body">
                    <label><span :class="ui.label">Kata sandi admin</span>
                        <input v-model="form.password" type="password" :class="ui.input" autocomplete="current-password" autofocus />
                    </label>
                    <p v-if="form.errors.password" class="text-xs text-rose-600 mt-1.5">{{ form.errors.password }}</p>
                </div>
                <div :class="ui.foot">
                    <button type="button" :class="[ui.btn, ui.secondary]" @click="showPasswordModal = false">Batal</button>
                    <button type="submit" :class="[ui.btn, selectedUser?.is_active ? 'bg-rose-600 hover:bg-rose-700 text-white' : ui.primary]" :disabled="form.processing">
                        {{ form.processing ? 'Memproses...' : (selectedUser?.is_active ? 'Suspend' : 'Aktifkan') }}
                    </button>
                </div>
            </form>
        </div>

        <!-- MODAL DETAIL PERSONEL & HAK AKSES FITUR -->
        <div v-if="showDetailModal && detailUser" :class="ui.overlay" role="dialog" aria-modal="true" aria-labelledby="judul-detail">
            <div :class="[ui.panel, 'max-w-3xl max-h-[92vh]']">
                <div :class="ui.head">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-11 h-11 shrink-0 rounded-xl bg-blue-600 text-white font-bold text-lg flex items-center justify-center uppercase">
                            {{ detailUser.name ? detailUser.name.charAt(0) : 'P' }}
                        </div>
                        <div class="min-w-0">
                            <h3 id="judul-detail" :class="[ui.title, 'truncate']">{{ detailUser.name }}</h3>
                            <p class="text-xs text-slate-600">{{ detailUser.pangkat || 'Pangkat belum diisi' }} · NRP {{ detailUser.nrp || '-' }} · {{ roleLabels[detailUser.role] || detailUser.role }}</p>
                            <p class="text-xs text-slate-400 truncate">{{ detailUser.email }}<template v-if="detailUser.phone"> · WA {{ detailUser.phone }}</template></p>
                        </div>
                    </div>
                    <button type="button" :class="ui.close" aria-label="Tutup" @click="showDetailModal = false">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <div :class="[ui.body, 'overflow-y-auto space-y-5 custom-scrollbar']">
                    <!-- Status akun -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3">
                        <div class="flex items-center gap-2">
                            <span class="text-xs font-semibold text-slate-600">Status akun</span>
                            <span v-if="detailUser.is_active" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Aktif</span>
                            <span v-else-if="detailUser.belum_aktivasi" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-amber-50 text-amber-700"><span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>Belum aktivasi</span>
                            <span v-else class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-rose-50 text-rose-700"><span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>Suspend</span>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button v-if="detailUser.belum_aktivasi" type="button" :class="[ui.btn, 'h-9 bg-emerald-600 hover:bg-emerald-700 text-white']" :disabled="resendingId === detailUser.id" @click="resendActivation(detailUser)">
                                {{ resendingId === detailUser.id ? 'Mengirim...' : 'Kirim ulang aktivasi' }}
                            </button>
                            <button v-if="!detailUser.is_active" type="button" :class="[ui.btn, ui.secondary, 'h-9']" @click="printSingleTokenPdf(detailUser.id)">Cetak token PDF</button>
                            <button type="button" :class="[ui.btn, 'h-9', detailUser.is_active ? ui.danger : ui.primary]" @click="startConfirmation(detailUser)">
                                {{ detailUser.is_active ? 'Suspend akun' : 'Aktifkan akun' }}
                            </button>
                        </div>
                    </div>

                    <!-- Hak akses yang bisa diubah -->
                    <div>
                        <div class="flex items-baseline justify-between mb-2">
                            <h4 class="text-sm font-semibold text-slate-900">Hak akses fitur</h4>
                            <p class="text-xs text-slate-500">Klik kartu untuk menyalakan / mematikan</p>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <button
                                v-for="t in detailToggles()"
                                :key="t.key"
                                type="button"
                                role="switch"
                                :aria-checked="!!detailUser[t.key]"
                                class="text-left flex items-start justify-between gap-3 rounded-xl border px-4 py-3 transition cursor-pointer"
                                :class="detailUser[t.key] ? 'border-blue-300 bg-blue-50/60' : 'border-slate-200 bg-white hover:bg-slate-50'"
                                @click="t.fn(detailUser)"
                            >
                                <span>
                                    <span class="block text-sm font-semibold text-slate-900">{{ t.label }}</span>
                                    <span class="block text-xs text-slate-500 mt-0.5">{{ t.desc }}</span>
                                </span>
                                <span class="relative inline-flex h-6 w-11 shrink-0 rounded-full transition" :class="detailUser[t.key] ? 'bg-blue-600' : 'bg-slate-300'" aria-hidden="true">
                                    <span class="inline-block h-5 w-5 mt-0.5 rounded-full bg-white shadow transition-transform" :class="detailUser[t.key] ? 'translate-x-[22px]' : 'translate-x-0.5'"></span>
                                </span>
                            </button>
                        </div>
                    </div>

                    <!-- Akses bawaan (tidak bisa diubah di sini) -->
                    <div>
                        <h4 class="text-sm font-semibold text-slate-900 mb-2">Akses bawaan</h4>
                        <dl class="rounded-xl border border-slate-200 divide-y divide-slate-100 text-sm">
                            <div class="flex items-center justify-between gap-4 px-4 py-2.5">
                                <dt class="text-slate-600">Tanda tangan digital (TTE)</dt>
                                <dd class="font-semibold text-slate-900">{{ (detailUser.role === 'admin' || detailUser.role === 'komandan') ? 'Penanda tangan' : 'Pemohon dokumen' }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-4 px-4 py-2.5">
                                <dt class="text-slate-600">Agenda surat & SKHPP</dt>
                                <dd class="font-semibold text-slate-900">Diberikan</dd>
                            </div>
                            <div class="flex items-center justify-between gap-4 px-4 py-2.5">
                                <dt class="text-slate-600">Cloud & backup PC</dt>
                                <dd class="font-semibold text-slate-900">50 GB</dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <div :class="[ui.foot, 'justify-between']">
                    <div class="flex flex-wrap gap-2">
                        <button type="button" :class="[ui.btn, ui.secondary]" @click="startEdit(detailUser)">Edit data</button>
                        <button type="button" :class="[ui.btn, ui.secondary]" @click="openChangePasswordModal(detailUser)">Ubah kata sandi</button>
                    </div>
                    <button type="button" :class="[ui.btn, ui.primary]" @click="showDetailModal = false">Tutup</button>
                </div>
            </div>
        </div>

        <!-- MODAL TAMBAH PERSONEL BANYAK (BULK) -->
        <div v-if="showBulkModal" :class="ui.overlay" role="dialog" aria-modal="true" aria-labelledby="judul-bulk">
            <div :class="[ui.panel, 'max-w-6xl']">
                <div :class="ui.head">
                    <div>
                        <h3 id="judul-bulk" :class="ui.title">Tambah banyak personel</h3>
                        <p :class="ui.sub">Token aktivasi dicetak dalam PDF setelah disimpan (tanpa kirim WhatsApp). Kolom bertanda * wajib.</p>
                    </div>
                    <button type="button" :class="ui.close" aria-label="Tutup" @click="showBulkModal = false">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <div :class="ui.body">
                    <div class="overflow-x-auto max-h-[55vh] custom-scrollbar rounded-xl border border-slate-200">
                        <table class="w-full text-left text-sm border-collapse min-w-[900px]">
                            <thead class="sticky top-0 bg-slate-50 z-10">
                                <tr class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide border-b border-slate-200">
                                    <th class="py-2.5 px-3 w-10 text-center">No</th>
                                    <th class="py-2.5 px-2">Nama lengkap *</th>
                                    <th class="py-2.5 px-2 w-36">Pangkat *</th>
                                    <th class="py-2.5 px-2 w-36">NRP / NIP *</th>
                                    <th class="py-2.5 px-2 w-48">Peran *</th>
                                    <th class="py-2.5 px-2">Email</th>
                                    <th class="py-2.5 px-2 w-40">Nomor WA</th>
                                    <th class="py-2.5 px-2 w-10"><span class="sr-only">Hapus baris</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="(row, idx) in bulkRows" :key="idx">
                                    <td class="py-2 px-3 text-center text-xs text-slate-400 tabular-nums">{{ idx + 1 }}</td>
                                    <td class="py-2 px-2"><input v-model="row.name" type="text" placeholder="Nama lengkap" :class="ui.input" required /></td>
                                    <td class="py-2 px-2"><input v-model="row.pangkat" type="text" placeholder="Peltu" :class="ui.input" required /></td>
                                    <td class="py-2 px-2"><input v-model="row.nrp" type="text" placeholder="84025" :class="ui.input" required /></td>
                                    <td class="py-2 px-2">
                                        <select v-model="row.role" :class="ui.input">
                                            <option v-for="(label, val) in roleLabels" :key="val" :value="val">{{ label }}</option>
                                        </select>
                                    </td>
                                    <td class="py-2 px-2"><input v-model="row.email" type="email" placeholder="Otomatis bila kosong" :class="ui.input" /></td>
                                    <td class="py-2 px-2"><input v-model="row.phone" type="tel" placeholder="08xxxxxxxxxx" :class="ui.input" /></td>
                                    <td class="py-2 px-2 text-center">
                                        <button v-if="bulkRows.length > 1" type="button" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-slate-400 hover:bg-rose-50 hover:text-rose-600 cursor-pointer" :aria-label="`Hapus baris ${idx + 1}`" @click="removeBulkRow(idx)">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div :class="[ui.foot, 'justify-between']">
                    <button type="button" :class="[ui.btn, ui.secondary]" @click="addBulkRow">+ Tambah baris</button>
                    <div class="flex gap-2">
                        <button type="button" :class="[ui.btn, ui.secondary]" @click="showBulkModal = false">Batal</button>
                        <button type="button" :class="[ui.btn, ui.primary]" :disabled="isSubmittingBulk" @click="submitBulk">
                            {{ isSubmittingBulk ? 'Memproses...' : `Simpan ${bulkRows.length} personel & cetak token` }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.custom-scrollbar::-webkit-scrollbar { width: 4px; }
.custom-scrollbar::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 10px; }
/* Style untuk PDF Rekap agar font mono NRP terlihat jelas */
.font-mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
}
</style>
