<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;

/**
 * Alamat ADMINTEL (aplikasi pemohon). Diatur Admin di Pengaturan -> Integrasi API; bila belum pernah diatur di sana,
 * dipakai ADMINTEL_URL dari .env. Kosong = halaman pemohon lama di SINDEN tetap dipakai.
 */
class Admintel
{
    public const KEY = 'admintel_url';

    public static function url(): string
    {
        // Baris yang ada tetapi kosong berarti sengaja dimatikan Admin, jadi tidak kembali ke .env.
        $baris = rescue(fn () => Setting::where('key', self::KEY)->first(), null, false);

        return $baris ? (string) $baris->value : (string) config('services.admintel.url');
    }

    public static function simpan(string $url): void
    {
        Setting::updateOrCreate(['key' => self::KEY], ['value' => $url]);
    }

    /** Alamat harus https://domain saja, dan bukan SINDEN sendiri (halaman lama akan berputar dialihkan). */
    public static function masalahAlamat(string $url, string $hostSinden): ?string
    {
        $b = parse_url($url);
        if (!$b || empty($b['host']) || array_diff(array_keys($b), ['scheme', 'host', 'port'])) {
            return 'Isi alamat utamanya saja, contoh: https://admintelv.my.id';
        }
        if (strtolower($b['scheme'] ?? '') !== 'https') {
            return 'Alamat ADMINTEL wajib memakai https://';
        }
        $sendiri = array_map('strtolower', array_filter([$hostSinden, parse_url((string) config('app.url'), PHP_URL_HOST)]));
        if (in_array(strtolower($b['host']), $sendiri, true)) {
            return 'Ini alamat SISINDEN. Isi alamat ADMINTEL.';
        }

        return null;
    }

    /** null bila ADMINTEL menjawab di /up; selain itu alasan singkatnya. */
    public static function masalahSambungan(string $url): ?string
    {
        if ($masalah = ApiWebhooks::urlProblem($url)) {
            return str_replace('URL webhook', 'Alamat ini', $masalah);
        }
        try {
            $jawab = Http::timeout(8)->connectTimeout(5)->withoutRedirecting()->get("{$url}/up");
        } catch (\Throwable) {
            return 'ADMINTEL tidak bisa dihubungi dari server SISINDEN.';
        }

        return $jawab->successful() ? null : "ADMINTEL menjawab HTTP {$jawab->status()}.";
    }
}
