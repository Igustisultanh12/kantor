<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http; // PERBAIKAN: Impor Http Facade agar getWaStatus() berfungsi

class SettingController extends Controller
{
    public function index()
    {
        // Mengambil semua pengaturan dan mengubahnya menjadi format Key-Value
        $settings = Setting::pluck('value', 'key')->toArray();
        // Secret Turnstile tidak pernah dikirim ke browser; cukup status tersimpan/tidak.
        $settings['turnstile_secret_set'] = !empty($settings['turnstile_secret_key']) || filled(config('services.turnstile.secret_key'));
        unset($settings['turnstile_secret_key']);
        // Google client secret & sertifikat Agora juga tidak dikirim ke browser (audit K02).
        foreach (\App\Support\SecretSetting::KEYS as $secretKey) {
            $settings[$secretKey . '_set'] = \App\Support\SecretSetting::isSet($secretKey);
            unset($settings[$secretKey]);
        }
        // Firebase: service account (rahasia) tidak pernah dikirim ke browser.
        $settings['fcm_service_account_project'] = \App\Support\PushNotifier::serviceAccountProject();
        $settings['fcm_client_project'] = \App\Support\PushNotifier::clientConfig()['project_id'] ?? null;
        $settings['fcm_ready'] = \App\Support\PushNotifier::enabled();
        unset($settings['fcm_service_account'], $settings['fcm_client_config']);
        $settings['turnstile_site_key'] = $settings['turnstile_site_key'] ?? \App\Support\Turnstile::siteKey();
        // Pembaruan aplikasi Android (APK yang diunggah Admin).
        unset($settings[\App\Support\AppRelease::KEY]);
        $settings['app_update'] = \App\Support\AppRelease::adminSummary();
        $settings['app_update_limit'] = \App\Http\Controllers\AppUpdateController::uploadLimitBytes();
        return Inertia::render('Settings/Index', [
            'settings' => $settings,
            'komandan' => [
                'sekarang' => \App\Support\Komandan::pada(),
                'riwayat' => array_reverse(\App\Support\Komandan::riwayat()),
                'terbuka' => \App\Support\KomandanOtp::terbuka(auth()->user()),
            ],
        ]);
    }

    public function update(Request $request)
    {
        // TAMBAHAN: Validasi untuk 'start_number' dan 'favicon' tanpa menghapus yang lama
        $request->validate([
            'agency_name' => 'required|string|max:255',
            'copyright' => 'required|string',
            'start_number' => 'required|integer|min:1', // Tambahan validasi nomor urut surat
            'wa_notifications_enabled' => 'nullable|in:0,1',
            'google_client_id' => 'nullable|string|max:500',
            'google_client_secret' => 'nullable|string|max:500',
            'google_login_enabled' => 'nullable|in:0,1',
            'agora_app_id' => 'nullable|string|max:100',
            'agora_app_certificate' => 'nullable|string|max:100',
            'turnstile_enabled' => 'nullable|in:0,1',
            'turnstile_site_key' => 'nullable|string|max:255',
            'turnstile_secret_key' => 'nullable|string|max:255',
            'fcm_enabled' => 'nullable|in:0,1',
            'fcm_google_services' => 'nullable|string|max:20000',
            'fcm_service_account' => 'nullable|string|max:20000',
            'logo' => 'nullable|image|max:2048', 
            'login_background' => 'nullable|image|max:5120', // Background login (Maks 5MB)
            'signature_file' => 'nullable|image|mimes:png|max:2048', // Validasi khusus PNG
            'favicon' => 'nullable|image|mimes:ico,png,jpg,jpeg|max:1024', // Tambahan validasi favicon (Maks 1MB)
            // Tampilan web: latar & efek kaca (dibaca AuthenticatedLayout lewat props settings)
            'ui_bg_style' => 'nullable|in:aurora,polos,gambar',
            'ui_bg_animated' => 'nullable|in:0,1',
            'ui_bg_blur' => 'nullable|integer|min:0|max:40',
            'ui_glass_blur' => 'nullable|integer|min:0|max:40',
            'ui_glass_opacity' => 'nullable|integer|min:20|max:100',
            'ui_motion_enabled' => 'nullable|in:0,1',
            'ui_nova' => 'nullable|in:0,1', // Tampilan Nova (PRD redesign); bisa ditimpa per perangkat via ?nova=
            'ui_background' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'ui_background_clear' => 'nullable|boolean',
        ]);

        // 1. Update pengaturan teks & integrasi (agency_name, copyright, google oauth, mobile api, wa, agora)
        $textFields = [
            'agency_name', 'copyright', 'start_number', 'wa_notifications_enabled', 
            'mobile_api_base_url', 'mobile_apk_download_url', 'mobile_api_status', 'mobile_min_version',
            'mobile_theme_mode', 'mobile_primary_color', 'mobile_accent_color', 'mobile_card_radius',
            'mobile_show_balance_card', 'mobile_show_summary_trio', 'mobile_show_quick_actions',
            'google_client_id', 'google_login_enabled',
            'agora_app_id',
            'turnstile_enabled', 'turnstile_site_key', 'fcm_enabled',
            'ui_bg_style', 'ui_bg_animated', 'ui_bg_blur', 'ui_glass_blur', 'ui_glass_opacity', 'ui_motion_enabled',
            'ui_nova',
        ];
        foreach ($request->only($textFields) as $key => $value) {
            if ($value !== null) {
                Setting::updateOrCreate(['key' => $key], ['value' => (string)$value]);
            }
        }

        // Google client secret & sertifikat Agora disimpan terenkripsi; kolom kosong = tidak diubah (audit K02).
        foreach (\App\Support\SecretSetting::KEYS as $secretKey) {
            if (filled($request->input($secretKey))) {
                \App\Support\SecretSetting::put($secretKey, (string) $request->input($secretKey));
            }
        }

        // Secret key Turnstile disimpan terenkripsi; kolom kosong = tidak diubah.
        if (filled($request->input('turnstile_secret_key'))) {
            try {
                \App\Support\Turnstile::storeSecret(trim((string) $request->input('turnstile_secret_key')));
            } catch (\Illuminate\Database\QueryException $e) {
                // Biasanya karena migrasi kolom settings.value (TEXT) belum dijalankan.
                \Illuminate\Support\Facades\Log::error('[SETTINGS] Gagal menyimpan secret Turnstile: kolom settings.value terlalu pendek? Jalankan php artisan migrate.');
                return back()->with('error', 'Secret key Turnstile belum tersimpan: database belum diperbarui. Jalankan "php artisan migrate --force" di server lalu simpan ulang.');
            }
        }
        // Firebase Cloud Messaging (notifikasi push aplikasi Android).
        if (filled($request->input('fcm_google_services'))) {
            $cfg = \App\Support\PushNotifier::parseGoogleServices((string) $request->input('fcm_google_services'));
            if (is_string($cfg)) {
                return back()->with('error', $cfg);
            }
            Setting::updateOrCreate(['key' => 'fcm_client_config'], ['value' => json_encode($cfg)]);
        }
        if (filled($request->input('fcm_service_account'))) {
            $err = \App\Support\PushNotifier::storeServiceAccount((string) $request->input('fcm_service_account'));
            if ($err) {
                return back()->with('error', $err);
            }
        }
        if ($request->boolean('fcm_clear')) {
            Setting::whereIn('key', ['fcm_service_account', 'fcm_client_config'])->delete();
        }

        if ($request->boolean('turnstile_secret_clear')) {
            Setting::where('key', 'turnstile_secret_key')->delete();
        }

        // 2. Logika Update Logo Instansi
        if ($request->hasFile('logo')) {
            $oldLogo = Setting::where('key', 'agency_logo')->first();
            if ($oldLogo && $oldLogo->value) {
                Storage::disk('public')->delete($oldLogo->value);
            }

            $path = $request->file('logo')->store('agency', 'public');
            Setting::updateOrCreate(['key' => 'agency_logo'], ['value' => $path]);
        }

        // 2b. Logika Update Background Login
        if ($request->hasFile('login_background')) {
            $oldBg = Setting::where('key', 'login_background')->first();
            if ($oldBg && $oldBg->value) {
                Storage::disk('public')->delete($oldBg->value);
            }

            $path = $request->file('login_background')->store('backgrounds', 'public');
            Setting::updateOrCreate(['key' => 'login_background'], ['value' => $path]);
        }

        // 2c. Gambar latar aplikasi web (dipakai bila ui_bg_style = gambar)
        if ($request->boolean('ui_background_clear')) {
            $old = Setting::where('key', 'ui_background')->first();
            if ($old && $old->value) {
                Storage::disk('public')->delete($old->value);
            }
            Setting::where('key', 'ui_background')->delete();
        }
        if ($request->hasFile('ui_background')) {
            $old = Setting::where('key', 'ui_background')->first();
            if ($old && $old->value) {
                Storage::disk('public')->delete($old->value);
            }
            $path = $request->file('ui_background')->store('backgrounds', 'public');
            Setting::updateOrCreate(['key' => 'ui_background'], ['value' => $path]);
        }

        // 3. Logika Update Tanda Tangan Komandan (Fitur Baru)
        if ($request->hasFile('signature_file')) {
            // Kita simpan dengan nama tetap 'komandan_ttd.png' agar mudah dipanggil sistem
            \App\Support\BerkasRahasia::simpan($request->file('signature_file'), 'signatures', 'komandan_ttd.png');
            
            // Simpan path-nya ke database dengan key 'commander_signature'
            Setting::updateOrCreate(
                ['key' => 'commander_signature'], 
                ['value' => 'signatures/komandan_ttd.png']
            );
        }

        // 4. TAMBAHAN: Logika Update Favicon Web
        if ($request->hasFile('favicon')) {
            $oldFavicon = Setting::where('key', 'favicon')->first();
            if ($oldFavicon && $oldFavicon->value) {
                Storage::disk('public')->delete($oldFavicon->value);
            }

            $path = $request->file('favicon')->store('favicon', 'public');
            Setting::updateOrCreate(['key' => 'favicon'], ['value' => $path]);
        }

        return back()->with('success', 'Pengaturan, Logo, Background Login, Tanda Tangan, dan Favicon berhasil diperbarui!');
    }
    
    /*
       Identitas Komandan (nama, pangkat, NRP) dikunci gembok:
       1) kata sandi Admin -> OTP WhatsApp, 2) kode OTP -> gembok terbuka 10 menit, 3) simpan sekali lalu terkunci lagi.
    */
    public function komandanKirimOtp(Request $request)
    {
        $request->validate(['password' => 'required|current_password'], ['password.current_password' => 'Kata sandi tidak sesuai.']);

        $hasil = \App\Support\KomandanOtp::kirim($request->user());
        return response()->json($hasil, $hasil['ok'] ? 200 : 422);
    }

    public function komandanVerifikasiOtp(Request $request)
    {
        $request->validate(['kode' => 'required|digits:6']);

        $hasil = \App\Support\KomandanOtp::verifikasi($request->user(), $request->kode);
        return response()->json($hasil, $hasil['ok'] ? 200 : 422);
    }

    public function komandanKunci()
    {
        \App\Support\KomandanOtp::kunci();
        return back();
    }

    public function komandanUpdate(Request $request)
    {
        $user = $request->user();
        if (!\App\Support\KomandanOtp::terbuka($user)) {
            return back()->with('error', 'Gembok masih terkunci. Verifikasi kata sandi dan OTP WhatsApp terlebih dahulu.');
        }

        $data = $request->validate([
            'nama' => 'required|string|max:150',
            'pangkat' => 'required|string|max:100',
            'nrp' => 'required|string|max:50',
            'mulai' => 'required|date',
        ]);

        $lama = \App\Support\Komandan::pada($data['mulai']);
        \App\Support\Komandan::simpan($data['nama'], $data['pangkat'], $data['nrp'], \Illuminate\Support\Carbon::parse($data['mulai'])->toDateString(), $user->name);
        \App\Support\KomandanOtp::kunci();

        \App\Models\AuditLog::create([
            'user_id' => $user->id,
            'admin_name' => $user->name,
            'action' => 'UBAH_KOMANDAN',
            'target_personnel' => $data['nama'],
            'description' => "Mengubah identitas Komandan berlaku mulai {$data['mulai']}: {$lama['nama']} ({$lama['pangkat_nrp']}) menjadi {$data['nama']} ({$data['pangkat']} NRP {$data['nrp']})",
            'ip_address' => $request->ip(),
        ]);

        return back()->with('success', 'Identitas Komandan diperbarui. Gembok kembali terkunci.');
    }

    // app/Http/Controllers/Admin/SettingController.php
    public function getWaStatus()
    {
        try {
            // Panggil API Node.js yang kita buat tadi
            $response = Http::get('http://localhost:3000/status-wa');
            return $response->json();
        } catch (\Exception $e) {
            return ['status' => 'OFFLINE', 'qr' => null];
        }
    }
    
    public function updateStamp(Request $request)
    {
        $request->validate([
            'stamp_file' => 'required|image|mimes:png|max:2048', // Wajib PNG agar transparan
        ]);

        if ($request->hasFile('stamp_file')) {
            $path = \App\Support\BerkasRahasia::simpan($request->file('stamp_file'), 'settings');
            
            // Simpan ke database (mengasumsikan tabel settings dengan key-value)
            Setting::updateOrCreate(
                ['key' => 'commander_stamp'],
                ['value' => $path]
            );
        }

        return back()->with('success', 'Radar: Stempel berhasil diperbarui.');
    }
}