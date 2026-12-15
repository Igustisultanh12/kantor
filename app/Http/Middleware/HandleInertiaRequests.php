<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Illuminate\Support\Facades\Redirect;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // --- STATUS PERANGKAT (MOBILE DETECTION) ---
        $userAgent = $request->header('User-Agent');
        $isMobile = preg_match('/(android|bb\d+|meego).+mobile|avantgo|bada\/|blackberry|blazer|compal|elaine|fennec|hiptop|iemobile|ip(hone|od)|iris|kindle|lge |maemo|midp|mmp|mobile.+firefox|netfront|opera m(ob|in)i|palm( os)?|phone|p(ixi|re)\/|plucker|pocket|psp|series(4|6)0|symbian|treo|up\.(browser|link)|vodafone|wap|windows ce|xda|xiino/i', $userAgent);

        // --- TAMBAHAN: AMBIL DATA ARRAY SETTINGS UNTUK INDIKATOR FAVICON DI BLADE ---
        $settingsArray = Setting::pluck('value', 'key')->toArray();
        // Jangan pernah membagikan kredensial ke browser seluruh pengguna
        // (props ini terkirim ke setiap halaman, termasuk halaman login).
        $publicSettings = self::publicSettings($settingsArray);
        
        // Ambil favicon dari array, jika kosong fallback ke logo instansi (agency_logo)
        $faviconPath = $settingsArray['favicon'] ?? ($settingsArray['agency_logo'] ?? null);
        
        // Simpan ke session agar app.blade.php bisa mengambil stringnya langsung tanpa crash
        session(['app_favicon' => $faviconPath]);

        return [
            ...parent::share($request),
            
            // --- DATA PENGATURAN SISTEM ---
            'settings' => $publicSettings, // tanpa secret/sertifikat/token

            // --- STATUS PERANGKAT ---
            'isMobileDevice' => $isMobile,

            // --- PENTING: JALUR NOTIFIKASI (FLASH MESSAGES) ---
            // Digunakan oleh SweetAlert2 di Vue untuk memunculkan lapor aksi (Success/Error)
            'flash' => [
                'message' => fn () => $request->session()->get('message'),
                'success' => fn () => $request->session()->get('success'),
                'error'   => fn () => $request->session()->get('error'),
                'info'    => fn () => $request->session()->get('info'),
                'warning' => fn () => $request->session()->get('warning'),
                'token'   => fn () => $request->session()->get('token') ?? $request->session()->get('flash.token') ?? (is_array($request->session()->get('flash')) ? ($request->session()->get('flash')['token'] ?? null) : null),
                
                // --- KOORDINAT BARU: Menangkap Kode Akses untuk Dashboard Admin ---
                'generatedCode' => fn () => $request->session()->get('generatedCode'),
            ],

            // --- DATA OTENTIKASI KOMANDO ---
            'auth' => [
                'user' => $request->user() ? [
                    'id'         => $request->user()->id,
                    'name'       => $request->user()->name,
                    'email'      => $request->user()->email,
                    'avatar'     => $request->user()->avatar,
                    'avatar_url' => $request->user()->avatar ? asset('storage/' . $request->user()->avatar) : null,
                    'pangkat'    => $request->user()->pangkat,
                    'nrp'        => $request->user()->nrp,
                    'jabatan'    => $request->user()->jabatan ?? null, // untuk lanyard dashboard (kolom opsional)
                    'role'       => $request->user()->role, 
                    'is_active'  => $request->user()->is_active,
                    'can_access_mitra' => (bool)$request->user()->can_access_mitra,
                    'can_access_technical_cash' => (bool)$request->user()->can_access_technical_cash,
                    'can_manage_koperasi' => (bool)$request->user()->can_manage_koperasi,
                    'can_access_ibu_beti' => (bool)$request->user()->can_access_ibu_beti,
                    'can_access_cash' => \App\Support\MobileAccess::canAccessCash($request->user()),
                    'can_view_commander_account' => \App\Support\MobileAccess::canViewCommanderAccount($request->user()),
                    'is_developer' => \App\Support\MobileAccess::isDeveloper($request->user()),
                    'mfa_enabled' => (bool) $request->user()->mfa_enabled,
                    'has_phone' => filled($request->user()->phone),
                    'is_pasops' => \App\Support\MobileAccess::isPasops($request->user()),
                    'is_sp_jaga_admin' => \App\Support\MobileAccess::isSpJagaAdmin($request->user()),
                    'google_id'     => $request->user()->google_id ?? null,
                    'google_email'  => $request->user()->google_email ?? null,
                    'google_avatar' => $request->user()->google_avatar ?? null,
                    // Penanda khusus untuk deteksi Admin/Sultan di sisi Frontend
                    'is_commander' => \App\Support\MobileAccess::isSuperAdmin($request->user()),
                ] : null,
            ],

            // --- BADGE AGENDA SURAT: surat menunggu disposisi (Komandan) / disposisi yang belum selesai (jabatan tujuan) ---
            'agenda_badge' => fn () => self::agendaBadge($request->user()),

            // --- BADGE CHAT PEMOHON (ADMINTEL): percakapan yang belum dibaca petugas ---
            'chat_pemohon_badge' => fn () => \App\Models\ChatPemohon::bolehMembalas($request->user())
                ? (int) rescue(fn () => \App\Models\ChatPemohon::where('belum_dibaca', '>', 0)->count(), 0, false) : 0,

            // --- CSRF TOKEN (Cadangan untuk request manual) ---
            'csrf_token' => csrf_token(),
        ];
    }

    private static function agendaBadge($user): int
    {
        if (!$user) {
            return 0;
        }
        try {
            if (\App\Support\MobileAccess::isKomandan($user)) {
                return \App\Models\Letter::whereIn('type', \App\Models\Letter::TIPE_DISPOSISI)->where('disposition_status', \App\Models\Letter::DISPOSISI_MENUNGGU)->count();
            }
            $role = \App\Support\MobileAccess::normalizedRole($user);
            if (!array_key_exists($role, \App\Support\AgendaSurat::JABATAN_TUJUAN)) {
                return 0;
            }
            return \App\Models\LetterDispositionTarget::where('role', $role)->where('status', '!=', 'selesai')->count();
        } catch (\Throwable) {
            return 0; // migrasi disposisi belum dijalankan
        }
    }

    /** Kunci pengaturan yang bersifat rahasia dan tidak boleh dibagikan ke frontend. */
    public const SECRET_SETTING_KEYS = ['google_client_secret', 'agora_app_certificate', 'turnstile_secret_key', 'fcm_service_account', 'fcm_client_config', 'app_update_meta'];

    public static function publicSettings(array $settings): array
    {
        return array_filter($settings, function ($value, $key) {
            if (in_array($key, self::SECRET_SETTING_KEYS, true)) {
                return false;
            }
            return !preg_match('/(secret|password|certificate|private_key|api_key|_token)$/i', (string) $key);
        }, ARRAY_FILTER_USE_BOTH);
    }
}
