<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ref, computed, onMounted, onUnmounted } from 'vue';
import Swal from 'sweetalert2';
import { fotoSkhppUrl } from '@/Utils/skhppFoto';

const props = defineProps({
    submissions: Object,
    stats: Object,
    sintelStats: Object,
    sintelUsers: Array,
    otherUsers: Array,
    filters: Object,
    stages: Array,
});

const page = usePage();
const isAdmin = computed(() => page.props.auth.user.role === 'admin');

const searchQuery = ref(props.filters?.search || '');
const selectedStage = ref(props.filters?.stage || 'all');
const selectedStatus = ref(props.filters?.status || 'all');
const selectedPengambilan = ref(props.filters?.pengambilan || 'all');
const selectedKategori = ref(props.filters?.kategori || 'all');
const selectedSort = ref(props.filters?.sort || 'terbaru');

const handleFilter = () => {
    router.get(route('sc-submissions.index'), {
        search: searchQuery.value,
        stage: selectedStage.value,
        status: selectedStatus.value,
        pengambilan: selectedPengambilan.value,
        kategori: selectedKategori.value,
        sort: selectedSort.value,
    }, {
        preserveState: true,
        preserveScroll: true,
    });
};

const resetFilter = () => {
    searchQuery.value = '';
    selectedStage.value = 'all';
    selectedStatus.value = 'all';
    selectedPengambilan.value = 'all';
    selectedKategori.value = 'all';
    selectedSort.value = 'terbaru';
    handleFilter();
};

const getExportPdfUrl = () => {
    const params = new URLSearchParams();
    if (searchQuery.value) params.append('search', searchQuery.value);
    if (selectedStage.value && selectedStage.value !== 'all') params.append('stage', selectedStage.value);
    if (selectedStatus.value && selectedStatus.value !== 'all') params.append('status', selectedStatus.value);
    if (selectedPengambilan.value && selectedPengambilan.value !== 'all') params.append('pengambilan', selectedPengambilan.value);
    if (selectedKategori.value && selectedKategori.value !== 'all') params.append('kategori', selectedKategori.value);
    if (selectedSort.value) params.append('sort', selectedSort.value);
    const qs = params.toString();
    return route('sc-submissions.pdf') + (qs ? '?' + qs : '');
};

// Modal Pencatatan Pengambilan SC
const isTakenModalOpen = ref(false);
const isSubmittingTaken = ref(false);
const activeSubmissionForTaken = ref(null);
const takenForm = ref({
    is_taken: 1,
    taken_at: '',
    tanggal_sc: '',
    nomor_sc: '',
    taken_by: '',
    catatan: '',
});

const openTakenModal = (sub) => {
    activeSubmissionForTaken.value = sub;
    isSubmittingTaken.value = false;

    const todayDate = new Date().toISOString().split('T')[0];
    const nowLocal = new Date();
    const localIso = new Date(nowLocal.getTime() - (nowLocal.getTimezoneOffset() * 60000)).toISOString().slice(0, 16);

    takenForm.value = {
        is_taken: sub.is_taken ? 1 : 1,
        taken_at: sub.taken_at ? new Date(sub.taken_at).toISOString().slice(0, 16) : localIso,
        tanggal_sc: sub.tanggal_sc ? sub.tanggal_sc.slice(0, 10) : todayDate,
        nomor_sc: sub.nomor_sc || '',
        taken_by: sub.taken_by || sub.nama,
        catatan: '',
    };
    isTakenModalOpen.value = true;
};

const submitToggleTaken = () => {
    if (!activeSubmissionForTaken.value || isSubmittingTaken.value) return;
    isSubmittingTaken.value = true;

    router.post(route('sc-submissions.toggle-taken', activeSubmissionForTaken.value.id), takenForm.value, {
        preserveScroll: true,
        onSuccess: () => {
            isTakenModalOpen.value = false;
            Swal.fire({
                title: 'Status Pengambilan Diperbarui',
                text: 'Catatan pengambilan berkas SC berhasil disimpan.',
                icon: 'success',
                confirmButtonColor: '#2563eb',
            });
        },
        onError: (err) => {
            Swal.fire({
                title: 'Gagal Memperbarui',
                text: Object.values(err)[0] || 'Terjadi gangguan saat menyimpan status pengambilan.',
                icon: 'error',
                confirmButtonColor: '#dc2626',
            });
        },
        onFinish: () => {
            isSubmittingTaken.value = false;
        }
    });
};

// Sinkronisasi SKHPP Terbit Otomatis
const isSyncingSkhpp = ref(false);
const syncSkhpp = () => {
    Swal.fire({
        title: 'Konfirmasi Sinkronisasi',
        text: 'Tambahkan permintaan foto, SKHPP yang sedang diproses, dan SKHPP terbit yang belum ada di Tracking SC? Tahapnya menyesuaikan posisi SKHPP masing-masing.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#2563eb',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Ya, Sinkronkan!',
        cancelButtonText: 'Batal',
    }).then((result) => {
        if (result.isConfirmed) {
            isSyncingSkhpp.value = true;
            router.post(route('sc-submissions.sync-skhpp'), {}, {
                preserveScroll: true,
                onSuccess: () => {
                    Swal.fire({
                        title: 'Sinkronisasi Berhasil',
                        text: 'Berkas SKHPP yang belum tercatat sudah ditambahkan ke Tracking SC.',
                        icon: 'success',
                        confirmButtonColor: '#2563eb',
                    });
                },
                onError: (err) => {
                    Swal.fire({
                        title: 'Gagal Sinkronisasi',
                        text: Object.values(err)[0] || 'Terjadi gangguan saat sinkronisasi berkas.',
                        icon: 'error',
                        confirmButtonColor: '#dc2626',
                    });
                },
                onFinish: () => {
                    isSyncingSkhpp.value = false;
                }
            });
        }
    });
};

// State & Logika Modal Kirim Notifikasi ke Staf Intel
const isNotifyModalOpen = ref(false);
const isSubmittingNotification = ref(false);
const notifyRecipientType = ref('user'); // 'user' | 'custom'
const selectedSintelUserId = ref('');
const notifyScope = ref('stage_6_9'); // 'stage_6_9' | 'stage_5_9'
const notifyCustomPangkat = ref('');
const notifyCustomNama = ref('');
const notifyCustomNrp = ref('');
const notifyCustomPhone = ref('');
const notifyCatatanTambahan = ref('');

const sintelUsersList = computed(() => props.sintelUsers || []);
const otherUsersList = computed(() => props.otherUsers || []);

const currentNotifyStats = computed(() => {
    if (notifyScope.value === 'stage_5_9') {
        return props.sintelStats?.stage_5_9 || { dinas: 0, perusahaan: 0, total: 0 };
    }
    return props.sintelStats?.stage_6_9 || { dinas: 0, perusahaan: 0, total: 0 };
});

const selectedUserObj = computed(() => {
    if (!selectedSintelUserId.value) return null;
    return [...sintelUsersList.value, ...otherUsersList.value].find(u => String(u.id) === String(selectedSintelUserId.value)) || null;
});

const onSelectUser = () => {
    if (selectedUserObj.value) {
        notifyCustomPangkat.value = selectedUserObj.value.pangkat || '';
        notifyCustomNama.value = selectedUserObj.value.name || '';
        notifyCustomNrp.value = selectedUserObj.value.nrp || '';
        notifyCustomPhone.value = selectedUserObj.value.phone || '';
    }
};

const formattedRecipient = computed(() => {
    const p = (notifyCustomPangkat.value || '').trim();
    const n = (notifyCustomNama.value || '').trim();
    const nrp = (notifyCustomNrp.value || '').trim();
    
    const parts = [];
    if (p) parts.push(p);
    if (n) parts.push(n);
    if (nrp) parts.push(`NRP ${nrp}`);
    
    if (parts.length === 0) return 'Yth. Personel Staf Intelijen';
    return `Yth. ${parts.join(' ')}`;
});

const generatedPreviewMessage = computed(() => {
    const stats = currentNotifyStats.value;
    const recipient = formattedRecipient.value;
    const trackingUrl = typeof window !== 'undefined' ? (window.location.origin + '/sc-submissions') : 'https://sisinden.my.id/sc-submissions';
    
    let msg = `*PEMBERITAHUAN BERKAS SECURITY CLEARANCE (SC)*\n*DETASEMEN INTELIJEN KODAERAL V*\n\n${recipient}\n\nDisampaikan informasi bahwa saat ini terdapat berkas pengajuan Security Clearance (SC) yang perlu ditindaklanjuti dan diperbarui oleh Staf Intelijen:\n\n- Berkas Dinas: ${stats.dinas} berkas\n- Berkas Perusahaan: ${stats.perusahaan} berkas\n- Total Berkas: ${stats.total} berkas\n\n`;
    
    if (notifyCatatanTambahan.value && notifyCatatanTambahan.value.trim()) {
        msg += `Catatan: ${notifyCatatanTambahan.value.trim()}\n\n`;
    }
    
    msg += `Mohon perkenan untuk melakukan pembaruan berkas melalui tautan sistem SINDEN:\n${trackingUrl}\n*(Silakan login menggunakan NRP dan Password Anda)*\n\nDemikian pemberitahuan ini disampaikan. Terima kasih.`;
    return msg;
});

const openNotifyModal = () => {
    if (sintelUsersList.value.length > 0 && !selectedSintelUserId.value) {
        selectedSintelUserId.value = sintelUsersList.value[0].id;
        onSelectUser();
    } else if (selectedUserObj.value) {
        onSelectUser();
    }
    isNotifyModalOpen.value = true;
};

const submitSendNotification = () => {
    if (isSubmittingNotification.value) return;
    
    const phone = (notifyCustomPhone.value || '').trim();
    const nama = (notifyCustomNama.value || '').trim();
    
    if (!nama) {
        Swal.fire({
            title: 'Nama Penerima Wajib Diisi',
            text: 'Silakan pilih personel atau masukkan nama penerima notifikasi.',
            icon: 'warning',
            confirmButtonColor: '#4f46e5',
        });
        return;
    }
    
    if (!phone) {
        Swal.fire({
            title: 'Nomor WhatsApp Wajib Diisi',
            text: 'Penerima belum memiliki nomor telepon WhatsApp. Silakan isi nomor WhatsApp tujuan.',
            icon: 'warning',
            confirmButtonColor: '#4f46e5',
        });
        return;
    }
    
    isSubmittingNotification.value = true;
    router.post(route('sc-submissions.notify-sintel'), {
        user_id: notifyRecipientType.value === 'user' ? selectedSintelUserId.value : null,
        pangkat: notifyCustomPangkat.value,
        nama: notifyCustomNama.value,
        nrp: notifyCustomNrp.value,
        phone: phone,
        scope: notifyScope.value,
        catatan_tambahan: notifyCatatanTambahan.value,
    }, {
        preserveScroll: true,
        onSuccess: () => {
            isNotifyModalOpen.value = false;
            Swal.fire({
                title: 'Notifikasi Terkirim',
                text: `Notifikasi rekap pengajuan berkas SC berhasil dikirim ke WhatsApp ${formattedRecipient.value} (${phone}).`,
                icon: 'success',
                confirmButtonColor: '#4f46e5',
            });
        },
        onError: (err) => {
            Swal.fire({
                title: 'Gagal Mengirim',
                text: Object.values(err)[0] || 'Terjadi kesalahan saat mengirim notifikasi ke server WhatsApp.',
                icon: 'error',
                confirmButtonColor: '#dc2626',
            });
        },
        onFinish: () => {
            isSubmittingNotification.value = false;
        }
    });
};

// Modal Tambah Pengajuan Baru
const isCreateModalOpen = ref(false);
const isSubmittingCreate = ref(false);
const createFileInputRef = ref(null);
const createForm = ref({
    kategori_sc: 'dinas',
    nama: '',
    pangkat_korps: '',
    identifier_type: 'nrp',
    identifier_number: '',
    tanggal_lahir: '',
    kesatuan: '',
    jabatan: '',
    phone: '',
    keperluan: '',
    current_stage: 1,
    status: 'proses',
    catatan_petugas: '',
    nomor_surat_rh: '',
    nomor_skhpp: '',
    nomor_sc: '',
    file_skhpp: null,
});

const resetCreateForm = () => {
    createForm.value = {
        kategori_sc: 'dinas',
        nama: '',
        pangkat_korps: '',
        identifier_type: 'nrp',
        identifier_number: '',
        tanggal_lahir: '',
        kesatuan: '',
        jabatan: '',
        phone: '',
        keperluan: '',
        current_stage: 1,
        status: 'proses',
        catatan_petugas: '',
        nomor_surat_rh: '',
        nomor_skhpp: '',
        nomor_sc: '',
        file_skhpp: null,
    };
    if (createFileInputRef.value) {
        createFileInputRef.value.value = '';
    }
    isSubmittingCreate.value = false;
};

const openCreateModal = () => {
    resetCreateForm();
    isCreateModalOpen.value = true;
};

const closeCreateModal = () => {
    isCreateModalOpen.value = false;
    resetCreateForm();
};

const handleCreateFileSkhpp = (e) => {
    createForm.value.file_skhpp = e.target.files[0] || null;
};

const submitCreate = () => {
    if (isSubmittingCreate.value) return;
    isSubmittingCreate.value = true;

    router.post(route('sc-submissions.store'), createForm.value, {
        preserveScroll: true,
        onSuccess: () => {
            isCreateModalOpen.value = false;
            resetCreateForm();
            Swal.fire({
                title: 'Berhasil Didaftarkan',
                text: 'Pengajuan Security Clearance baru berhasil dicatat ke sistem.',
                icon: 'success',
                confirmButtonColor: '#2563eb',
            });
        },
        onError: (err) => {
            Swal.fire({
                title: 'Gagal Mendaftarkan',
                text: Object.values(err)[0] || 'Gagal mendaftarkan berkas pengajuan.',
                icon: 'error',
                confirmButtonColor: '#dc2626',
            });
        },
        onFinish: () => {
            isSubmittingCreate.value = false;
        }
    });
};

// Modal Pembaruan Tahapan Cepat (Quick Stage Update)
const isUpdateStageModalOpen = ref(false);
const isSubmittingStage = ref(false);
const activeSubmissionForStage = ref(null);
const stageForm = ref({
    stage: 1,
    notes: '',
    status: 'proses',
    nomor_skhpp: '',
    nomor_sc: '',
    file_skhpp: null,
    file_sc_preview: null,
});

const openUpdateStageModal = (sub) => {
    activeSubmissionForStage.value = sub;
    isSubmittingStage.value = false;
    stageForm.value = {
        stage: sub.current_stage,
        notes: '',
        status: sub.status || 'proses',
        nomor_skhpp: sub.nomor_skhpp || '',
        nomor_sc: sub.nomor_sc || '',
        file_skhpp: null,
        file_sc_preview: null,
    };
    isUpdateStageModalOpen.value = true;
};

const handleStageFileSkhpp = (e) => {
    stageForm.value.file_skhpp = e.target.files[0] || null;
};

const handleStageFileScPreview = (e) => {
    stageForm.value.file_sc_preview = e.target.files[0] || null;
};

const advanceToNextStage = () => {
    if (stageForm.value.stage < 10) {
        stageForm.value.stage++;
        if (stageForm.value.stage === 10) {
            stageForm.value.status = 'selesai';
        }
    }
};

const submitUpdateStage = () => {
    if (!activeSubmissionForStage.value || isSubmittingStage.value) return;
    isSubmittingStage.value = true;

    router.post(route('sc-submissions.update-stage', activeSubmissionForStage.value.id), stageForm.value, {
        preserveScroll: true,
        onSuccess: () => {
            isUpdateStageModalOpen.value = false;
            Swal.fire({
                title: 'Tahapan Diperbarui',
                text: 'Perubahan tahapan berkas SC berhasil disimpan.',
                icon: 'success',
                confirmButtonColor: '#2563eb',
            });
        },
        onError: (err) => {
            Swal.fire({
                title: 'Gagal Memperbarui Tahapan',
                text: Object.values(err)[0] || 'Terjadi kesalahan saat memperbarui tahapan.',
                icon: 'error',
                confirmButtonColor: '#dc2626',
            });
        },
        onFinish: () => {
            isSubmittingStage.value = false;
        }
    });
};

// Modal Petinjau Hasil SC (Untuk Petugas / Admin)
const isPreviewModalOpen = ref(false);
const activeSubmissionForPreview = ref(null);
const previewPdfUrl = computed(() => {
    if (!activeSubmissionForPreview.value || !activeSubmissionForPreview.value.is_sc_preview_available) return null;
    return route('sc-submissions.berkas', [activeSubmissionForPreview.value.id, 'pratinjau']) + '#toolbar=0&navpanes=0&scrollbar=1';
});

const openPreviewModal = (sub) => {
    activeSubmissionForPreview.value = sub;
    isPreviewModalOpen.value = true;
};

const closePreviewModal = () => {
    isPreviewModalOpen.value = false;
    activeSubmissionForPreview.value = null;
};

// Pengamanan Anti-Download: blokir shortcut Ctrl+S, Ctrl+P, F12
const handleKeydown = (e) => {
    if (!isPreviewModalOpen.value) return;
    if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S' || e.key === 'p' || e.key === 'P')) {
        e.preventDefault();
        Swal.fire({
            title: 'Peringatan Kedinasan',
            text: 'Dokumen ini berstatus petinjau sementara dan tidak diizinkan untuk diunduh maupun dicetak.',
            icon: 'warning',
            confirmButtonColor: '#2563eb',
            confirmButtonText: 'Siap, Dimengerti',
        });
    }
    if (e.key === 'PrintScreen') {
        Swal.fire({
            title: 'Peringatan Kedinasan',
            text: 'Fitur tangkapan layar dibatasi untuk berkas petinjau intelijen.',
            icon: 'warning',
            confirmButtonColor: '#2563eb',
            confirmButtonText: 'Siap, Dimengerti',
        });
    }
};

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
});

// Modal Detail / Riwayat Logs
const isLogsModalOpen = ref(false);
const activeSubmissionForLogs = ref(null);

const openLogsModal = (sub) => {
    activeSubmissionForLogs.value = sub;
    isLogsModalOpen.value = true;
};

// Modal Edit Detail Pemohon
const isEditModalOpen = ref(false);
const isSubmittingEdit = ref(false);
const editForm = ref({});

const openEditModal = (sub) => {
    isSubmittingEdit.value = false;
    editForm.value = {
        id: sub.id,
        kategori_sc: sub.kategori_sc || 'dinas',
        nama: sub.nama,
        pangkat_korps: sub.pangkat_korps || '',
        identifier_type: sub.identifier_type,
        identifier_number: sub.identifier_number,
        tanggal_lahir: sub.tanggal_lahir || '',
        kesatuan: sub.kesatuan || '',
        jabatan: sub.jabatan || '',
        phone: sub.phone || '',
        keperluan: sub.keperluan || '',
        status: sub.status,
        nomor_surat_rh: sub.nomor_surat_rh || '',
        nomor_skhpp: sub.nomor_skhpp || '',
        nomor_sc: sub.nomor_sc || '',
    };
    isEditModalOpen.value = true;
};

const submitEdit = () => {
    if (isSubmittingEdit.value) return;
    isSubmittingEdit.value = true;

    router.put(route('sc-submissions.update', editForm.value.id), editForm.value, {
        preserveScroll: true,
        onSuccess: () => {
            isEditModalOpen.value = false;
            Swal.fire({
                title: 'Perubahan Disimpan',
                text: 'Data pemohon SC berhasil diperbarui.',
                icon: 'success',
                confirmButtonColor: '#2563eb',
            });
        },
        onError: (err) => {
            Swal.fire({
                title: 'Gagal Mengubah Data',
                text: Object.values(err)[0] || 'Terjadi kesalahan saat menyimpan perubahan.',
                icon: 'error',
                confirmButtonColor: '#dc2626',
            });
        },
        onFinish: () => {
            isSubmittingEdit.value = false;
        }
    });
};

// Hapus Berkas dengan SweetAlert2
const deleteSubmission = (sub) => {
    Swal.fire({
        title: 'Konfirmasi Penghapusan',
        html: `<p class="text-sm text-slate-600">Yakin ingin menghapus seluruh data pengajuan SC atas nama <b class="text-slate-900">${sub.nama}</b> (<span class="font-mono font-bold text-blue-600">${sub.tracking_code}</span>)?</p><p class="text-xs text-rose-500 mt-2 font-semibold">Tindakan ini akan menghapus berkas PDF terkait dari server dan tidak dapat dibatalkan.</p>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc2626',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Ya, Hapus Berkas!',
        cancelButtonText: 'Batal',
        reverseButtons: true,
    }).then((result) => {
        if (result.isConfirmed) {
            router.delete(route('sc-submissions.destroy', sub.id), {
                preserveScroll: true,
                onSuccess: () => {
                    Swal.fire({
                        title: 'Berhasil Dihapus',
                        text: `Data pengajuan SC atas nama ${sub.nama} telah berhasil dihapus.`,
                        icon: 'success',
                        confirmButtonColor: '#2563eb',
                    });
                },
                onError: (err) => {
                    Swal.fire({
                        title: 'Gagal Menghapus',
                        text: Object.values(err)[0] || 'Gagal menghapus data pengajuan.',
                        icon: 'error',
                        confirmButtonColor: '#dc2626',
                    });
                }
            });
        }
    });
};

const formatDate = (dateStr) => {
    if (!dateStr) return '-';
    const d = new Date(dateStr);
    return d.toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric'
    });
};

const formatDateTime = (dateStr) => {
    if (!dateStr) return '-';
    const d = new Date(dateStr);
    return d.toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
    }) + ' WIB';
};

// Gaya sama dengan halaman SKHPP (Skhpp/Index.vue) dan Pengguna.
const kartu = 'bg-white rounded-2xl sm:rounded-3xl border border-[#E2E8F0] shadow-xs';
const btn = 'inline-flex items-center justify-center gap-1.5 h-10 px-4 rounded-xl text-sm font-semibold transition cursor-pointer';
const label = 'block text-xs font-semibold text-slate-600 mb-1';
const masukan = 'w-full rounded-xl border-slate-200 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 focus:ring-blue-500';
const aksi = 'inline-flex items-center justify-center h-8 px-2.5 rounded-lg text-xs whitespace-nowrap transition cursor-pointer';
const aksiBiasa = `${aksi} border border-slate-200 text-slate-700 hover:bg-slate-50 font-medium`;
const aksiUtama = `${aksi} bg-blue-600 hover:bg-blue-700 text-white font-semibold`;
const ikon = 'w-8 h-8 inline-flex items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-blue-700 cursor-pointer';

const ringkasan = computed(() => {
    const s = props.stats || {};
    return [
        { label: 'Total berkas', nilai: s.total }, { label: 'Sedang berjalan', nilai: s.in_progress },
        { label: 'Di Denintel', nilai: s.at_denintel }, { label: 'Di Sintel', nilai: s.at_sintel }, { label: 'SC terbit', nilai: s.completed },
        { label: 'Sudah diambil', nilai: s.sudah_diambil }, { label: 'Belum diambil', nilai: s.belum_diambil },
    ];
});

// Pangkat dari SKHPP sudah memuat NRP/NIP-nya; jangan ditulis dua kali.
const identitas = (s) => {
    const nomor = `${(s.identifier_type || 'nrp').toUpperCase()} ${s.identifier_number || '-'}`;
    if (!s.pangkat_korps) return nomor;
    return s.pangkat_korps.includes(s.identifier_number) ? s.pangkat_korps : `${s.pangkat_korps} ${nomor}`;
};

const statusSc = (s) => {
    if (s.status === 'ditolak') return { teks: 'Ditolak', kelas: 'bg-rose-50 text-rose-700', titik: 'bg-rose-500' };
    if (s.status === 'selesai' || s.current_stage === 10) return { teks: 'SC terbit', kelas: 'bg-emerald-50 text-emerald-700', titik: 'bg-emerald-500' };
    if (s.status === 'perbaikan') return { teks: 'Perlu perbaikan', kelas: 'bg-amber-50 text-amber-700', titik: 'bg-amber-500' };
    return { teks: s.current_stage > 5 ? 'Proses di Sintel' : 'Proses di Denintel', kelas: 'bg-blue-50 text-blue-700', titik: 'bg-blue-500' };
};

const dokumenSkhpp = (s) => {
    if (s.skhpp?.status === 'approved') return { ada: true, teks: s.skhpp.ttd_mode === 'manual' ? 'SKHPP terbit (TTD manual)' : 'SKHPP terbit (TTD QR)' };
    if (s.skhpp) return { ada: true, teks: s.skhpp.status === 'rejected' ? 'SKHPP sedang direvisi' : 'SKHPP menunggu TTD' };
    return s.file_skhpp_url ? { ada: true, teks: 'SKHPP TTD basah' } : { ada: false, teks: 'SKHPP belum ada' };
};
</script>

<template>
    <Head title="Tracking SC - SINDEN" />

    <AuthenticatedLayout>
        <div class="py-6 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

            <!-- Header -->
            <div :class="[kartu, 'p-5 sm:p-6 space-y-4']">
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div>
                        <h1 class="font-extrabold text-lg text-slate-900">Tracking SC</h1>
                        <p class="text-xs text-slate-500 mt-0.5">Posisi pengajuan Security Clearance. Tahap 1–5 mengikuti SKHPP, tahap 6–10 diperbarui Staf Intelijen.</p>
                    </div>
                    <button type="button" :class="[btn, 'bg-blue-600 hover:bg-blue-700 text-white']" @click="openCreateModal">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" /></svg>
                        Daftarkan berkas SC
                    </button>
                </div>
                <div class="pt-4 border-t border-slate-100 flex flex-wrap gap-1.5">
                    <button type="button" :class="[aksiBiasa, 'disabled:opacity-60']" :disabled="isSyncingSkhpp" title="Tambahkan berkas SKHPP yang belum ada di Tracking SC" @click="syncSkhpp">{{ isSyncingSkhpp ? 'Menyinkronkan…' : 'Sinkronkan SKHPP' }}</button>
                    <button type="button" :class="aksiBiasa" title="Kirim rekap berkas SC ke WhatsApp Staf Intelijen" @click="openNotifyModal">Kirim notifikasi Sintel</button>
                    <a :href="getExportPdfUrl()" target="_blank" rel="noopener" :class="aksiBiasa" title="Cetak buku agenda pengambilan SC sesuai filter">Cetak agenda (PDF)</a>
                    <a :href="route('tracking-sc.index')" target="_blank" rel="noopener" :class="aksiBiasa" title="Buka halaman pelacakan untuk pemohon">Halaman pemohon</a>
                </div>
            </div>

            <!-- Ringkasan -->
            <dl :class="[kartu, 'p-5 grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-4']">
                <div v-for="r in ringkasan" :key="r.label">
                    <dt class="text-xs text-slate-500">{{ r.label }}</dt>
                    <dd class="text-lg font-bold text-slate-900 mt-0.5">{{ r.nilai || 0 }}</dd>
                </div>
            </dl>

            <!-- Filter -->
            <form :class="[kartu, 'p-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4']" @submit.prevent="handleFilter">
                <label><span :class="label">Cari pemohon / nomor</span>
                    <input v-model="searchQuery" type="search" placeholder="Nama, NRP, NIP, NIK, atau nomor SC" :class="masukan" />
                </label>
                <label><span :class="label">Kategori SC</span>
                    <select v-model="selectedKategori" :class="masukan" @change="handleFilter">
                        <option value="all">Semua kategori ({{ stats.total || 0 }})</option>
                        <option value="dinas">SC Dinas, SKHPP-D ({{ stats.total_dinas || 0 }})</option>
                        <option value="perusahaan">SC Perusahaan, SKHPP-P ({{ stats.total_perusahaan || 0 }})</option>
                    </select>
                </label>
                <label><span :class="label">Tahap</span>
                    <select v-model="selectedStage" :class="masukan" @change="handleFilter">
                        <option value="all">Semua tahap</option>
                        <option v-for="stg in stages" :key="stg.id" :value="stg.id">{{ stg.id }}. {{ stg.title }}</option>
                    </select>
                </label>
                <label><span :class="label">Pengambilan</span>
                    <select v-model="selectedPengambilan" :class="masukan" @change="handleFilter">
                        <option value="all">Semua</option>
                        <option value="belum_diambil">Belum diambil</option>
                        <option value="sudah_diambil">Sudah diambil</option>
                    </select>
                </label>
                <label><span :class="label">Urutkan</span>
                    <select v-model="selectedSort" :class="masukan" @change="handleFilter">
                        <option value="terbaru">Terbaru</option>
                        <option value="terlama">Terlama</option>
                        <option value="nama_asc">Nama A–Z</option>
                        <option value="nama_desc">Nama Z–A</option>
                        <option value="nomor_sc">Nomor SC</option>
                        <option value="tanggal_sc">Tanggal SC</option>
                        <option value="tanggal_diambil">Tanggal diambil</option>
                    </select>
                </label>
                <div class="flex items-end gap-2">
                    <button type="submit" :class="[btn, 'flex-1 bg-blue-600 hover:bg-blue-700 text-white']">Cari</button>
                    <button type="button" :class="[btn, 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50']" @click="resetFilter">Reset</button>
                </div>
            </form>

            <!-- Tabel -->
            <div :class="[kartu, 'overflow-hidden']">
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse min-w-[900px]">
                        <thead>
                            <tr class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide bg-slate-50/70 border-b border-slate-100">
                                <th class="py-3 px-5">Pemohon</th>
                                <th class="py-3 px-4">Pengajuan</th>
                                <th class="py-3 px-4">Tahap</th>
                                <th class="py-3 px-4">Dokumen &amp; pengambilan</th>
                                <th class="py-3 px-5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="sub in submissions.data" :key="sub.id" class="align-top hover:bg-slate-50/60 transition-colors">
                                <!-- Pemohon -->
                                <td class="py-4 px-5 min-w-[215px] max-w-[280px]">
                                    <div class="flex items-start gap-3">
                                        <img v-if="sub.skhpp?.foto_1" :src="fotoSkhppUrl(sub.skhpp, 1)" :alt="`Pas foto ${sub.nama}`" loading="lazy" class="w-10 h-12 shrink-0 object-cover rounded-lg border border-slate-200" />
                                        <div v-else class="w-10 h-12 shrink-0 rounded-lg border border-slate-200 bg-slate-50 flex items-center justify-center text-slate-300" title="Belum ada foto">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" /></svg>
                                        </div>
                                        <div class="min-w-0">
                                            <p class="text-sm font-semibold text-slate-900">{{ sub.nama }}</p>
                                            <p class="text-xs text-slate-600 mt-0.5">{{ identitas(sub) }}</p>
                                            <p v-if="sub.jabatan || sub.kesatuan" class="text-xs text-slate-400 mt-0.5 line-clamp-2">{{ sub.jabatan || sub.kesatuan }}</p>
                                            <p v-if="!sub.tanggal_lahir && !sub.skhpp?.tanggal_lahir" class="text-xs font-medium text-amber-700 mt-0.5" title="Pemohon belum bisa melacak lewat ADMINTEL. Lengkapi lewat tombol Edit.">Tanggal lahir belum diisi</p>
                                        </div>
                                    </div>
                                </td>

                                <!-- Pengajuan -->
                                <td class="py-4 px-4 min-w-[170px] max-w-[250px]">
                                    <p class="text-sm font-semibold" :class="sub.nomor_sc ? 'text-slate-900' : 'text-slate-400'">{{ sub.nomor_sc || 'Belum ada nomor SC' }}</p>
                                    <p class="text-xs text-slate-600 mt-0.5">{{ sub.kategori_sc === 'perusahaan' ? 'Perusahaan' : 'Dinas' }} · {{ formatDate(sub.tanggal_sc || sub.created_at) }}</p>
                                    <p v-if="sub.keperluan" class="text-xs text-slate-400 mt-0.5 line-clamp-2" :title="sub.keperluan">{{ sub.keperluan }}</p>
                                    <p class="text-xs text-slate-400 mt-0.5" title="Kode pelacakan">{{ sub.tracking_code }}</p>
                                </td>

                                <!-- Tahap -->
                                <td class="py-4 px-4 min-w-[195px] max-w-[250px]">
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold whitespace-nowrap" :class="statusSc(sub).kelas">
                                        <span class="w-1.5 h-1.5 rounded-full" :class="statusSc(sub).titik"></span>{{ statusSc(sub).teks }}
                                    </span>
                                    <p class="text-xs font-medium text-slate-900 mt-1.5">{{ sub.current_stage }}/10 · {{ sub.stage_title }}</p>
                                    <div class="w-full bg-slate-100 rounded-full h-1.5 mt-1.5 overflow-hidden" aria-hidden="true">
                                        <div class="h-full rounded-full" :class="statusSc(sub).titik" :style="{ width: sub.progress_percentage + '%' }"></div>
                                    </div>
                                    <p v-if="sub.catatan_petugas" class="text-xs text-slate-400 mt-1.5 line-clamp-2" :title="sub.catatan_petugas">{{ sub.catatan_petugas }}</p>
                                </td>

                                <!-- Dokumen & pengambilan -->
                                <td class="py-4 px-4 min-w-[170px] max-w-[200px]">
                                    <p class="text-xs" :class="dokumenSkhpp(sub).ada ? 'text-slate-700' : 'text-slate-400'">{{ dokumenSkhpp(sub).teks }}</p>
                                    <p v-if="sub.nomor_skhpp" class="text-xs text-slate-400 mt-0.5">{{ sub.nomor_skhpp }}</p>
                                    <div class="flex flex-wrap gap-1.5 mt-1.5 empty:hidden">
                                        <a v-if="sub.file_skhpp_url" :href="sub.file_skhpp_url" target="_blank" rel="noopener" :class="aksiBiasa" title="Buka SKHPP bertanda tangan">SKHPP</a>
                                        <button v-if="sub.is_sc_preview_available" type="button" :class="aksiBiasa" :title="`Petinjau SC, berlaku ${sub.sc_preview_remaining_hours} jam lagi`" @click="openPreviewModal(sub)">Petinjau SC ({{ sub.sc_preview_remaining_hours }} jam)</button>
                                    </div>
                                    <p v-if="!sub.is_sc_preview_available && sub.sc_preview_expired_at" class="text-xs text-slate-400 mt-0.5">Petinjau SC sudah berakhir</p>
                                    <span class="mt-1.5 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold whitespace-nowrap" :class="sub.is_taken ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'">
                                        <span class="w-1.5 h-1.5 rounded-full" :class="sub.is_taken ? 'bg-emerald-500' : 'bg-slate-400'"></span>{{ sub.is_taken ? 'Sudah diambil' : 'Belum diambil' }}
                                    </span>
                                    <p v-if="sub.is_taken" class="text-xs text-slate-500 mt-1.5">{{ formatDate(sub.taken_at) }}<template v-if="sub.taken_by">, oleh {{ sub.taken_by }}</template></p>
                                </td>

                                <!-- Aksi -->
                                <td class="py-4 px-5">
                                    <div class="flex flex-wrap items-center justify-end gap-1.5">
                                        <button type="button" :class="aksiUtama" title="Perbarui tahap berkas" @click="openUpdateStageModal(sub)">Perbarui tahap</button>
                                        <button type="button" :class="aksiBiasa" title="Catat pengambilan SC oleh pemohon" @click="openTakenModal(sub)">{{ sub.is_taken ? 'Ubah pengambilan' : 'Catat diambil' }}</button>
                                        <button type="button" :class="ikon" title="Riwayat tahap" :aria-label="`Riwayat tahap ${sub.nama}`" @click="openLogsModal(sub)">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                        </button>
                                        <button type="button" :class="ikon" title="Edit data" :aria-label="`Edit data ${sub.nama}`" @click="openEditModal(sub)">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
                                        </button>
                                        <button v-if="isAdmin" type="button" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-slate-400 hover:bg-rose-50 hover:text-rose-600 cursor-pointer" title="Hapus berkas" :aria-label="`Hapus berkas ${sub.nama}`" @click="deleteSubmission(sub)">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6M4 7h16M10 3h4a1 1 0 011 1v3H9V4a1 1 0 011-1z" /></svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>

                            <tr v-if="!submissions.data?.length">
                                <td colspan="5" class="py-10 text-center text-sm text-slate-500">Belum ada berkas SC yang cocok.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="px-5 py-3 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <p class="text-xs text-slate-500">Menampilkan {{ submissions.from || 0 }}–{{ submissions.to || 0 }} dari {{ submissions.total || 0 }} berkas</p>
                    <div v-if="submissions.last_page > 1" class="flex flex-wrap gap-1">
                        <Link v-for="(link, index) in submissions.links" :key="index" :href="link.url || '#'" v-html="link.label" preserve-scroll
                            :class="['min-w-8 px-2.5 py-1.5 rounded-lg text-xs transition', link.active ? 'bg-blue-600 text-white' : 'text-slate-700 hover:bg-slate-100', !link.url ? 'opacity-40 pointer-events-none' : '']" />
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL DAFTARKAN PENGAJUAN SC BARU -->
        <Teleport to="body">
            <div v-if="isCreateModalOpen" class="fixed inset-0 z-[160] bg-slate-950/70 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 overflow-y-auto animate-in fade-in duration-150">
                <div class="bg-white w-full max-w-xl rounded-3xl shadow-2xl border border-slate-100 overflow-hidden my-auto animate-in zoom-in-95 duration-150">
                    <div class="p-5 sm:p-6 border-b border-slate-100 flex items-center justify-between bg-slate-50/80">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-2xl bg-blue-600 text-white flex items-center justify-center font-black shadow-xs">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"></path>
                                </svg>
                            </div>
                            <div>
                                <span class="text-[10px] font-black uppercase text-blue-600 tracking-wider block">Registrasi Berkas Baru</span>
                                <h3 class="text-base font-extrabold text-slate-900">Pendaftaran Pengajuan SC</h3>
                            </div>
                        </div>
                        <button @click="closeCreateModal" class="w-8 h-8 rounded-xl bg-slate-200/70 hover:bg-slate-200 text-slate-600 flex items-center justify-center font-black transition cursor-pointer">
                            &times;
                        </button>
                    </div>

                    <form @submit.prevent="submitCreate" class="p-5 sm:p-6 space-y-4 text-xs font-semibold">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <!-- Kategori SC (Dinas vs Perusahaan) -->
                            <div class="space-y-1 sm:col-span-2">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Kategori Security Clearance *</label>
                                <div class="grid grid-cols-2 gap-2">
                                    <label 
                                        :class="createForm.kategori_sc === 'dinas' ? 'bg-blue-50 border-blue-500 text-blue-800 ring-2 ring-blue-500/20' : 'bg-slate-50 border-slate-200 text-slate-600 hover:bg-slate-100'"
                                        class="p-2.5 rounded-xl border flex items-center gap-2.5 cursor-pointer transition"
                                    >
                                        <input type="radio" v-model="createForm.kategori_sc" value="dinas" class="text-blue-600 focus:ring-blue-500" />
                                        <div>
                                            <div class="font-extrabold text-xs">SC Dinas (SKHPP-D)</div>
                                            <div class="text-[9px] text-slate-400">Militer TNI AL & ASN / PNS</div>
                                        </div>
                                    </label>
                                    <label 
                                        :class="createForm.kategori_sc === 'perusahaan' ? 'bg-indigo-50 border-indigo-500 text-indigo-800 ring-2 ring-indigo-500/20' : 'bg-slate-50 border-slate-200 text-slate-600 hover:bg-slate-100'"
                                        class="p-2.5 rounded-xl border flex items-center gap-2.5 cursor-pointer transition"
                                    >
                                        <input type="radio" v-model="createForm.kategori_sc" value="perusahaan" class="text-indigo-600 focus:ring-indigo-500" />
                                        <div>
                                            <div class="font-extrabold text-xs">SC Perusahaan (SKHPP-P)</div>
                                            <div class="text-[9px] text-slate-400">Mitra Kerja, Rekanan & Swasta</div>
                                        </div>
                                    </label>
                                </div>
                            </div>

                            <!-- Nama Lengkap -->
                            <div class="space-y-1 sm:col-span-2">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Nama Lengkap Pemohon *</label>
                                <input 
                                    type="text" 
                                    v-model="createForm.nama" 
                                    required 
                                    placeholder="Contoh: Raden Surya Wicaksana"
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                />
                            </div>

                            <!-- Pangkat / Korps -->
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Pangkat & Korps</label>
                                <input 
                                    type="text" 
                                    v-model="createForm.pangkat_korps" 
                                    placeholder="Contoh: Kapten Laut (E), Serka Kom, PNS III/b"
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                />
                            </div>

                            <!-- Tipe Identitas -->
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Jenis Nomor Identitas *</label>
                                <select 
                                    v-model="createForm.identifier_type"
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                >
                                    <option value="nrp">NRP (Militer)</option>
                                    <option value="nip">NIP (PNS/ASN)</option>
                                    <option value="nik">NIK (KTP)</option>
                                    <option value="nim">NIM (Mahasiswa / Siswa Magang)</option>
                                </select>
                            </div>

                            <!-- Nomor Identitas -->
                            <div class="space-y-1 sm:col-span-2">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Nomor NRP / NIP / NIK / NIM (Kunci Pelacakan) *</label>
                                <input 
                                    type="text" 
                                    v-model="createForm.identifier_number" 
                                    required 
                                    placeholder="Masukkan nomor identitas untuk tracking publik..."
                                    class="w-full text-xs font-mono font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                />
                                <span class="text-[10px] text-slate-400 block px-1">*Nomor ini digunakan pemohon untuk mengecek status berkas di portal publik tanpa login.</span>
                            </div>

                            <div class="space-y-1 sm:col-span-2">
                                <label for="sc-lahir" class="text-[10px] font-black uppercase tracking-wider text-slate-500">Tanggal Lahir Pemohon</label>
                                <input id="sc-lahir" type="date" v-model="createForm.tanggal_lahir" class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500" />
                                <span class="text-[10px] text-slate-400 block px-1">*Diperlukan supaya pemohon bisa melacak berkas lewat ADMINTEL.</span>
                            </div>

                            <!-- Kesatuan -->
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Satuan / Kesatuan</label>
                                <input 
                                    type="text" 
                                    v-model="createForm.kesatuan" 
                                    placeholder="Contoh: Denintel Kodaeral V, KRI ..., dsb."
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                />
                            </div>

                            <!-- Jabatan -->
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Jabatan</label>
                                <input 
                                    type="text" 
                                    v-model="createForm.jabatan" 
                                    placeholder="Contoh: Paur Lidik, Ba Intel, dll."
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                />
                            </div>

                            <!-- No. WhatsApp / HP -->
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Nomor WhatsApp / HP</label>
                                <input 
                                    type="text" 
                                    v-model="createForm.phone" 
                                    placeholder="Contoh: 081234567890"
                                    class="w-full text-xs font-mono font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                />
                            </div>

                            <!-- Keperluan -->
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Keperluan Pengajuan SC</label>
                                <input 
                                    type="text" 
                                    v-model="createForm.keperluan" 
                                    placeholder="Contoh: Satgas Luar Negeri, Dikreg Seskoal, UKP, dsb."
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                />
                            </div>

                            <!-- Tahapan Awal -->
                            <div class="space-y-1 sm:col-span-2">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Tahapan Awal Berkas Saat Ini</label>
                                <select 
                                    v-model="createForm.current_stage"
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                >
                                    <option v-for="stg in stages" :key="stg.id" :value="stg.id">
                                        Tahap {{ stg.id }}: {{ stg.title }} ({{ stg.category }})
                                    </option>
                                </select>
                            </div>

                            <!-- Input Nomor SKHPP (Muncul otomatis jika memilih Tahap 5 ke atas) -->
                            <div v-if="Number(createForm.current_stage) >= 5" class="space-y-1 sm:col-span-2 p-3.5 bg-blue-50/70 border border-blue-200 rounded-2xl animate-in fade-in slide-in-from-top-2 duration-200">
                                <label class="text-[10px] font-black uppercase tracking-wider text-blue-900 flex items-center justify-between">
                                    <span>Nomor SKHPP {{ createForm.kategori_sc === 'perusahaan' ? 'Perusahaan (SKHPP-P)' : 'Dinas (SKHPP-D)' }}</span>
                                    <span class="text-[9px] font-mono font-extrabold bg-blue-100 text-blue-700 px-2 py-0.5 rounded-md">Tahap 5: SKHPP Terbit</span>
                                </label>
                                <input 
                                    type="text" 
                                    v-model="createForm.nomor_skhpp" 
                                    :placeholder="createForm.kategori_sc === 'perusahaan' ? 'Contoh: B/SKHPP-P/05/IX/2026/Denintel' : 'Contoh: B/SKHPP-D/18/IX/2026/Denintel'"
                                    class="w-full text-xs font-mono font-bold p-2.5 border border-blue-200 rounded-xl bg-white focus:ring-2 focus:ring-blue-500 text-slate-900"
                                />
                                <span class="text-[10px] text-slate-500 block px-0.5">
                                    *Masukkan nomor resmi SKHPP yang telah disahkan oleh Komandan Detasemen Intelijen.
                                </span>
                            </div>

                            <!-- Input Nomor SC (Muncul otomatis jika memilih Tahap 8 ke atas) -->
                            <div v-if="Number(createForm.current_stage) >= 8" class="space-y-1 sm:col-span-2 p-3.5 bg-indigo-50/70 border border-indigo-200 rounded-2xl animate-in fade-in slide-in-from-top-2 duration-200">
                                <label class="text-[10px] font-black uppercase tracking-wider text-indigo-950 flex items-center justify-between">
                                    <span>Nomor Naskah Security Clearance (SC) Resmi</span>
                                    <span class="text-[9px] font-mono font-extrabold bg-indigo-100 text-indigo-700 px-2 py-0.5 rounded-md">Tahap 8+: Sintel</span>
                                </label>
                                <input 
                                    type="text" 
                                    v-model="createForm.nomor_sc" 
                                    placeholder="Contoh: SC/456/IX/2026/Sintel"
                                    class="w-full text-xs font-mono font-bold p-2.5 border border-indigo-200 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500 text-slate-900"
                                />
                            </div>

                            <!-- Upload Berkas SKHPP TTD Basah (Opsional) -->
                            <div class="space-y-1 sm:col-span-2">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Unggah PDF SKHPP Tanda Tangan Basah (Opsional)</label>
                                <input 
                                    ref="createFileInputRef"
                                    type="file" 
                                    accept="application/pdf"
                                    @change="handleCreateFileSkhpp"
                                    class="w-full text-xs font-medium p-2.5 border border-slate-200 rounded-xl bg-slate-50 file:mr-3 file:py-1 file:px-3 file:rounded-lg file:border-0 file:text-[10px] file:font-black file:bg-blue-600 file:text-white hover:file:bg-blue-700"
                                />
                                <span class="text-[10px] text-slate-400 block px-1">*Format PDF, maksimal 10MB. Digunakan bila berkas SKHPP telah ditandatangani basah manual oleh Komandan.</span>
                            </div>

                            <!-- Catatan Awal Petugas -->
                            <div class="space-y-1 sm:col-span-2">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Catatan Awal Petugas</label>
                                <textarea 
                                    v-model="createForm.catatan_petugas"
                                    rows="2"
                                    placeholder="Keterangan awal penyerahan berkas atau catatan operasional..."
                                    class="w-full text-xs font-medium p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                                ></textarea>
                            </div>
                        </div>

                        <div class="pt-4 flex items-center justify-end gap-3 border-t border-slate-100">
                            <button 
                                type="button" 
                                @click="closeCreateModal" 
                                class="px-5 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-100 font-extrabold text-xs uppercase tracking-wider transition cursor-pointer"
                            >
                                Batal
                            </button>
                            <button 
                                type="submit" 
                                :disabled="isSubmittingCreate"
                                class="px-6 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-extrabold text-xs uppercase tracking-wider shadow-md shadow-blue-600/20 transition cursor-pointer disabled:opacity-50"
                            >
                                {{ isSubmittingCreate ? 'Menyimpan...' : 'Daftarkan Pengajuan' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <!-- MODAL PEMBARUAN TAHAPAN CEPAT (QUICK STAGE UPDATE) -->
        <Teleport to="body">
            <div v-if="isUpdateStageModalOpen && activeSubmissionForStage" class="fixed inset-0 z-[160] bg-slate-950/70 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 overflow-y-auto animate-in fade-in duration-150">
                <div class="bg-white w-full max-w-lg rounded-3xl shadow-2xl border border-slate-100 overflow-hidden my-auto animate-in zoom-in-95 duration-150">
                    <div class="p-5 sm:p-6 border-b border-slate-100 flex items-center justify-between bg-slate-50/80">
                        <div>
                            <span class="text-[10px] font-black uppercase text-blue-600 tracking-wider block">Pembaruan Tahapan Berkas</span>
                            <h3 class="text-base font-extrabold text-slate-900">
                                {{ activeSubmissionForStage.nama }}
                            </h3>
                            <span class="text-[10px] font-mono text-slate-400 block">{{ activeSubmissionForStage.tracking_code }} - {{ activeSubmissionForStage.identifier_number }}</span>
                        </div>
                        <button @click="isUpdateStageModalOpen = false" class="w-8 h-8 rounded-xl bg-slate-200/70 hover:bg-slate-200 text-slate-600 flex items-center justify-center font-black transition cursor-pointer">
                            &times;
                        </button>
                    </div>

                    <form @submit.prevent="submitUpdateStage" class="p-5 sm:p-6 space-y-4 text-xs font-semibold">
                        <!-- Quick Advance Button -->
                        <div v-if="stageForm.stage < 10" class="p-3 bg-blue-50 border border-blue-200/70 rounded-2xl flex items-center justify-between">
                            <div>
                                <span class="text-[10px] font-extrabold text-blue-600 uppercase block">Lompat Cepat:</span>
                                <span class="text-xs font-extrabold text-blue-900">Maju ke Tahap {{ stageForm.stage + 1 }}: {{ stages[stageForm.stage]?.title }}</span>
                            </div>
                            <button 
                                type="button" 
                                @click="advanceToNextStage"
                                class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-extrabold text-[10px] uppercase tracking-wider transition cursor-pointer shadow-xs"
                            >
                                +1 Maju Tahap
                            </button>
                        </div>

                        <!-- Pilih Tahapan Berkas -->
                        <div class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Pilih Tahapan Saat Ini (1-10) *</label>
                            <select 
                                v-model="stageForm.stage"
                                class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                            >
                                <option v-for="stg in stages" :key="stg.id" :value="stg.id">
                                    Tahap {{ stg.id }}: {{ stg.title }} ({{ stg.category }})
                                </option>
                            </select>
                        </div>

                        <!-- Status Berkas -->
                        <div class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Status Operasional Berkas</label>
                            <div class="grid grid-cols-3 gap-2">
                                <label :class="stageForm.status === 'proses' ? 'bg-blue-600 text-white border-blue-600' : 'bg-slate-50 text-slate-700 border-slate-200'" class="p-2 rounded-xl border text-center font-bold text-xs cursor-pointer transition">
                                    <input type="radio" v-model="stageForm.status" value="proses" class="hidden" />
                                    Proses
                                </label>
                                <label :class="stageForm.status === 'selesai' ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-slate-50 text-slate-700 border-slate-200'" class="p-2 rounded-xl border text-center font-bold text-xs cursor-pointer transition">
                                    <input type="radio" v-model="stageForm.status" value="selesai" class="hidden" />
                                    Selesai
                                </label>
                                <label :class="stageForm.status === 'perbaikan' ? 'bg-amber-600 text-white border-amber-600' : 'bg-slate-50 text-slate-700 border-slate-200'" class="p-2 rounded-xl border text-center font-bold text-xs cursor-pointer transition">
                                    <input type="radio" v-model="stageForm.status" value="perbaikan" class="hidden" />
                                    Perbaikan
                                </label>
                            </div>
                        </div>

                        <!-- Input Nomor SKHPP & File PDF Basah jika tahap >= 5 -->
                        <div v-if="stageForm.stage >= 5" class="p-3.5 bg-slate-50 border border-slate-200 rounded-2xl space-y-3">
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-700">Nomor SKHPP (Denintel)</label>
                                <input 
                                    type="text" 
                                    v-model="stageForm.nomor_skhpp" 
                                    placeholder="Contoh: SKHPP/123/IX/2026"
                                    class="w-full text-xs font-bold p-2.5 border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-blue-500"
                                />
                            </div>

                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-700">Unggah / Ganti PDF SKHPP (Tanda Tangan Basah)</label>
                                <input 
                                    type="file" 
                                    accept="application/pdf"
                                    @change="handleStageFileSkhpp"
                                    class="w-full text-xs font-medium p-2 border border-slate-200 rounded-xl bg-white file:mr-3 file:py-1 file:px-3 file:rounded-lg file:border-0 file:text-[10px] file:font-black file:bg-blue-600 file:text-white hover:file:bg-blue-700"
                                />
                                <div v-if="activeSubmissionForStage.file_skhpp_url" class="pt-1 flex items-center justify-between">
                                    <span class="text-[10px] text-slate-500">Berkas SKHPP Basah telah tersimpan:</span>
                                    <a :href="activeSubmissionForStage.file_skhpp_url" target="_blank" class="text-[10px] font-bold text-blue-600 hover:underline flex items-center gap-1">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                        Buka PDF SKHPP
                                    </a>
                                </div>
                            </div>
                        </div>

                        <!-- Input Nomor SC & Upload Softfile Hasil SC Sintel jika tahap >= 8 -->
                        <div v-if="stageForm.stage >= 8" class="p-3.5 bg-indigo-50/70 border border-indigo-200 rounded-2xl space-y-3">
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-indigo-950">Nomor Naskah Security Clearance (SC)</label>
                                <input 
                                    type="text" 
                                    v-model="stageForm.nomor_sc" 
                                    placeholder="Contoh: SC/456/IX/2026/Sintel"
                                    class="w-full text-xs font-bold p-2.5 border border-indigo-200 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>

                            <div class="space-y-1">
                                <div class="flex items-center justify-between">
                                    <label class="text-[10px] font-black uppercase tracking-wider text-indigo-950">Softfile PDF Hasil SC (Petinjau Sintel)</label>
                                    <span class="text-[9px] font-mono text-indigo-600 font-bold bg-indigo-100 px-2 py-0.5 rounded-full">Aktif 2x24 Jam</span>
                                </div>
                                <p class="text-[10px] text-indigo-800 font-medium leading-relaxed">
                                    Softfile ini akan tampil pada portal pelacakan publik dalam mode petinjau terproteksi watermark <strong>(PETINJAU)</strong> tanpa fitur unduh, dan otomatis terhapus dalam kurun waktu 48 jam.
                                </p>
                                <input 
                                    type="file" 
                                    accept="application/pdf"
                                    @change="handleStageFileScPreview"
                                    class="w-full text-xs font-medium p-2 border border-indigo-200 rounded-xl bg-white file:mr-3 file:py-1 file:px-3 file:rounded-lg file:border-0 file:text-[10px] file:font-black file:bg-indigo-600 file:text-white hover:file:bg-indigo-700"
                                />

                                <div v-if="activeSubmissionForStage.is_sc_preview_available" class="pt-1 flex items-center justify-between">
                                    <span class="text-[10px] text-indigo-700 font-bold">Status: Petinjau Aktif</span>
                                    <span class="text-[10px] font-mono font-bold text-amber-600">Sisa: {{ activeSubmissionForStage.sc_preview_remaining_hours }} Jam</span>
                                </div>
                                <div v-else-if="activeSubmissionForStage.sc_preview_expired_at" class="text-[10px] text-rose-600 font-bold">
                                    Petinjau sebelumnya telah kadaluarsa & terhapus otomatis.
                                </div>
                            </div>
                        </div>

                        <!-- Catatan Petugas untuk Tahap Ini -->
                        <div class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Catatan Pembaruan (Terlihat oleh Pemohon)</label>
                            <textarea 
                                v-model="stageForm.notes" 
                                rows="3"
                                placeholder="Tuliskan keterangan detail posisi berkas untuk informasi personel..."
                                class="w-full text-xs font-medium p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-500"
                            ></textarea>
                        </div>

                        <div class="pt-4 flex items-center justify-end gap-3 border-t border-slate-100">
                            <button 
                                type="button" 
                                @click="isUpdateStageModalOpen = false" 
                                class="px-5 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-100 font-extrabold text-xs uppercase tracking-wider transition cursor-pointer"
                            >
                                Batal
                            </button>
                            <button 
                                type="submit" 
                                :disabled="isSubmittingStage"
                                class="px-6 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-extrabold text-xs uppercase tracking-wider shadow-md shadow-blue-600/20 transition cursor-pointer disabled:opacity-50"
                            >
                                {{ isSubmittingStage ? 'Menyimpan...' : 'Simpan Tahapan' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <!-- MODAL PETINJAU HASIL SC (OFFICER VIEWER) -->
        <Teleport to="body">
            <div 
                v-if="isPreviewModalOpen && activeSubmissionForPreview" 
                class="fixed inset-0 z-[200] bg-slate-950/90 backdrop-blur-md flex flex-col p-2 sm:p-6 overflow-hidden animate-in fade-in duration-200"
                @contextmenu.prevent
            >
                <div class="bg-slate-900 border border-slate-800 rounded-3xl flex-1 flex flex-col overflow-hidden shadow-2xl relative">
                    
                    <!-- Header Modal Viewer -->
                    <div class="px-5 py-4 border-b border-slate-800 bg-slate-950/90 flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-2xl bg-indigo-600 text-white flex items-center justify-center font-black">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                </svg>
                            </div>
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="text-[10px] font-black uppercase text-indigo-400 tracking-wider">PETINJAU RESMI KEDINASAN</span>
                                    <span class="px-2 py-0.5 bg-rose-500/20 text-rose-300 border border-rose-500/30 rounded-full text-[9px] font-black uppercase">
                                        PROTEKSI ANTI-DOWNLOAD
                                    </span>
                                </div>
                                <h3 class="text-sm sm:text-base font-extrabold text-white">
                                    Petinjau SC: {{ activeSubmissionForPreview?.nama }} ({{ activeSubmissionForPreview?.tracking_code }})
                                </h3>
                            </div>
                        </div>

                        <div class="flex items-center gap-3">
                            <span class="text-[11px] font-mono font-bold text-amber-400 bg-amber-950/60 border border-amber-800/60 px-3 py-1.5 rounded-xl">
                                Sisa Masa Aktif: {{ activeSubmissionForPreview?.sc_preview_remaining_hours }} Jam
                            </span>
                            <button 
                                @click="closePreviewModal" 
                                class="px-4 py-2 bg-slate-800 hover:bg-slate-700 text-white rounded-xl text-xs font-extrabold uppercase tracking-wider transition cursor-pointer border border-slate-700 flex items-center gap-1.5"
                            >
                                <span>Tutup</span>
                                <span class="text-base leading-none">&times;</span>
                            </button>
                        </div>
                    </div>

                    <!-- PDF Viewer Container With Watermark Overlay -->
                    <div class="flex-1 relative bg-slate-950 overflow-hidden" @contextmenu.prevent>
                        <iframe 
                            v-if="previewPdfUrl"
                            :src="previewPdfUrl"
                            class="w-full h-full border-0 relative z-10"
                            title="Petinjau Berkas SC"
                        ></iframe>

                        <!-- OVERLAY WATERMARK BESAR "(PETINJAU)" -->
                        <div class="absolute inset-0 pointer-events-none select-none z-20 flex flex-col justify-around items-center overflow-hidden p-6">
                            <div class="w-full flex justify-around items-center transform -rotate-25 opacity-30 select-none">
                                <span class="text-4xl sm:text-6xl font-black text-red-500 tracking-widest font-mono">
                                    (PETINJAU)
                                </span>
                                <span class="text-4xl sm:text-6xl font-black text-red-500 tracking-widest font-mono hidden md:inline">
                                    (PETINJAU)
                                </span>
                            </div>

                            <div class="w-full flex justify-around items-center transform -rotate-25 opacity-35 select-none">
                                <span class="text-5xl sm:text-7xl font-black text-red-600 tracking-widest font-mono">
                                    (PETINJAU)
                                </span>
                                <span class="text-5xl sm:text-7xl font-black text-red-600 tracking-widest font-mono hidden md:inline">
                                    (PETINJAU)
                                </span>
                            </div>

                            <div class="w-full flex justify-around items-center transform -rotate-25 opacity-30 select-none">
                                <span class="text-4xl sm:text-6xl font-black text-red-500 tracking-widest font-mono">
                                    (PETINJAU)
                                </span>
                                <span class="text-4xl sm:text-6xl font-black text-red-500 tracking-widest font-mono hidden md:inline">
                                    (PETINJAU)
                                </span>
                            </div>

                            <div class="bg-red-950/80 border border-red-600/60 text-red-300 px-6 py-2 rounded-full text-xs font-black uppercase tracking-widest shadow-2xl backdrop-blur-xs">
                                DOKUMEN PETINJAU RESMI - TIDAK DAPAT DIUNDUH - OTOMATIS TERHAPUS DALAM 2X24 JAM
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </Teleport>

        <!-- MODAL RIWAYAT LINIMASA LOGS -->
        <Teleport to="body">
            <div v-if="isLogsModalOpen && activeSubmissionForLogs" class="fixed inset-0 z-[160] bg-slate-950/70 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 overflow-y-auto animate-in fade-in duration-150">
                <div class="bg-white w-full max-w-lg rounded-3xl shadow-2xl border border-slate-100 overflow-hidden my-auto animate-in zoom-in-95 duration-150">
                    <div class="p-5 sm:p-6 border-b border-slate-100 flex items-center justify-between bg-slate-50/80">
                        <div>
                            <span class="text-[10px] font-black uppercase text-blue-600 tracking-wider block">Riwayat Alur Berkas</span>
                            <h3 class="text-base font-extrabold text-slate-900">
                                {{ activeSubmissionForLogs.nama }}
                            </h3>
                            <span class="text-[10px] font-mono text-slate-400 block">{{ activeSubmissionForLogs.tracking_code }}</span>
                        </div>
                        <button @click="isLogsModalOpen = false" class="w-8 h-8 rounded-xl bg-slate-200/70 hover:bg-slate-200 text-slate-600 flex items-center justify-center font-black transition cursor-pointer">
                            &times;
                        </button>
                    </div>

                    <div class="p-5 sm:p-6 space-y-4 text-xs">
                        <div v-if="activeSubmissionForLogs.logs && activeSubmissionForLogs.logs.length > 0" class="space-y-3 max-h-96 overflow-y-auto pr-1">
                            <div 
                                v-for="(lg, lgIdx) in activeSubmissionForLogs.logs" 
                                :key="lg.id"
                                class="p-3.5 bg-slate-50 border border-slate-200/70 rounded-2xl space-y-1"
                            >
                                <div class="flex items-center justify-between">
                                    <span class="font-extrabold text-blue-700">Tahap {{ lg.stage }}: {{ lg.stage_title }}</span>
                                    <span class="font-mono text-[10px] text-slate-400">{{ formatDateTime(lg.created_at) }}</span>
                                </div>
                                <p class="text-slate-600 font-medium leading-relaxed">{{ lg.notes || '-' }}</p>
                                <div class="text-[10px] text-slate-400 font-bold pt-1 border-t border-slate-200/60">
                                    Petugas: {{ lg.user_name || 'Petugas Kedinasan' }}
                                </div>
                            </div>
                        </div>
                        <div v-else class="text-center py-8 text-slate-400 font-medium italic">
                            Belum ada riwayat pembaruan yang tercatat.
                        </div>

                        <div class="pt-2 text-right">
                            <button 
                                type="button" 
                                @click="isLogsModalOpen = false" 
                                class="px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white rounded-xl font-extrabold text-xs uppercase tracking-wider transition cursor-pointer"
                            >
                                Tutup
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- MODAL EDIT DATA PEMOHON -->
        <Teleport to="body">
            <div v-if="isEditModalOpen" class="fixed inset-0 z-[160] bg-slate-950/70 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 overflow-y-auto animate-in fade-in duration-150">
                <div class="bg-white w-full max-w-lg rounded-3xl shadow-2xl border border-slate-100 overflow-hidden my-auto animate-in zoom-in-95 duration-150">
                    <div class="p-5 sm:p-6 border-b border-slate-100 flex items-center justify-between bg-slate-50/80">
                        <div>
                            <span class="text-[10px] font-black uppercase text-blue-600 tracking-wider block">Koreksi Data Berkas</span>
                            <h3 class="text-base font-extrabold text-slate-900">Edit Data Pemohon</h3>
                        </div>
                        <button @click="isEditModalOpen = false" class="w-8 h-8 rounded-xl bg-slate-200/70 hover:bg-slate-200 text-slate-600 flex items-center justify-center font-black transition cursor-pointer">
                            &times;
                        </button>
                    </div>

                    <form @submit.prevent="submitEdit" class="p-5 sm:p-6 space-y-4 text-xs font-semibold">
                        <!-- Kategori SC (Dinas vs Perusahaan) -->
                        <div class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Kategori Security Clearance *</label>
                            <div class="grid grid-cols-2 gap-2">
                                <label 
                                    :class="editForm.kategori_sc === 'dinas' ? 'bg-blue-50 border-blue-500 text-blue-800 ring-2 ring-blue-500/20' : 'bg-slate-50 border-slate-200 text-slate-600 hover:bg-slate-100'"
                                    class="p-2.5 rounded-xl border flex items-center gap-2 cursor-pointer transition"
                                >
                                    <input type="radio" v-model="editForm.kategori_sc" value="dinas" class="text-blue-600 focus:ring-blue-500" />
                                    <div>
                                        <div class="font-extrabold text-xs">SC Dinas (SKHPP-D)</div>
                                        <div class="text-[9px] text-slate-400">Militer & ASN</div>
                                    </div>
                                </label>
                                <label 
                                    :class="editForm.kategori_sc === 'perusahaan' ? 'bg-indigo-50 border-indigo-500 text-indigo-800 ring-2 ring-indigo-500/20' : 'bg-slate-50 border-slate-200 text-slate-600 hover:bg-slate-100'"
                                    class="p-2.5 rounded-xl border flex items-center gap-2 cursor-pointer transition"
                                >
                                    <input type="radio" v-model="editForm.kategori_sc" value="perusahaan" class="text-indigo-600 focus:ring-indigo-500" />
                                    <div>
                                        <div class="font-extrabold text-xs">SC Perusahaan (SKHPP-P)</div>
                                        <div class="text-[9px] text-slate-400">Mitra & Swasta</div>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <div class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Nama Lengkap *</label>
                            <input 
                                type="text" 
                                v-model="editForm.nama" 
                                required
                                class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white"
                            />
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Pangkat & Korps</label>
                                <input 
                                    type="text" 
                                    v-model="editForm.pangkat_korps" 
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white"
                                />
                            </div>

                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Jenis Identitas *</label>
                                <select 
                                    v-model="editForm.identifier_type"
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white"
                                >
                                    <option value="nrp">NRP (Militer)</option>
                                    <option value="nip">NIP (PNS/ASN)</option>
                                    <option value="nik">NIK (KTP)</option>
                                    <option value="nim">NIM (Mahasiswa / Siswa Magang)</option>
                                </select>
                            </div>

                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Nomor Identitas *</label>
                                <input 
                                    type="text" 
                                    v-model="editForm.identifier_number" 
                                    required
                                    class="w-full text-xs font-mono font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white"
                                />
                            </div>
                            <div class="space-y-1">
                                <label for="sc-lahir-edit" class="text-[10px] font-black uppercase tracking-wider text-slate-500">Tanggal Lahir</label>
                                <input id="sc-lahir-edit" type="date" v-model="editForm.tanggal_lahir" class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white" />
                            </div>
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Satuan / Kesatuan</label>
                                <input 
                                    type="text" 
                                    v-model="editForm.kesatuan" 
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white"
                                />
                            </div>

                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">No. WhatsApp / HP</label>
                                <input 
                                    type="text" 
                                    v-model="editForm.phone" 
                                    class="w-full text-xs font-mono font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white"
                                />
                            </div>
                        </div>

                        <div class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Keperluan SC</label>
                            <input 
                                type="text" 
                                v-model="editForm.keperluan" 
                                class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white"
                            />
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Nomor SKHPP</label>
                                <input 
                                    type="text" 
                                    v-model="editForm.nomor_skhpp" 
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white"
                                />
                            </div>

                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Nomor SC Resmi</label>
                                <input 
                                    type="text" 
                                    v-model="editForm.nomor_sc" 
                                    class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white"
                                />
                            </div>
                        </div>

                        <div class="pt-4 flex items-center justify-end gap-3 border-t border-slate-100">
                            <button 
                                type="button" 
                                @click="isEditModalOpen = false" 
                                class="px-5 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-100 font-extrabold text-xs uppercase tracking-wider transition cursor-pointer"
                            >
                                Batal
                            </button>
                            <button 
                                type="submit" 
                                :disabled="isSubmittingEdit"
                                class="px-6 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-extrabold text-xs uppercase tracking-wider shadow-md shadow-blue-600/20 transition cursor-pointer disabled:opacity-50"
                            >
                                {{ isSubmittingEdit ? 'Menyimpan...' : 'Simpan Perubahan' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <!-- MODAL PENCATATAN PENGAMBILAN SC -->
        <Teleport to="body">
            <div v-if="isTakenModalOpen && activeSubmissionForTaken" class="fixed inset-0 z-[160] bg-slate-950/70 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 overflow-y-auto animate-in fade-in duration-150">
                <div class="bg-white w-full max-w-lg rounded-3xl shadow-2xl border border-slate-100 overflow-hidden my-auto animate-in zoom-in-95 duration-150">
                    <div class="p-5 sm:p-6 border-b border-slate-100 flex items-center justify-between bg-slate-50/80">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-2xl bg-teal-600 text-white flex items-center justify-center font-black shadow-xs">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <div>
                                <span class="text-[10px] font-black uppercase text-teal-600 tracking-wider block">Agenda Pengambilan Berkas</span>
                                <h3 class="text-base font-extrabold text-slate-900">
                                    {{ activeSubmissionForTaken.nama }}
                                </h3>
                                <span class="text-[10px] font-mono text-slate-400 block">{{ activeSubmissionForTaken.tracking_code }} - {{ activeSubmissionForTaken.identifier_number }}</span>
                            </div>
                        </div>
                        <button @click="isTakenModalOpen = false" class="w-8 h-8 rounded-xl bg-slate-200/70 hover:bg-slate-200 text-slate-600 flex items-center justify-center font-black transition cursor-pointer">
                            &times;
                        </button>
                    </div>

                    <form @submit.prevent="submitToggleTaken" class="p-5 sm:p-6 space-y-4 text-xs font-semibold">
                        <!-- Pilihan Status Pengambilan: Sudah Diambil / Belum Diambil -->
                        <div class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Status Pengambilan Berkas *</label>
                            <div class="grid grid-cols-2 gap-3">
                                <label 
                                    :class="takenForm.is_taken ? 'bg-teal-600 text-white border-teal-600 shadow-sm' : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'"
                                    class="p-3 rounded-2xl border text-center font-black text-xs cursor-pointer transition flex items-center justify-center gap-2"
                                >
                                    <input type="radio" :value="1" v-model.number="takenForm.is_taken" class="hidden" />
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                    <span>Sudah Diambil</span>
                                </label>
                                <label 
                                    :class="!takenForm.is_taken ? 'bg-rose-600 text-white border-rose-600 shadow-sm' : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'"
                                    class="p-3 rounded-2xl border text-center font-black text-xs cursor-pointer transition flex items-center justify-center gap-2"
                                >
                                    <input type="radio" :value="0" v-model.number="takenForm.is_taken" class="hidden" />
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                    <span>Belum Diambil</span>
                                </label>
                            </div>
                        </div>

                        <!-- Data Nomor SC & Tanggal SC -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3.5 bg-slate-50 border border-slate-200 rounded-2xl">
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-700">Nomor Naskah SC</label>
                                <input 
                                    type="text" 
                                    v-model="takenForm.nomor_sc" 
                                    placeholder="Contoh: SC/123/IX/2026/Sintel"
                                    class="w-full text-xs font-bold p-2.5 border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-teal-500"
                                />
                            </div>

                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-700">Tanggal Terbit SC</label>
                                <input 
                                    type="date" 
                                    v-model="takenForm.tanggal_sc" 
                                    class="w-full text-xs font-bold p-2.5 border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-teal-500"
                                />
                            </div>
                        </div>

                        <!-- Form Detail Pengambilan (Hanya tampil jika Sudah Diambil) -->
                        <div v-if="takenForm.is_taken" class="space-y-3 p-3.5 bg-teal-50/60 border border-teal-200 rounded-2xl">
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-teal-950">Tanggal & Waktu Diambil *</label>
                                <input 
                                    type="datetime-local" 
                                    v-model="takenForm.taken_at" 
                                    required
                                    class="w-full text-xs font-mono font-bold p-2.5 border border-teal-200 rounded-xl bg-white focus:ring-2 focus:ring-teal-500"
                                />
                            </div>

                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-teal-950">Nama Pengambil Berkas *</label>
                                <input 
                                    type="text" 
                                    v-model="takenForm.taken_by" 
                                    required
                                    placeholder="Nama pemohon atau personel yang mewakili..."
                                    class="w-full text-xs font-bold p-2.5 border border-teal-200 rounded-xl bg-white focus:ring-2 focus:ring-teal-500"
                                />
                                <span class="text-[10px] text-teal-700/80 block">Default: Nama pemohon. Dapat disesuaikan bila diwakilkan rekan satuan.</span>
                            </div>
                        </div>

                        <!-- Catatan Tambahan -->
                        <div class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Keterangan / Catatan Tambahan</label>
                            <textarea 
                                v-model="takenForm.catatan" 
                                rows="2"
                                placeholder="Keterangan dinas penyerahan berkas fisik..."
                                class="w-full text-xs font-medium p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-teal-500"
                            ></textarea>
                        </div>

                        <div class="pt-4 flex items-center justify-end gap-3 border-t border-slate-100">
                            <button 
                                type="button" 
                                @click="isTakenModalOpen = false" 
                                class="px-5 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-100 font-extrabold text-xs uppercase tracking-wider transition cursor-pointer"
                            >
                                Batal
                            </button>
                            <button 
                                type="submit" 
                                :disabled="isSubmittingTaken"
                                class="px-6 py-2.5 bg-teal-600 hover:bg-teal-700 text-white rounded-xl font-extrabold text-xs uppercase tracking-wider shadow-md shadow-teal-600/20 transition cursor-pointer disabled:opacity-50 flex items-center gap-2"
                            >
                                <span>{{ isSubmittingTaken ? 'Menyimpan...' : 'Simpan Status Pengambilan' }}</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <!-- MODAL: Kirim Notifikasi ke Staf Intel -->
        <Teleport to="body">
            <div 
                v-if="isNotifyModalOpen" 
                class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4"
                @click.self="isNotifyModalOpen = false"
            >
                <div class="bg-white rounded-3xl max-w-2xl w-full shadow-2xl border border-slate-100 overflow-hidden my-8 animate-in fade-in zoom-in duration-200">
                    <!-- Header Modal -->
                    <div class="p-5 sm:p-6 bg-gradient-to-r from-indigo-700 to-indigo-900 text-white flex items-center justify-between">
                        <div class="space-y-1">
                            <div class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-indigo-500/30 text-indigo-100 text-[10px] font-black uppercase tracking-wider">
                                <span>WhatsApp Gateway Dinas</span>
                            </div>
                            <h3 class="text-lg font-black tracking-tight">Kirim Notifikasi ke Staf Intel</h3>
                            <p class="text-xs text-indigo-100/90 font-medium">Kirimkan rekapitulasi pengajuan berkas SC yang perlu ditindaklanjuti ke WhatsApp Staf Intel.</p>
                        </div>
                        <button 
                            @click="isNotifyModalOpen = false" 
                            class="p-2 text-indigo-200 hover:text-white hover:bg-white/10 rounded-xl transition cursor-pointer"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>

                    <!-- Form Isi -->
                    <form @submit.prevent="submitSendNotification" class="p-5 sm:p-6 space-y-4 max-h-[80vh] overflow-y-auto">
                        <!-- Mode Penerima: Dari Daftar Personel vs Input Manual -->
                        <div class="space-y-1.5">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Pilihan Tujuan Penerima</label>
                            <div class="grid grid-cols-2 gap-2">
                                <button 
                                    type="button"
                                    @click="notifyRecipientType = 'user'"
                                    :class="notifyRecipientType === 'user' ? 'bg-indigo-600 text-white shadow-sm' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'"
                                    class="py-2 px-3 rounded-xl font-bold text-xs uppercase tracking-wider transition text-center cursor-pointer"
                                >
                                    Pilih dari Daftar Personel
                                </button>
                                <button 
                                    type="button"
                                    @click="notifyRecipientType = 'custom'"
                                    :class="notifyRecipientType === 'custom' ? 'bg-indigo-600 text-white shadow-sm' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'"
                                    class="py-2 px-3 rounded-xl font-bold text-xs uppercase tracking-wider transition text-center cursor-pointer"
                                >
                                    Input Manual / Nomor Lain
                                </button>
                            </div>
                        </div>

                        <!-- Dropdown Pilih Personel jika mode 'user' -->
                        <div v-if="notifyRecipientType === 'user'" class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-700">Pilih Personel Staf Intel *</label>
                            <select 
                                v-model="selectedSintelUserId"
                                @change="onSelectUser"
                                class="w-full text-xs font-bold p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-indigo-500"
                            >
                                <option value="" disabled>-- Pilih Personel Tujuan --</option>
                                <optgroup label="Staf Intelijen (Sintel)">
                                    <option v-for="user in sintelUsersList" :key="'sintel-' + user.id" :value="user.id">
                                        {{ user.pangkat ? user.pangkat + ' ' : '' }}{{ user.name }} {{ user.nrp ? '(NRP ' + user.nrp + ')' : '' }} {{ user.phone ? ' - ' + user.phone : ' [Belum ada No. HP]' }}
                                    </option>
                                </optgroup>
                                <optgroup v-if="otherUsersList.length > 0" label="Personel Lainnya">
                                    <option v-for="user in otherUsersList" :key="'other-' + user.id" :value="user.id">
                                        {{ user.pangkat ? user.pangkat + ' ' : '' }}{{ user.name }} {{ user.nrp ? '(NRP ' + user.nrp + ')' : '' }} - {{ user.phone }}
                                    </option>
                                </optgroup>
                            </select>
                        </div>

                        <!-- Form Detail Penerima (Auto-filled atau Manual) -->
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 p-3.5 bg-slate-50 border border-slate-200 rounded-2xl">
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-600">Pangkat Penerima</label>
                                <input 
                                    type="text" 
                                    v-model="notifyCustomPangkat" 
                                    placeholder="Contoh: Peltu Saa / Kapten"
                                    class="w-full text-xs font-medium p-2.5 border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-600">Nama Penerima *</label>
                                <input 
                                    type="text" 
                                    v-model="notifyCustomNama" 
                                    required
                                    placeholder="Nama personel..."
                                    class="w-full text-xs font-bold p-2.5 border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                            <div class="space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-600">NRP Penerima</label>
                                <input 
                                    type="text" 
                                    v-model="notifyCustomNrp" 
                                    placeholder="Contoh: 82068"
                                    class="w-full text-xs font-mono font-medium p-2.5 border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                            <div class="sm:col-span-3 space-y-1">
                                <label class="text-[10px] font-black uppercase tracking-wider text-slate-700 flex items-center justify-between">
                                    <span>Nomor WhatsApp Penerima *</span>
                                    <span v-if="!notifyCustomPhone" class="text-rose-600 font-bold">Wajib diisi</span>
                                </label>
                                <input 
                                    type="text" 
                                    v-model="notifyCustomPhone" 
                                    required
                                    placeholder="Contoh: 08123456789 atau 628123456789"
                                    class="w-full text-xs font-mono font-bold p-2.5 border rounded-xl bg-white focus:ring-2 focus:ring-indigo-500"
                                    :class="!notifyCustomPhone ? 'border-amber-300 ring-2 ring-amber-200' : 'border-slate-200'"
                                />
                            </div>
                        </div>

                        <!-- Pilihan Cakupan Berkas yang Perlu Diupdate -->
                        <div class="space-y-1.5">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Cakupan Berkas yang Perlu Di-update</label>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                <label 
                                    :class="notifyScope === 'stage_6_9' ? 'border-indigo-600 bg-indigo-50/70 text-indigo-950 font-bold' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'"
                                    class="p-3 rounded-2xl border cursor-pointer transition flex items-start gap-2.5"
                                >
                                    <input type="radio" value="stage_6_9" v-model="notifyScope" class="mt-0.5 text-indigo-600 focus:ring-indigo-500" />
                                    <div class="text-xs">
                                        <div class="font-black text-slate-900">Tahap 6 s/d 9 (Di Staf Intel)</div>
                                        <div class="text-[10px] text-slate-500">Berkas yang saat ini aktif diproses Staf Intel.</div>
                                    </div>
                                </label>
                                <label 
                                    :class="notifyScope === 'stage_5_9' ? 'border-indigo-600 bg-indigo-50/70 text-indigo-950 font-bold' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'"
                                    class="p-3 rounded-2xl border cursor-pointer transition flex items-start gap-2.5"
                                >
                                    <input type="radio" value="stage_5_9" v-model="notifyScope" class="mt-0.5 text-indigo-600 focus:ring-indigo-500" />
                                    <div class="text-xs">
                                        <div class="font-black text-slate-900">Tahap 5 s/d 9 (Termasuk SKHPP Terbit)</div>
                                        <div class="text-[10px] text-slate-500">Termasuk berkas SKHPP terbit yang siap beralih ke Sintel.</div>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <!-- Ringkasan Jumlah Pengajuan yang Harus Di-update -->
                        <div class="space-y-1.5">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Jumlah Pengajuan yang Harus Di-update</label>
                            <div class="grid grid-cols-3 gap-2">
                                <div class="p-3 rounded-2xl bg-blue-50 border border-blue-200 text-center">
                                    <span class="text-[9px] font-black uppercase tracking-wider text-blue-800 block">Berkas Dinas</span>
                                    <span class="text-xl font-black text-blue-900 block mt-0.5">{{ currentNotifyStats.dinas }}</span>
                                    <span class="text-[9px] text-blue-600 font-medium">Pengajuan</span>
                                </div>
                                <div class="p-3 rounded-2xl bg-emerald-50 border border-emerald-200 text-center">
                                    <span class="text-[9px] font-black uppercase tracking-wider text-emerald-800 block">Berkas Perusahaan</span>
                                    <span class="text-xl font-black text-emerald-900 block mt-0.5">{{ currentNotifyStats.perusahaan }}</span>
                                    <span class="text-[9px] text-emerald-600 font-medium">Pengajuan</span>
                                </div>
                                <div class="p-3 rounded-2xl bg-slate-900 border border-slate-800 text-center text-white">
                                    <span class="text-[9px] font-black uppercase tracking-wider text-slate-400 block">Total Berkas</span>
                                    <span class="text-xl font-black text-amber-400 block mt-0.5">{{ currentNotifyStats.total }}</span>
                                    <span class="text-[9px] text-slate-400 font-medium">Menunggu Tindak Lanjut</span>
                                </div>
                            </div>
                        </div>

                        <!-- Catatan Tambahan (Opsional) -->
                        <div class="space-y-1">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500">Catatan Tambahan (Opsional)</label>
                            <textarea 
                                v-model="notifyCatatanTambahan" 
                                rows="2"
                                placeholder="Tambahkan pesan instruksi atau keterangan dinas..."
                                class="w-full text-xs font-medium p-3 border border-slate-200 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-indigo-500"
                            ></textarea>
                        </div>

                        <!-- Pratinjau Pesan WhatsApp -->
                        <div class="space-y-1.5">
                            <label class="text-[10px] font-black uppercase tracking-wider text-slate-500 flex items-center justify-between">
                                <span>Pratinjau Pesan WhatsApp</span>
                                <span class="text-indigo-600 font-bold">Otomatis Terformat</span>
                            </label>
                            <div class="p-3.5 bg-slate-900 text-emerald-400 font-mono text-[11px] leading-relaxed rounded-2xl border border-slate-800 whitespace-pre-line shadow-inner max-h-48 overflow-y-auto">
                                {{ generatedPreviewMessage }}
                            </div>
                        </div>

                        <!-- Tombol Aksi -->
                        <div class="pt-4 flex items-center justify-end gap-3 border-t border-slate-100">
                            <button 
                                type="button" 
                                @click="isNotifyModalOpen = false" 
                                class="px-5 py-2.5 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-100 font-extrabold text-xs uppercase tracking-wider transition cursor-pointer"
                            >
                                Batal
                            </button>
                            <button 
                                type="submit" 
                                :disabled="isSubmittingNotification || !notifyCustomPhone"
                                class="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl font-extrabold text-xs uppercase tracking-wider shadow-md shadow-indigo-600/20 transition cursor-pointer disabled:opacity-50 flex items-center gap-2"
                            >
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8" />
                                </svg>
                                <span>{{ isSubmittingNotification ? 'Mengirim Notifikasi...' : 'Kirim Notifikasi WhatsApp' }}</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>
    </AuthenticatedLayout>
</template>

<style>
@media print {
  /* DOKUMEN 100% BLANK KOSONG SAAT PRINT */
  html, body {
    background: #ffffff !important;
    color: transparent !important;
    height: 100% !important;
    width: 100% !important;
    overflow: hidden !important;
  }
  
  body * {
    display: none !important;
    visibility: hidden !important;
    opacity: 0 !important;
  }
}
</style>
