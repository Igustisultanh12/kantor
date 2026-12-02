<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Identitas Komandan Detasemen Intelijen Kodaeral V (nama, pangkat, NRP) untuk seluruh naskah & halaman.
 * Disimpan sebagai riwayat di settings 'komandan_riwayat' (JSON) agar naskah lama tetap memakai
 * Komandan yang menjabat pada tanggal naskahnya. Diubah Admin lewat Pengaturan (kata sandi + OTP WhatsApp).
 */
class Komandan
{
    public const KEY = 'komandan_riwayat';

    /** Komandan sebelum riwayat pertama dicatat (sebelumnya tertulis mati di naskah). */
    public const BAWAAN = ['nama' => 'Hari Bagio Wijayanto, M.Tr.Opsla.', 'pangkat' => 'Kolonel Laut (E)', 'nrp' => '16085/P', 'mulai' => null];

    /** @return array<int, array{nama: string, pangkat: string, nrp: string, mulai: string}> urut dari yang terlama. */
    public static function riwayat(): array
    {
        // Disimpan di container (sekali baca per request, segar lagi di request/tes berikutnya).
        if (!app()->bound(self::KEY)) {
            $data = json_decode((string) Setting::where('key', self::KEY)->value('value'), true);
            $data = is_array($data) ? array_values(array_filter($data, fn ($r) => !empty($r['nama']) && !empty($r['mulai']))) : [];
            usort($data, fn ($a, $b) => strcmp($a['mulai'], $b['mulai']));
            app()->instance(self::KEY, $data);
        }
        return app(self::KEY);
    }

    /** Sudah pernah diatur Admin? (belum = pemanggil lama boleh memakai sumber lamanya). */
    public static function diatur(): bool
    {
        return self::riwayat() !== [];
    }

    /** Komandan yang menjabat pada tanggal tertentu (null = hari ini). */
    public static function pada($tanggal = null): array
    {
        $tgl = $tanggal ? \Illuminate\Support\Carbon::parse($tanggal)->toDateString() : now()->toDateString();
        $hasil = self::BAWAAN;
        foreach (self::riwayat() as $r) {
            if ($r['mulai'] <= $tgl) {
                $hasil = $r;
            }
        }
        $hasil['pangkat_nrp'] = trim("{$hasil['pangkat']} NRP {$hasil['nrp']}");
        return $hasil;
    }

    /** Catat Komandan baru yang berlaku mulai tanggal tertentu (tanggal sama = menimpa entri itu). */
    public static function simpan(string $nama, string $pangkat, string $nrp, string $mulai, ?string $oleh = null): void
    {
        $riwayat = array_values(array_filter(self::riwayat(), fn ($r) => $r['mulai'] !== $mulai));
        $riwayat[] = [
            'nama' => trim($nama), 'pangkat' => trim($pangkat), 'nrp' => trim($nrp), 'mulai' => $mulai,
            'diubah_oleh' => $oleh, 'diubah_pada' => now()->toDateTimeString(),
        ];
        Setting::updateOrCreate(['key' => self::KEY], ['value' => json_encode($riwayat, JSON_UNESCAPED_UNICODE)]);
        app()->forgetInstance(self::KEY);
    }
}
