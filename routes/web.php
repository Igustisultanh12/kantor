<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use App\Http\Controllers\LetterController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\LetterLogController;
use App\Http\Controllers\VisitorLogController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\Auth\ResetPasswordController; 
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\SignatureRequestController;
use App\Http\Controllers\SoldierViolationController;
use App\Http\Controllers\CommunityActivityController;
use App\Http\Controllers\StampController;
use App\Http\Controllers\BackupController; 
use App\Http\Controllers\BackupShareController;
use App\Http\Controllers\PcAccessController;
use App\Http\Controllers\CashController;
use App\Http\Controllers\KoperasiController;
use App\Http\Controllers\PersonnelController;
use App\Http\Controllers\PESSAdminController; // SULTAN CONFIG: Pangkalan Pemisah Logika Otoritas Kerja Admin PESS
use App\Http\Controllers\API\PESSReceiverController; // SULTAN CONFIG: Controller Penerima File Lintas VPS
use App\Http\Controllers\CommanderAccountController; // SINDEN CORRECTION: Kalibrasi typo dari Controkkers ke Controllers
use App\Http\Controllers\IbuBetiAccountController;
use App\Http\Controllers\MitraPaymentController;
use App\Http\Controllers\TechnicalUnitCashController;
use App\Http\Controllers\SkhppController;
use App\Http\Controllers\DocVerificationController;
use App\Http\Controllers\SpJagaController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\PublicTrackingController;
use App\Http\Controllers\ScSubmissionController;
use App\Http\Controllers\SystemCheckController;
use App\Http\Controllers\PrintServiceController;
use App\Http\Controllers\Chat\LiveChatController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\OpenMeetingController;
use App\Models\User;
use App\Models\LetterLog;
use App\Models\Letter;
use App\Models\VisitorLog;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\Attendance;
use Illuminate\Support\Facades\Http;

// --- HALAMAN DEPAN (DIRECT LOGIN SINDEN) ---
Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }
    return redirect()->route('login');
});

// Cek sesi peramban (dipanggil realtime saat ada perubahan perangkat). Sengaja di luar 'auth':
// sesi yang sudah dikeluarkan tetap mendapat jawaban beserta alasannya.
Route::get('/session/check', function (\Illuminate\Http\Request $request) {
    if (auth()->check()) {
        return response()->json(['authenticated' => true]);
    }
    $sid = $request->hasSession() ? $request->session()->getId() : null;
    return response()->json([
        'authenticated' => false,
        'reason' => \App\Support\Realtime::wasRevoked('web', $sid) ? 'device_revoked' : 'expired',
    ]);
})->middleware('throttle:30,1')->name('session.check');

// --- FITUR AKTIVASI & RESET CUSTOM (AKSES PUBLIK) ---
Route::get('/aktivasi', function () {
    return Inertia::render('Auth/Aktivasi'); 
})->name('aktivasi');
// Throttle: cegah tebakan token aktivasi/reset (audit R02).
Route::post('/aktivasi', [UserController::class, 'activate'])->middleware('throttle:5,1')->name('aktivasi.proses');

Route::get('forgot-password-custom', [ResetPasswordController::class, 'showResetForm'])->name('password.request.custom');
Route::post('reset-password-custom', [ResetPasswordController::class, 'store'])->middleware('throttle:5,1')->name('password.update.custom');

// --- INTEGRASI GOOGLE OAUTH: LOGIN & TAUTKAN AKUN ---
Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirectToGoogle'])->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'handleGoogleCallback'])->name('auth.google.callback');

// --- FITUR TRACKING PENGAJUAN SC (AKSES PUBLIK TANPA LOGIN) ---
Route::get('/tracking-sc', [PublicTrackingController::class, 'index'])->middleware('pemohon.lama:beranda')->name('tracking-sc.index');
Route::post('/tracking-sc/token', [PublicTrackingController::class, 'generatePreviewToken'])->middleware('pemohon.lama')->name('tracking-sc.token');
Route::get('/tracking-sc/stream/{token}', [PublicTrackingController::class, 'streamSecurePdf'])->middleware('pemohon.lama')->name('tracking-sc.stream');
Route::get('/tracking-sc/{tracking_code}/preview-pdf', [PublicTrackingController::class, 'previewPdf'])->middleware('pemohon.lama')->name('tracking-sc.preview-pdf');

// --- FITUR ABSENSI RAPAT TERBUKA (AKSES PUBLIK TANPA LOGIN) ---
Route::get('/absen/{uuid}', [OpenMeetingController::class, 'publicForm'])->name('absen.public');
Route::post('/absen/{uuid}', [OpenMeetingController::class, 'publicSubmit'])->name('absen.submit');

// --- AKSES DASHBOARD UTAMA ---
Route::get('/dashboard', function () {
    $user = auth()->user();
    if ($user && $user->role !== 'admin') {
        $r = strtolower(preg_replace('/[\s_-]+/', '', $user->role ?? ''));
        $j = strtolower($user->jabatan ?? '');
        if ($r === 'anggotasintel' || str_contains($j, 'anggota sintel')) {
            return redirect()->route('sc-submissions.index');
        }
    }

    $recentVisitors = VisitorLog::latest()->take(5)->get()->map(function($log) {
        $log->type = 'LOGIN'; 
        return $log;
    });
    $recentAudits = AuditLog::latest()->take(5)->get()->map(function($log) {
        $log->type = 'ADMIN_ACTION'; 
        $log->user_name = $log->admin_name; 
        $log->nrp = 'ADMIN'; 
        return $log;
    });
    $combinedActivities = $user->role === 'admin' ? $recentVisitors->concat($recentAudits)->sortByDesc('created_at')->take(5)->values() : null;

    $today = now()->toDateString();
    $todayAttendance = Attendance::where('user_id', $user->id)
        ->where('attendance_date', $today)
        ->first();

    $todayAttendancesCount = Attendance::where('attendance_date', $today)->count();
    $recentAttendances = in_array(strtolower($user->role), ['admin', 'komandan', 'pasops'])
        ? Attendance::with('user')->where('attendance_date', $today)->latest()->take(10)->get()
        : null;

    return Inertia::render('Dashboard', [
        'stats' => [
            'total_logs' => LetterLog::count(), 
            'total_archives' => Letter::count(), 
            'active_personnel' => User::where('is_active', true)->count(), 
            'today_attendances' => $todayAttendancesCount,
        ],
        'recent_logs' => LetterLog::latest()->take(5)->get(),
        'combined_activities' => $combinedActivities,
        'pending_users' => $user->role === 'admin' ? User::where('is_active', false)->latest()->take(5)->get() : null,
        'today_attendance' => $todayAttendance,
        'recent_attendances' => $recentAttendances,
    ]);
})->middleware(['auth', 'verified'])->name('dashboard');

// =========================================================================
// MODUL BACKUP & RADAR IP (OPERASI KHUSUS KANTOR)
// =========================================================================
Route::middleware(['auth', 'office.only'])->group(function () {
    // Jalur Utama Backup
    Route::get('/pc-backup', [BackupController::class, 'index'])->name('backup.index');
    
    // --- JALUR OTORITAS AKSES (PENTING) ---
    // Sesuai pangkalan kantor.sql, rute ini dikunci ketat radar IP kantor
    Route::post('/pc-backup/request', [BackupController::class, 'requestAccess'])->name('backup.request-access');
    Route::post('/pc-backup/verify', [BackupController::class, 'verifyAccess'])->name('backup.verify'); 
    Route::post('/pc-backup/approve/{id}', [BackupController::class, 'approveAccess'])->name('admin.backup.approve');

    // Jalur Manajemen File
    Route::get('/pc-backup/explore/{id}', [BackupController::class, 'explore'])->name('backup.explore');
    Route::post('/pc-backup/store', [BackupController::class, 'store'])->name('backup.store');
    Route::post('/pc-backup/upload-chunk', [BackupController::class, 'uploadChunk'])->name('backup.upload-chunk');
    Route::post('/pc-backup/cancel-upload', [BackupController::class, 'cancelUploadChunk'])->name('backup.cancel-upload');
    Route::get('/pc-backup/download/{id}', [BackupController::class, 'download'])->name('backup.download');
    Route::delete('/pc-backup/destroy/{id}', [BackupController::class, 'destroyBackup'])->name('backup.destroy');

    // --- JALUR RADAR IP ADMIN ---
    // Berfungsi mengunci whitelist IP pangkalan agar server VPS aman dari luar
    Route::delete('/admin/pc-backup/revoke/{id}', [BackupController::class, 'revokePc'])->name('admin.backup.revoke');
    Route::post('/admin/backup/network', [BackupController::class, 'storeNetwork'])->name('admin.backup.network.store');
    Route::delete('/admin/backup/network/{id}', [BackupController::class, 'destroyNetwork'])->name('admin.backup.network.destroy');
    
    //--membuat folder
    Route::post('/pc-backup/create-folder', [BackupController::class, 'createFolder'])->name('backup.create-folder');
    
    // --- FITUR EKSTRAKSI CERDAS & RENAME (KALIBRASI 20GB) ---
    Route::post('/pc-backup/extract/{id}', [BackupController::class, 'extract'])->name('backup.extract');
    Route::post('/pc-backup/rename/{id}', [BackupController::class, 'rename'])->name('backup.rename');
    Route::delete('/backup/{id}', [BackupController::class, 'destroyBackup'])->name('backup.destroy-backup');

    // PENAMBAHAN RADAR PROGRESS & CANCEL (KHUSUS EXTRAK BESAR SURAT MAKO)
    Route::post('/pc-backup/start-extract/{id}', [BackupController::class, 'startExtract'])->name('backup.start-extract');
    Route::get('/pc-backup/extract-progress', [BackupController::class, 'getExtractProgress'])->name('backup.extract-progress');
    Route::get('/pc-backup/view-office/{id}', [BackupController::class, 'viewOffice'])->name('backup.view-office');

    // --- FITUR EDITOR & PEMBUATAN EXCEL / SPREADSHEET (BACKUP) ---
    Route::post('/pc-backup/save-excel/{id}', [BackupController::class, 'saveExcel'])->name('backup.save-excel');
    Route::post('/pc-backup/create-excel', [BackupController::class, 'createExcel'])->name('backup.create-excel');

    // --- FITUR ADMIN: BUAT PC KUOTA MANDIRI & SESUAIKAN KUOTA ---
    Route::post('/admin/pc-backup/create-pc', [BackupController::class, 'createPc'])->name('admin.backup.create-pc');
    Route::post('/admin/pc-backup/update-quota/{id}', [BackupController::class, 'updateQuota'])->name('admin.backup.update-quota');

    // --- FITUR BAGIKAN FOLDER (GOOGLE DRIVE STYLE DENGAN PIN) ---
    Route::post('/pc-backup/share/save', [BackupShareController::class, 'saveShare'])->name('backup.share.save');
    Route::delete('/pc-backup/share/{id}', [BackupShareController::class, 'revokeShare'])->name('backup.share.revoke');
    Route::delete('/pc-backup/share/{id}/guest', [BackupShareController::class, 'revokeGuestLink'])->name('backup.share.revoke-guest');
    Route::get('/pc-backup/share/access-logs', [BackupShareController::class, 'getAccessLogs'])->name('admin.backup.share-access-logs');
    Route::post('/pc-backup/share/access-logs/{log}/revoke', [BackupShareController::class, 'revokeAccess'])->whereNumber('log')->middleware('throttle:30,1')->name('admin.backup.share-access-revoke');
    Route::post('/pc-backup/share/access-logs/{log}/restore', [BackupShareController::class, 'restoreAccess'])->whereNumber('log')->name('admin.backup.share-access-restore');

    // --- FITUR PREVIEW & KONVERSI SONY RAW (.ARW) KE JPG HD ---
    Route::get('/pc-backup/preview-arw/{id}', [BackupController::class, 'previewArw'])->name('backup.preview-arw');
    Route::post('/pc-backup/convert-arw/{id}', [BackupController::class, 'convertArw'])->name('backup.convert-arw');
    Route::get('/pc-backup/download-arw-jpg/{id}', [BackupController::class, 'downloadArwJpg'])->name('backup.download-arw-jpg');

    // --- MINTA AKSES KE PENYIMPANAN REKAN (VERIFIKASI WA -> PERSETUJUAN PEMILIK) ---
    Route::post('/pc-backup/{pc}/access', [PcAccessController::class, 'store'])->whereNumber('pc')->middleware('throttle:10,1')->name('backup.access.request');
    Route::post('/pc-backup/access/{accessRequest}/resend', [PcAccessController::class, 'resend'])->whereNumber('accessRequest')->middleware('throttle:6,1')->name('backup.access.resend');
    Route::post('/pc-backup/access/{accessRequest}/verify', [PcAccessController::class, 'verify'])->whereNumber('accessRequest')->middleware('throttle:10,1')->name('backup.access.verify');
    Route::post('/pc-backup/access/{accessRequest}/approve', [PcAccessController::class, 'approve'])->whereNumber('accessRequest')->name('backup.access.approve');
    Route::post('/pc-backup/access/{accessRequest}/reject', [PcAccessController::class, 'reject'])->whereNumber('accessRequest')->name('backup.access.reject');
    Route::delete('/pc-backup/access/{accessRequest}', [PcAccessController::class, 'destroy'])->whereNumber('accessRequest')->name('backup.access.destroy');

    // --- FITUR MULTI-SELEKSI & BULK ACTIONS (MOVE, COPY, DELETE, ZIP) ---
    Route::post('/pc-backup/bulk-move', [BackupController::class, 'bulkMove'])->name('backup.bulk-move');
    Route::post('/pc-backup/bulk-copy', [BackupController::class, 'bulkCopy'])->name('backup.bulk-copy');
    Route::post('/pc-backup/bulk-delete', [BackupController::class, 'bulkDelete'])->name('backup.bulk-delete');
    Route::post('/pc-backup/bulk-download-zip', [BackupController::class, 'bulkDownloadZip'])->name('backup.bulk-download-zip');
});

// =========================================================================
// FITUR AKSES TAUTAN BERBAGI FOLDER BACKUP (DUAL MODE: PERSONEL & TAMU)
// =========================================================================
// 1. Jalur Tautan Personel Internal (Wajib Login Akun)
Route::get('/shared-folder/{token}', [BackupShareController::class, 'show'])->name('backup.shared.view');

// 2. Jalur Tautan Pengunjung Luar / Tamu (Tanpa Perlu Login Akun, Mengisi Buku Tamu & PIN)
Route::get('/shared-folder/tamu/{token}', [BackupShareController::class, 'showGuest'])->name('backup.shared.guest-view');
Route::get('/shared-folder/guest/{token}', [BackupShareController::class, 'showGuest']); // Alias kompatibilitas

// 3. Verifikasi & Operasi Folder Berbagi (Dilindungi Sesi Terenkripsi PIN, Terbuka untuk Personel maupun Tamu Terverifikasi)
Route::post('/shared-folder/{token}/verify-pin', [BackupShareController::class, 'verifyPin'])->name('backup.shared.verify-pin');
Route::post('/shared-folder/{token}/verify-guest', [BackupShareController::class, 'verifyGuest'])->name('backup.shared.verify-guest');
Route::post('/shared-folder/{token}/exit', [BackupShareController::class, 'exitShare'])->name('backup.shared.exit');
Route::get('/shared-folder/{token}/download/{fileId}', [BackupShareController::class, 'downloadFile'])->name('backup.shared.download');
Route::get('/shared-folder/{token}/preview/{fileId}', [BackupShareController::class, 'previewFile'])->name('backup.shared.preview');
Route::get('/shared-folder/{token}/view-office/{fileId}', [BackupShareController::class, 'viewOffice'])->name('backup.shared.view-office');
Route::get('/shared-folder/{token}/thumb/{fileId}', [BackupShareController::class, 'thumbnail'])->name('backup.shared.thumbnail');
Route::get('/shared-folder/{token}/download-zip', [BackupShareController::class, 'downloadFolderZip'])->name('backup.shared.download-zip');
Route::get('/shared-folder/{token}/download-arw-jpg/{fileId}', [BackupShareController::class, 'downloadArwJpg'])->name('backup.shared.download-arw-jpg');

// --- AKSES TERPROTEKSI (AUTH) ---
Route::middleware('auth')->group(function () {
    // --- MODUL KOMUNIKASI DINAS & PANGGILAN VIDEO (LIVE CHAT & WEBRTC VC) ---
    Route::get('/live-chat', [LiveChatController::class, 'index'])->name('chat.index');
    Route::get('/live-chat/sync', [LiveChatController::class, 'sync'])->name('chat.sync');
    Route::get('/live-chat/search-users', [LiveChatController::class, 'searchUsers'])->name('chat.search-users');
    Route::post('/live-chat/start', [LiveChatController::class, 'startChat'])->name('chat.start');
    Route::get('/live-chat/attachment/download', [LiveChatController::class, 'downloadAttachment'])->name('chat.attachment.download');
    Route::get('/live-chat/ice-servers', [LiveChatController::class, 'getIceServers'])->name('chat.ice-servers');
    Route::get('/live-chat/{uuid}/messages', [LiveChatController::class, 'getMessages'])->name('chat.messages');
    Route::post('/live-chat/{uuid}/send', [LiveChatController::class, 'sendMessage'])->name('chat.send');
    Route::post('/live-chat/{uuid}/typing', [LiveChatController::class, 'typing'])->name('chat.typing');
    Route::post('/live-chat/{uuid}/status', [LiveChatController::class, 'toggleStatus'])->name('chat.status');
    Route::delete('/live-chat/{uuid}', [LiveChatController::class, 'destroy'])->name('chat.destroy');

    // Sinyal Panggilan Video & Suara (WebRTC P2P Signaling & Agora)
    Route::post('/live-chat/{uuid}/call/initiate', [LiveChatController::class, 'initiateCall'])->name('chat.call.initiate');
    Route::get('/live-chat/{uuid}/call/signal', [LiveChatController::class, 'getCallSignal'])->name('chat.call.signal');
    Route::post('/live-chat/{uuid}/call/signal', [LiveChatController::class, 'sendCallSignal'])->name('chat.call.send-signal');
    Route::post('/live-chat/{uuid}/call/end', [LiveChatController::class, 'endCall'])->name('chat.call.end');
    Route::get('/live-chat/{uuid}/call/agora-token', [LiveChatController::class, 'getAgoraToken'])->name('chat.call.agora-token');

    // --- FITUR WHATSAPP WEB MULTI-AKUN (MULTI-SESSION WA) ---
    Route::get('/whatsapp-web', [WhatsAppController::class, 'index'])->name('whatsapp.index');
    Route::post('/whatsapp-web/sessions', [WhatsAppController::class, 'createSession'])->name('whatsapp.sessions.create');
    Route::get('/whatsapp-web/sessions/{session}/qr', [WhatsAppController::class, 'getQr'])->name('whatsapp.sessions.qr');
    Route::get('/whatsapp-web/sessions/{session}/status', [WhatsAppController::class, 'getStatus'])->name('whatsapp.sessions.status');
    Route::post('/whatsapp-web/sessions/{session}/logout', [WhatsAppController::class, 'logoutSession'])->name('whatsapp.sessions.logout');
    Route::delete('/whatsapp-web/sessions/{session}', [WhatsAppController::class, 'deleteSession'])->name('whatsapp.sessions.delete');
    Route::get('/whatsapp-web/sessions/{session}/chats', [WhatsAppController::class, 'getChats'])->name('whatsapp.sessions.chats');
    Route::get('/whatsapp-web/sessions/{session}/calls', [WhatsAppController::class, 'getCalls'])->name('whatsapp.sessions.calls');
    Route::get('/whatsapp-web/sessions/{session}/chats/{jid}/messages', [WhatsAppController::class, 'getMessages'])->name('whatsapp.sessions.messages');
    Route::get('/whatsapp-web/sessions/{session}/media/{msgId}', [WhatsAppController::class, 'getMedia'])->name('whatsapp.sessions.media');
    Route::post('/whatsapp-web/sessions/{session}/send', [WhatsAppController::class, 'sendMessage'])->name('whatsapp.sessions.send');

    // PRATINJAU DOKUMEN & MEDIA TEROTENTIKASI (STREAMING DEKRIPSI ON-THE-FLY)
    Route::get('/pc-backup/preview-file/{id}', [BackupController::class, 'previewFile'])->name('backup.preview-file');
    Route::get('/pc-backup/thumbnail/{id}', [BackupController::class, 'thumbnail'])->name('backup.thumbnail');

    // Fitur GPS Lokasi Personel
    Route::post('/update-location', [LocationController::class, 'update'])->name('location.update');

    // Fitur Presensi Kehadiran Personel (Opsional)
    Route::post('/attendances', [AttendanceController::class, 'store'])->name('attendances.store');

    // --- FITUR MANAJEMEN PENGAJUAN SECURITY CLEARANCE (SC) ---
    Route::get('sc-submissions/export-pdf', [ScSubmissionController::class, 'exportPdf'])->name('sc-submissions.pdf');
    Route::post('sc-submissions/sync-skhpp', [ScSubmissionController::class, 'syncFromApprovedSkhpp'])->name('sc-submissions.sync-skhpp');
    Route::post('sc-submissions/notify-sintel', [ScSubmissionController::class, 'sendSintelNotification'])->middleware('throttle:10,1')->name('sc-submissions.notify-sintel');
    Route::get('sc-submissions/{id}/berkas/{jenis}', [ScSubmissionController::class, 'berkas'])->whereNumber('id')->whereIn('jenis', ['skhpp', 'pratinjau'])->name('sc-submissions.berkas');
    Route::post('sc-submissions/{id}/toggle-taken', [ScSubmissionController::class, 'toggleTaken'])->name('sc-submissions.toggle-taken');
    Route::post('sc-submissions/{id}/update-stage', [ScSubmissionController::class, 'updateStage'])->name('sc-submissions.update-stage');
    Route::resource('sc-submissions', ScSubmissionController::class)->except(['create', 'edit', 'show']);

    // --- PUSAT DOKUMEN (FORMAT DOKUMEN SIAP UNDUH) ---
    Route::prefix('/pusat-dokumen')->name('pusat-dokumen.')->controller(\App\Http\Controllers\PusatDokumenController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{dokumen}/unduh', 'unduh')->whereNumber('dokumen')->name('unduh');
        Route::middleware(['perm:documents.manage', 'throttle:120,1'])->group(function () {
            Route::post('/', 'store')->name('store');
            Route::post('/{dokumen}', 'update')->whereNumber('dokumen')->name('update');
            Route::delete('/{dokumen}', 'destroy')->whereNumber('dokumen')->name('destroy');
        });
    });

    // Fitur Profil Personel
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::match(['patch', 'post'], '/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::post('/profile/pengajuan', [\App\Http\Controllers\ProfileChangeRequestController::class, 'store'])->middleware('throttle:10,1')->name('profile.pengajuan');
    Route::post('/profile/mfa', [ProfileController::class, 'updateMfa'])->middleware('throttle:6,1')->name('profile.mfa');
    Route::post('/profile/google/unlink', [GoogleAuthController::class, 'unlinkGoogle'])->name('profile.google.unlink');

    // Perangkat & sesi aktif (lihat & keluarkan perangkat lain)
    Route::get('/profile/devices', [\App\Http\Controllers\DeviceSessionController::class, 'index'])->name('profile.devices');
    Route::post('/profile/devices/report', [\App\Http\Controllers\DeviceSessionController::class, 'report'])->middleware('throttle:20,1')->name('profile.devices.report');
    Route::post('/profile/devices/logout-others', [\App\Http\Controllers\DeviceSessionController::class, 'destroyOthers'])->middleware('throttle:10,1')->name('profile.devices.logout-others');
    Route::delete('/profile/devices/{kind}/{id}', [\App\Http\Controllers\DeviceSessionController::class, 'destroy'])->where('kind', 'web|android')->middleware('throttle:30,1')->name('profile.devices.destroy');

    // Manajemen Surat-Menyurat
    // Berkas sensitif terenkripsi; hak akses dicek per berkas di BerkasRahasia::bolehBuka.
    Route::get('/berkas', [\App\Http\Controllers\BerkasRahasiaController::class, 'show'])->name('berkas.rahasia');
    Route::get('/letters/{letter}/file', [LetterController::class, 'file'])->middleware('perm:letters.view')->name('letters.file');
    // Surat masuk bernomor agenda + disposisi wajib (didaftarkan sebelum resource agar tidak tertangkap letters/{letter}).
    Route::get('/letters/incoming/next-number', [\App\Http\Controllers\LetterDispositionController::class, 'nextNumber'])->middleware('perm:letters.create')->name('letters.incoming.next-number');
    Route::post('/letters/incoming', [\App\Http\Controllers\LetterDispositionController::class, 'storeIncoming'])->middleware(['perm:letters.create', 'throttle:30,1'])->name('letters.incoming.store');
    Route::post('/letters/{letter}/disposition', [\App\Http\Controllers\LetterDispositionController::class, 'dispose'])->whereNumber('letter')->middleware(['perm:dispositions.give', 'throttle:30,1'])->name('letters.disposition.store');
    Route::post('/dispositions/targets/{target}/receive', [\App\Http\Controllers\LetterDispositionController::class, 'receive'])->whereNumber('target')->middleware(['perm:dispositions.view', 'throttle:30,1'])->name('dispositions.receive');
    Route::post('/dispositions/targets/{target}/complete', [\App\Http\Controllers\LetterDispositionController::class, 'complete'])->whereNumber('target')->middleware(['perm:dispositions.view', 'throttle:30,1'])->name('dispositions.complete');
    Route::get('/letters/{letter}/disposition-sheet', [\App\Http\Controllers\LetterDispositionController::class, 'sheet'])->whereNumber('letter')->middleware('perm:letters.view')->name('letters.disposition.sheet');
    Route::resource('letters', LetterController::class);
    Route::post('/letters/store-direct', [LetterController::class, 'storeDirect'])->name('letters.store-direct');
    Route::get('/letter-logs', [LetterLogController::class, 'index'])->name('letter-logs.index');
    Route::post('/letter-logs', [LetterLogController::class, 'store'])->name('letter-logs.store');
    Route::get('/letter-logs/next-number', [LetterLogController::class, 'getNextNumber'])->name('letter-logs.next-number');
    Route::delete('/letter-logs/{letterLog}', [LetterLogController::class, 'destroy'])->whereNumber('letterLog')->name('letter-logs.destroy');
    
    // --- MODUL SURAT PERINTAH (SP) JAGA SIAGA SINTEL ---
    Route::get('/sp-jaga', [SpJagaController::class, 'index'])->name('sp-jaga.index');
    Route::get('/sp-jaga/create', [SpJagaController::class, 'create'])->middleware('perm:duty_roster.manage')->name('sp-jaga.create');
    Route::post('/sp-jaga', [SpJagaController::class, 'store'])->middleware('perm:duty_roster.manage')->name('sp-jaga.store');
    Route::get('/sp-jaga/{id}/edit', [SpJagaController::class, 'edit'])->middleware('perm:duty_roster.manage')->name('sp-jaga.edit');
    Route::put('/sp-jaga/{id}', [SpJagaController::class, 'update'])->middleware('perm:duty_roster.manage')->name('sp-jaga.update');
    Route::delete('/sp-jaga/{id}', [SpJagaController::class, 'destroy'])->middleware('perm:duty_roster.manage')->name('sp-jaga.destroy');
    Route::post('/sp-jaga/{id}/kirim-ulang-notif-pasops', [SpJagaController::class, 'kirimUlangNotifPasops'])->middleware(['perm:duty_roster.manage', 'throttle:5,1'])->name('sp-jaga.kirim-ulang-notif-pasops');
    Route::post('/sp-jaga/{id}/approve-tte', [SpJagaController::class, 'approveTte'])->middleware('perm:duty_roster.sign')->name('sp-jaga.approve-tte');
    Route::post('/sp-jaga/{id}/upload-manual-signed', [SpJagaController::class, 'uploadManualSigned'])->middleware('perm:duty_roster.sign')->name('sp-jaga.upload-manual-signed');
    Route::get('/sp-jaga/{id}/download-pdf', [SpJagaController::class, 'downloadPdf'])->name('sp-jaga.download-pdf');
    // Revisi SP Jaga yang sudah ditandatangani: hanya pengaju, wajib OTP WhatsApp, lalu menunggu TTE Pasops.
    Route::post('/sp-jaga/{id}/revisi/otp', [SpJagaController::class, 'revisiKirimOtp'])->middleware(['perm:duty_roster.manage', 'throttle:6,1'])->name('sp-jaga.revisi.otp');
    Route::post('/sp-jaga/{id}/revisi/otp/verifikasi', [SpJagaController::class, 'revisiVerifikasiOtp'])->middleware(['perm:duty_roster.manage', 'throttle:10,1'])->name('sp-jaga.revisi.verifikasi');
    Route::get('/sp-jaga/{id}/revisi', [SpJagaController::class, 'revisiForm'])->middleware('perm:duty_roster.manage')->name('sp-jaga.revisi');
    Route::post('/sp-jaga/{id}/revisi', [SpJagaController::class, 'revisiStore'])->middleware('perm:duty_roster.manage')->name('sp-jaga.revisi.store');
    
    // --- MODUL ABSENSI RAPAT TERBUKA ---
    Route::resource('rapat-terbuka', OpenMeetingController::class);
    Route::post('/rapat-terbuka/{id}/toggle-status', [OpenMeetingController::class, 'toggleStatus'])->name('rapat-terbuka.toggle');
    Route::delete('/rapat-terbuka/{id}/attendees/{attendeeId}', [OpenMeetingController::class, 'destroyAttendee'])->name('rapat-terbuka.destroy-attendee');
    Route::get('/rapat-terbuka/{id}/pdf', [OpenMeetingController::class, 'downloadPdf'])->name('rapat-terbuka.pdf');
    
    // Modul TTD Komandan (Otoritas Permohonan Surat)
    Route::get('/signature-requests', [SignatureRequestController::class, 'index'])->name('signature.index');
    Route::post('/signature-requests', [SignatureRequestController::class, 'store'])->name('signature.store');
    Route::patch('/signature-requests/{signatureRequest}', [SignatureRequestController::class, 'update'])->name('signature.update');
    Route::delete('/signature-requests/{signatureRequest}', [SignatureRequestController::class, 'destroy'])->name('signature.destroy');
    
    // Modul Stempel Digital Detasemen Intelijen
    Route::get('/otoritas-stempel', [StampController::class, 'index'])->middleware('perm:stamp.apply')->name('stamp.index');
    Route::patch('/otoritas-stempel/eksekusi', [StampController::class, 'apply'])->middleware('perm:stamp.apply')->name('signature.apply-stamp');
    Route::post('/otoritas-stempel/upload-manual', [StampController::class, 'uploadManual'])->middleware('perm:stamp.apply')->name('stamp.upload-manual');
    Route::get('/settings/stamp-config', [StampController::class, 'setting'])->middleware('perm:stamp.apply')->name('stamp.setting');

    // =========================================================================
    // MODUL LAYANAN PRINTING JARINGAN (PRINTER BROTHER IP)
    // =========================================================================
    Route::get('/layanan-printing', [PrintServiceController::class, 'index'])->name('printing.index');
    Route::post('/layanan-printing/upload', [PrintServiceController::class, 'uploadAndPreview'])->name('printing.upload');
    Route::post('/layanan-printing/{id}/confirm', [PrintServiceController::class, 'confirmPrint'])->name('printing.confirm');
    Route::delete('/layanan-printing/{id}/cancel', [PrintServiceController::class, 'cancelJob'])->name('printing.cancel');
    Route::get('/layanan-printing/queue-status', [PrintServiceController::class, 'getQueueStatus'])->name('printing.queue-status');
    Route::get('/layanan-printing/preview/{id}', [PrintServiceController::class, 'streamPreviewPdf'])->name('printing.preview');
    Route::post('/layanan-printing/admin/test-connection', [PrintServiceController::class, 'testPrinterConnection'])->name('printing.test-connection');
    Route::post('/layanan-printing/admin/settings', [PrintServiceController::class, 'updatePrinterSettings'])->name('printing.update-settings');

    // =========================================================================
    // MODUL PELANGGARAN DISIPLIN PRAJURIT (URUTAN STRATEGIS PASUKAN)
    // =========================================================================
    Route::get('/soldier-violations', [SoldierViolationController::class, 'index'])->name('soldier-violations.index');
    Route::post('/soldier-violations', [SoldierViolationController::class, 'store'])->middleware('perm:violations.manage')->name('soldier-violations.store');
    
    //  AMANKAN POSISI DI ATAS WILDCARD {id} agar kebal dari respons 405
    Route::get('/soldier-violations/preview-file', [SoldierViolationController::class, 'previewDocx'])->middleware('perm:violations.view')->name('soldier-violations.preview-file');
    
    //  KALIBRASI METODE MATCH: Bypass proteksi data biner multipart/form-data
    Route::match(['post', 'put'], '/soldier-violations/{id}', [SoldierViolationController::class, 'update'])->middleware('perm:violations.manage')->name('soldier-violations.update');
    
    Route::delete('/soldier-violations/{id}/delete-update', [SoldierViolationController::class, 'deleteUpdate'])->middleware('perm:violations.delete')->name('soldier-violations.delete-update');
    Route::delete('/soldier-violations/{id}', [SoldierViolationController::class, 'destroy'])->middleware('perm:violations.delete')->name('soldier-violations.destroy');
    
    
    // =========================================================================
    // MODUL SIMPAN PINJAM (KOPERASI SINDEN)
    // =========================================================================
    Route::get('/simpan-pinjam', [KoperasiController::class, 'index'])->name('simpan-pinjam.index');
    Route::get('/simpan-pinjam/kelola', [KoperasiController::class, 'kelola'])->name('simpan-pinjam.kelola');
    Route::post('/simpan-pinjam/apply-loan', [KoperasiController::class, 'applyLoan'])->name('simpan-pinjam.apply-loan');
    Route::post('/simpan-pinjam/approve-loan/{id}', [KoperasiController::class, 'approveLoan'])->name('simpan-pinjam.approve-loan');
    Route::post('/simpan-pinjam/reject-loan/{id}', [KoperasiController::class, 'rejectLoan'])->name('simpan-pinjam.reject-loan');
    Route::post('/simpan-pinjam/record-installment/{loanId}', [KoperasiController::class, 'recordInstallment'])->name('simpan-pinjam.record-installment');
    Route::post('/simpan-pinjam/deposit-saving', [KoperasiController::class, 'depositSaving'])->name('simpan-pinjam.deposit-saving');
    Route::post('/simpan-pinjam/withdraw-saving', [KoperasiController::class, 'withdrawSaving'])->name('simpan-pinjam.withdraw-saving');
    Route::get('/simpan-pinjam/receipt/{installmentId}', [KoperasiController::class, 'printReceipt'])->name('simpan-pinjam.receipt');
    Route::get('/simpan-pinjam/export-ledger', [KoperasiController::class, 'exportLedgerPdf'])->name('simpan-pinjam.export-ledger');
    Route::post('/simpan-pinjam/record-cash-mutation', [KoperasiController::class, 'recordCashMutation'])->name('simpan-pinjam.record-cash-mutation');
    Route::post('/simpan-pinjam/early-payoff/{loanId}', [KoperasiController::class, 'earlyPayoff'])->name('simpan-pinjam.early-payoff');
    Route::post('/simpan-pinjam/broadcast-reminders', [KoperasiController::class, 'broadcastReminders'])->name('simpan-pinjam.broadcast-reminders');
    
    // Modul Keuangan / Cash Buku Kas Detasemen
    Route::get('/cash', [CashController::class, 'index'])->name('cash.index');
    Route::post('/cash', [CashController::class, 'store'])->middleware('perm:cash.manage')->name('cash.store');
    Route::get('/cash/pdf', [CashController::class, 'exportPdf'])->middleware('perm:cash.manage')->name('cash.pdf');
    Route::put('/cash/{id}', [CashController::class, 'update'])->middleware('perm:cash.manage')->name('cash.update');
    Route::delete('/cash/{id}', [CashController::class, 'destroy'])->middleware('perm:cash.manage')->name('cash.destroy');
    
    // Unduh Rekap Buku Log Surat Berupa Dokumen PDF
    Route::get('/letter-logs/download-pdf', [LetterLogController::class, 'downloadPdf'])->name('letter-logs.pdf');
    
    // Modul Ucapan Hari Ulang Tahun Otomatis Lewat Radar Personel
    Route::middleware('perm:personnel.manage')->group(function () { // audit T01: modul ini mengubah nomor HP (kanal OTP)
    Route::get('/admin/birthday-radar', [PersonnelController::class, 'index'])->name('birthday.index');
    Route::post('/admin/personnel', [PersonnelController::class, 'storePersonnel'])->name('personnel.store');
    Route::put('/admin/user-birthday/{id}', [PersonnelController::class, 'updateUserBirthDate'])->name('user.birthday.update');
    Route::delete('/admin/personnel/{id}', [PersonnelController::class, 'destroyPersonnel'])->name('personnel.destroy');
    Route::post('/admin/birthday-radar/settings', [PersonnelController::class, 'updateSettings'])->name('admin.settings.birthday');
    Route::post('/admin/birthday-radar/test', [PersonnelController::class, 'testGreeting'])->middleware('throttle:5,1')->name('admin.birthday.test');
    });
    
    // =========================================================================
    // MODUL STRATEGIS REKENING KOMANDAN
    // =========================================================================
    Route::get('/commander-account', [CommanderAccountController::class, 'index'])->name('commander.index');
    Route::post('/commander-account', [CommanderAccountController::class, 'store'])->name('commander.store');
    Route::put('/commander-account/{id}', [CommanderAccountController::class, 'update'])->name('commander.update');
    Route::delete('/commander-account/{id}', [CommanderAccountController::class, 'destroy'])->name('commander.destroy');
    Route::get('/commander-account/pdf', [CommanderAccountController::class, 'exportPdf'])->name('commander.pdf');

    // =========================================================================
    // MODUL STRATEGIS REKENING IBU BETI
    // =========================================================================
    Route::get('/rekening-ibu-beti', [IbuBetiAccountController::class, 'index'])->name('ibu-beti.index');
    Route::post('/rekening-ibu-beti', [IbuBetiAccountController::class, 'store'])->name('ibu-beti.store');
    Route::post('/rekening-ibu-beti/{id}', [IbuBetiAccountController::class, 'update'])->name('ibu-beti.update');
    Route::delete('/rekening-ibu-beti/{id}', [IbuBetiAccountController::class, 'destroy'])->name('ibu-beti.destroy');
    Route::get('/rekening-ibu-beti/pdf', [IbuBetiAccountController::class, 'exportPdf'])->name('ibu-beti.pdf');

    // =========================================================================
    // MODUL MANAJEMEN PENCATATAN PEMBAYARAN MITRA (MATRIX BULANAN & CETAK PDF)
    // =========================================================================
    Route::get('/mitras', [MitraPaymentController::class, 'index'])->name('mitras.index');
    Route::get('/mitras/pdf', [MitraPaymentController::class, 'exportPdf'])->middleware('perm:mitra.view')->name('mitras.pdf');
    Route::post('/mitras', [MitraPaymentController::class, 'store'])->middleware('perm:mitra.manage')->name('mitras.store');
    Route::put('/mitras/{id}', [MitraPaymentController::class, 'update'])->middleware('perm:mitra.manage')->name('mitras.update');
    Route::delete('/mitras/{id}', [MitraPaymentController::class, 'destroy'])->middleware('perm:mitra.manage')->name('mitras.destroy');
    Route::post('/mitras/toggle-payment', [MitraPaymentController::class, 'togglePayment'])->middleware('perm:mitra.manage')->name('mitras.toggle-payment');
    Route::post('/mitras/reorder', [MitraPaymentController::class, 'reorder'])->middleware('perm:mitra.manage')->name('mitras.reorder');
    Route::post('/mitras/{id}/move', [MitraPaymentController::class, 'movePosition'])->middleware('perm:mitra.manage')->name('mitras.move');

    // =========================================================================
    // MODUL MANAJEMEN BUKU KAS DAN UNIT TEKNIS
    // =========================================================================
    Route::get('/technical-cash', [TechnicalUnitCashController::class, 'index'])->name('technical-cash.index');
    Route::post('/technical-cash', [TechnicalUnitCashController::class, 'store'])->middleware('perm:technical_cash.manage')->name('technical-cash.store');
    Route::put('/technical-cash/{id}', [TechnicalUnitCashController::class, 'update'])->middleware('perm:technical_cash.manage')->name('technical-cash.update');
    Route::delete('/technical-cash/{id}', [TechnicalUnitCashController::class, 'destroy'])->middleware('perm:technical_cash.manage')->name('technical-cash.destroy');

    // =========================================================================
    // FITUR KHUSUS ADMIN (OTORITAS TINGGI MONEV)
    // =========================================================================
    Route::middleware(['role:admin'])->group(function () {
        Route::post('/signature-requests/clear-all', [SignatureRequestController::class, 'clearAll'])->name('signature.clear-all');
        Route::get('/users/print-report-pdf', [UserController::class, 'printPdf'])->name('users.print-pdf');
        Route::get('/users/print-token-pdf', [UserController::class, 'printTokenPdf'])->name('users.print-token-pdf');
        Route::post('/users/{user}/kirim-ulang-aktivasi', [UserController::class, 'resendActivation'])->whereNumber('user')->middleware('throttle:10,1')->name('users.resend-activation');

        // Manajemen Personel Internal & Token Akses
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users/pengajuan/{pengajuan}/setujui', [\App\Http\Controllers\ProfileChangeRequestController::class, 'setujui'])->name('users.pengajuan.setujui');
    Route::post('/users/pengajuan/{pengajuan}/tolak', [\App\Http\Controllers\ProfileChangeRequestController::class, 'tolak'])->name('users.pengajuan.tolak');
        Route::post('/users/bulk', [UserController::class, 'storeBulk'])->name('users.store-bulk');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::patch('/users/{user}/toggle-status', [UserController::class, 'toggleStatus'])->name('users.toggle');
        Route::post('/users/{user}/generate-token', [UserController::class, 'generateResetToken'])->name('users.generate-token');
        Route::post('/users/{user}/change-password', [UserController::class, 'changePassword'])->name('users.change-password');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::post('/users/{id}/toggle-mitra-access', [MitraPaymentController::class, 'toggleUserAccess'])->name('users.toggle-mitra-access');
        Route::post('/users/{id}/toggle-technical-cash-access', [TechnicalUnitCashController::class, 'toggleUserAccess'])->name('users.toggle-technical-cash-access');
        Route::post('/users/{user}/toggle-koperasi-access', [UserController::class, 'toggleKoperasiAccess'])->name('users.toggle-koperasi-access');
        Route::post('/users/{user}/toggle-ibu-beti-access', [UserController::class, 'toggleIbuBetiAccess'])->name('users.toggle-ibu-beti-access');
        Route::post('/users/{user}/toggle-mfa', [UserController::class, 'toggleMfa'])->name('users.toggle-mfa');
        Route::post('/users/{user}/toggle-access-flag', [UserController::class, 'toggleAccessFlag'])->name('users.toggle-access-flag');

        // Kategori Arsip Surat Mako V
        Route::resource('categories', CategoryController::class);
        Route::post('/categories/{category}/sub', [CategoryController::class, 'storeSub'])->name('categories.storeSub');
        Route::delete('/sub-categories/{subCategory}', [CategoryController::class, 'destroySub'])->name('sub-categories.destroy');

        // Monitoring Sistem & Audit Logs Aktivitas Admin
        Route::get('/settings', [SettingController::class, 'index'])->name('settings.index');
        Route::put('/settings', [SettingController::class, 'update'])->name('settings.update');
        Route::post('/settings/komandan/otp', [SettingController::class, 'komandanKirimOtp'])->middleware('throttle:6,1')->name('settings.komandan.otp');
        Route::post('/settings/komandan/otp/verifikasi', [SettingController::class, 'komandanVerifikasiOtp'])->middleware('throttle:10,1')->name('settings.komandan.verifikasi');
        Route::post('/settings/komandan/kunci', [SettingController::class, 'komandanKunci'])->name('settings.komandan.kunci');
        Route::put('/settings/komandan', [SettingController::class, 'komandanUpdate'])->name('settings.komandan.update');

        // Integrasi API: aplikasi lain yang boleh memakai /api/v1 (gembok kata sandi + OTP WhatsApp)
        Route::prefix('/settings/integrasi-api')->name('settings.api-clients.')->controller(\App\Http\Controllers\ApiClientController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/otp', 'kirimOtp')->middleware('throttle:6,1')->name('otp');
            Route::post('/otp/verifikasi', 'verifikasiOtp')->middleware('throttle:10,1')->name('verifikasi');
            Route::post('/kunci', 'kunci')->name('kunci');
            Route::put('/admintel', 'admintel')->middleware('throttle:20,1')->name('admintel');
            Route::post('/', 'store')->name('store');
            Route::put('/{client}', 'update')->whereNumber('client')->name('update');
            Route::post('/{client}/kunci-baru', 'rotateKey')->whereNumber('client')->name('rotate-key');
            Route::post('/{client}/rahasia-webhook', 'rotateWebhookSecret')->whereNumber('client')->name('rotate-secret');
            Route::post('/{client}/aktif', 'toggle')->whereNumber('client')->name('toggle');
            Route::delete('/{client}', 'destroy')->whereNumber('client')->name('destroy');
            Route::get('/{client}/aktivitas', 'activity')->whereNumber('client')->name('activity');
            Route::post('/{client}/uji-webhook', 'testWebhook')->whereNumber('client')->middleware('throttle:10,1')->name('test-webhook');
        });
        Route::post('/settings/update-stamp', [SettingController::class, 'updateStamp'])->name('settings.update-stamp');
        Route::post('/settings/app-update', [\App\Http\Controllers\AppUpdateController::class, 'store'])->name('settings.app-update.store');
        Route::delete('/settings/app-update', [\App\Http\Controllers\AppUpdateController::class, 'destroy'])->name('settings.app-update.destroy');
        Route::get('/visitor-logs', [VisitorLogController::class, 'index'])->name('visitor-logs.index');
        Route::match(['delete', 'post'], '/visitor-logs/clear', [VisitorLogController::class, 'clearAll'])->name('visitor-logs.clear');
        Route::delete('/visitor-logs/{id}', [VisitorLogController::class, 'destroy'])->name('visitor-logs.destroy');
        Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

        // Log Aktivitas: jejak aksi semua pengguna terhadap data (bukan login) + cetak PDF.
        Route::get('/activity-logs', [\App\Http\Controllers\ActivityLogController::class, 'index'])->name('activity-logs.index');
        Route::get('/activity-logs/pdf', [\App\Http\Controllers\ActivityLogController::class, 'pdf'])->middleware('throttle:10,1')->name('activity-logs.pdf');

        // Log WhatsApp: pesan gateway yang terkirim / tidak pasti / gagal.
        Route::get('/whatsapp-logs', [\App\Http\Controllers\WhatsappLogController::class, 'index'])->name('whatsapp-logs.index');
        Route::get('/whatsapp-logs/nomor', [\App\Http\Controllers\WhatsappLogController::class, 'nomor'])->name('whatsapp-logs.nomor');
        
        // Cek Sistem & Monitoring Server Admin (Speedtest, Disk, CPU, RAM, VRAM)
        Route::get('/admin/system-check', [SystemCheckController::class, 'index'])->name('system-check.index');
        Route::get('/admin/system-check/metrics', [SystemCheckController::class, 'getMetrics'])->name('system-check.metrics');
        Route::post('/admin/system-check/speedtest', [SystemCheckController::class, 'runSpeedtest'])->name('system-check.speedtest');
        
        // Rencana Kegiatan Pengamanan Aktivitas Masyarakat
        Route::get('/community-activities', [CommunityActivityController::class, 'index'])->name('activities.index');
        Route::post('/community-activities', [CommunityActivityController::class, 'store'])->name('activities.store');
        Route::get('/community-activities/{id}', [CommunityActivityController::class, 'show'])->name('activities.show');
        Route::delete('/community-activities/{id}', [CommunityActivityController::class, 'destroy'])->name('activities.destroy');
        Route::put('/community-activities/{id}', [CommunityActivityController::class, 'update'])->name('activities.update');

        // Jalur MFA WhatsApp Gateway Engine Lokal (Port 3000)
        Route::get('/admin/setting/wa-status', function () {
            try {
                // Hanya sesi 'dinas' yang dinilai: dulu status gabungan semua sesi dipakai, sehingga
                // sesi lain yang terhubung membuat halaman mengira WA dinas tersambung dan QR tak tampil.
                $data = Http::timeout(5)->get('http://127.0.0.1:3000/status')->throw()->json();
                $dinas = collect($data['sessions'] ?? [])->firstWhere('sessionId', 'dinas');
                $st = $dinas['status'] ?? null;
                $qr = null;
                if ($st === 'QR_READY') {
                    $qr = Http::timeout(5)->get('http://127.0.0.1:3000/sessions/dinas/qr')->json('qr');
                }
                return response()->json([
                    'gateway' => true,
                    'status' => $st === 'CONNECTED' ? 'ONLINE' : ($st === 'QR_READY' ? 'WAITING_SCAN' : 'OFFLINE'),
                    'qr' => $qr,
                    'session_status' => $st,
                    'phone' => $dinas['phone'] ?? null,
                ]);
            } catch (\Exception $e) {
                return response()->json(['gateway' => false, 'status' => 'OFFLINE', 'qr' => null, 'error' => 'WA Gateway tidak merespon']);
            }
        })->name('settings.wa-status');

        // Mulai/hubungkan ulang sesi WA dinas agar QR muncul di halaman Pengaturan
        Route::post('/admin/setting/wa-connect', function () {
            try {
                $data = Http::timeout(5)->get('http://127.0.0.1:3000/status')->throw()->json();
                $dinas = collect($data['sessions'] ?? [])->firstWhere('sessionId', 'dinas');
                // Buat ulang kecuali sudah tersambung / QR sedang tampil. Sesi yang tersangkut "CONNECTING"
                // juga dibuat ulang; gateway menutup socket lamanya lebih dulu.
                if (! $dinas || ! in_array($dinas['status'] ?? '', ['CONNECTED', 'QR_READY'], true)) {
                    Http::timeout(30)->post('http://127.0.0.1:3000/sessions', [
                        'sessionId' => 'dinas',
                        'label' => 'WA Dinas Denintel',
                    ])->throw();
                }
                return response()->json(['ok' => true]);
            } catch (\Exception $e) {
                return response()->json(['ok' => false, 'error' => 'WA Gateway tidak merespon'], 502);
            }
        })->middleware('throttle:10,1')->name('settings.wa-connect');

        // Fitur khusus Admin: Atur/Loncati nomor urut SKHPP & Ajukan TTE Ulang
        Route::post('/skhpp/{id}/update-number', [SkhppController::class, 'updateNumber'])->name('skhpp.update-number');
        Route::post('/skhpp/{id}/resubmit-tte', [SkhppController::class, 'reSubmitTte'])->name('skhpp.resubmit-tte');
    });

    // =====================================================================
    // SULTAN CONFIG: JALUR VERIFIKASI INTEGRASI PESS & SINDEN (TTD DIGITAL/SINKODV)
    // =====================================================================
    Route::middleware('perm:pess.admin')->group(function () { // audit T02
    Route::get('/applicants/dashboard', [PESSAdminController::class, 'index'])->name('admin.pess.dashboard');
    Route::post('/submissions/verify/{id}', [PESSAdminController::class, 'verifyFiles'])->name('admin.pess.verify');
    Route::post('/submissions/interview/{id}', [PESSAdminController::class, 'scheduleInterview'])->name('admin.pess.interview');
    Route::post('/submissions/skhpp/{id}', [PESSAdminController::class, 'issueSKHPP'])->name('admin.pess.skhpp');
    Route::post('/submissions/sign-komandan/{id}', [PESSAdminController::class, 'signDigitalKomandan'])->name('admin.pess.sign_komandan');
    Route::post('/submissions/forward-sinkodv/{id}', [PESSAdminController::class, 'forwardToSINKODV'])->name('admin.pess.forward_sinkodv');
    Route::post('/submissions/sc/upload-sign/{id}', [PESSAdminController::class, 'uploadAndSignSC'])->name('admin.pess.sc_upload_sign');
    });

    // =====================================================================
    // MODUL UTAMA PENERBITAN & OTORITAS SKHPP (MILITER, SIPIL, NIKAH)
    // =====================================================================
    // Live chat pemohon dari ADMINTEL
    Route::prefix('/chat-pemohon')->name('chat-pemohon.')->controller(\App\Http\Controllers\ChatPemohonController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/data', 'data')->name('data');
        Route::get('/terbaru', 'terbaru')->name('terbaru');
        Route::post('/{chat}/balas', 'balas')->whereNumber('chat')->name('balas');
        Route::post('/{chat}/status', 'status')->whereNumber('chat')->name('status');
    });

    Route::get('/skhpp', [SkhppController::class, 'index'])->name('skhpp.index');
    Route::get('/skhpp/create', [SkhppController::class, 'create'])->name('skhpp.create');
    // Permintaan pas foto: pemohon mengunggah lewat QR/link sekali pakai, atau petugas mengunggah sendiri
    Route::post('/skhpp/pemohon/buka-kunci', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'bukaKunci'])->middleware('throttle:20,1')->name('skhpp.pemohon.buka-kunci');
    Route::post('/skhpp/permintaan-foto', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'store'])->name('skhpp.photo-requests.store');
    Route::get('/skhpp/permintaan-foto/{photoRequest}', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'show'])->name('skhpp.photo-requests.show');
    Route::post('/skhpp/permintaan-foto/{photoRequest}/link-baru', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'relink'])->name('skhpp.photo-requests.relink');
    Route::post('/skhpp/permintaan-foto/{photoRequest}/kirim-wa', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'kirimWa'])->middleware('throttle:10,1')->name('skhpp.photo-requests.wa');
    Route::post('/skhpp/permintaan-foto/{photoRequest}/foto-ulang', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'requestAgain'])->name('skhpp.photo-requests.again');
    Route::post('/skhpp/permintaan-foto/{photoRequest}/foto',[\App\Http\Controllers\SkhppPhotoRequestController::class, 'upload'])->name('skhpp.photo-requests.upload');
    Route::get('/skhpp/permintaan-foto/{photoRequest}/foto/{nomor}', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'foto'])->where('nomor', '[12]')->name('skhpp.photo-requests.foto');
    Route::delete('/skhpp/permintaan-foto/{photoRequest}', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'destroy'])->name('skhpp.photo-requests.destroy');
    Route::post('/skhpp', [SkhppController::class, 'store'])->name('skhpp.store');
    Route::get('/skhpp/{id}', [SkhppController::class, 'show'])->name('skhpp.show');
    Route::get('/skhpp/{id}/foto/{nomor}', [SkhppController::class, 'foto'])->whereNumber('id')->where('nomor', '[12]')->name('skhpp.foto');
    // Nomor WhatsApp pemohon dan kirim posisi berkas (tracking)
    Route::get('/skhpp/{skhpp}/wa', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'nomorWaSkhpp'])->whereNumber('skhpp')->name('skhpp.wa');
    Route::post('/skhpp/{skhpp}/wa', [\App\Http\Controllers\SkhppPhotoRequestController::class, 'kirimWaSkhpp'])->whereNumber('skhpp')->middleware('throttle:10,1')->name('skhpp.wa.kirim');
    Route::get('/skhpp/{id}/export-pdf', [SkhppController::class, 'exportPdf'])->name('skhpp.export-pdf');
    Route::get('/skhpp/{id}/export-docx', [SkhppController::class, 'exportDocx'])->name('skhpp.export-docx');
    Route::get('/skhpp/{id}/edit', [SkhppController::class, 'edit'])->name('skhpp.edit');
    Route::post('/skhpp/{id}/update', [SkhppController::class, 'update'])->name('skhpp.update');
    Route::post('/skhpp/{id}/approve', [SkhppController::class, 'approve'])->name('skhpp.approve');
    Route::post('/skhpp/{id}/reject', [SkhppController::class, 'reject'])->name('skhpp.reject');
    // TTD manual: ajukan (booking nomor) → cetak & tanda tangan basah → unggah hasil
    Route::post('/skhpp/{id}/ttd-manual', [SkhppController::class, 'ajukanTtdManual'])->name('skhpp.ttd-manual');
    Route::post('/skhpp/{id}/ttd-manual/unggah', [SkhppController::class, 'unggahTtdManual'])->name('skhpp.ttd-manual.unggah');
    Route::get('/skhpp/{id}/ttd-manual/berkas', [SkhppController::class, 'berkasTtdManual'])->name('skhpp.ttd-manual.berkas');
    Route::delete('/skhpp/{id}', [SkhppController::class, 'destroy'])->name('skhpp.destroy');

    // System In-App Bell Notifications Routes
    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/api/notifications', [\App\Http\Controllers\NotificationController::class, 'getNotifications'])->name('notifications.api');
    Route::post('/notifications/{id}/read', [\App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
    Route::delete('/notifications/{id}', [\App\Http\Controllers\NotificationController::class, 'destroy'])->name('notifications.destroy');

    // Modul Pencarian Global Cepat (Command Palette) & Jejak Audit
    Route::get('/api/global-search', [\App\Http\Controllers\GlobalSearchController::class, 'search'])->name('api.global-search');
    Route::get('/api/audit-trail', [\App\Http\Controllers\AuditTrailController::class, 'getTrail'])->name('api.audit-trail');
    Route::get('/api/ping', fn() => response()->json(['status' => 'pong', 'timestamp' => time()]))->name('api.ping');
});


// =========================================================================
// JALUR VERIFIKASI PUBLIK TTE BERKAS DINAS LAINNYA (DEDICATED CONTROLLER & VUE)
// =========================================================================
Route::get('/verify-doc/{code}', [DocVerificationController::class, 'verify'])->name('doc.verify');
Route::get('/verify-berkas/{code}', [DocVerificationController::class, 'verify'])->name('berkas.verify');
Route::get('/verify-signature/{code}', [DocVerificationController::class, 'verify'])->name('signature.verify');
Route::get('/verify/{code}', [DocVerificationController::class, 'verifyGeneral'])->name('general.verify');
// Jalur Verifikasi Publik QR Code Scan TTD Komandan SKHPP
Route::get('/verify-skhpp/{code}', [SkhppController::class, 'verify'])->name('skhpp.verify');
// Unggah pas foto SKHPP oleh pemohon lewat QR/link sekali pakai (tanpa login)
Route::get('/foto-skhpp/{token}', [\App\Http\Controllers\SkhppFotoPemohonController::class, 'show'])->middleware('pemohon.lama:foto')->name('foto-skhpp.show');
Route::post('/foto-skhpp/{token}', [\App\Http\Controllers\SkhppFotoPemohonController::class, 'store'])->middleware(['pemohon.lama', 'throttle:20,1'])->name('foto-skhpp.store');

// =====================================================================
// SULTAN CONFIG: GATEWAY OPEN API PENERIMA BERKAS FISIK LINTAS VPS (BEARER TOKEN)
// =====================================================================
Route::post('/api/v1/pess/receive-submission', [PESSReceiverController::class, 'receive']);

require __DIR__.'/auth.php';

// =====================================================================
// SISINDEN MOBILE API (/api/mobile/*) — lihat routes/mobile_api.php
// Seluruh endpoint data mewajibkan token Sanctum + permission (v1.1.0).
// =====================================================================
require __DIR__.'/mobile_api.php';

// =====================================================================
// JALUR MEMBACA SYSTEM LOG LARAVEL (/admin/laravel-logs) — KHUSUS ADMIN
// Sebelumnya rute ini publik dan dapat dibaca siapa pun.
// =====================================================================
Route::get('/admin/laravel-logs', function () {
    $logFile = storage_path('logs/laravel.log');
    if (!file_exists($logFile)) {
        return response("File log laravel.log belum tersedia.", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
    $lines = array_slice(explode("\n", (string) file_get_contents($logFile)), -300);
    return response(implode("\n", $lines), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
})->middleware(['auth', 'role:admin'])->name('admin.laravel-logs');
