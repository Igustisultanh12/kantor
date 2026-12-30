<?php

namespace App\Support;

use App\Models\SkhppPhotoRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Mencari siapa pemilik sebuah nomor WhatsApp dari data yang ada di SINDEN. */
class PemilikNomorWa
{
    /** [tabel, kolom nomor, kolom nama, kolom pangkat, keterangan] */
    private const SUMBER = [
        ['users', 'phone', 'name', 'pangkat', 'Pengguna SINDEN'],
        ['personnels', 'phone', 'name', 'pangkat', 'Data personel'],
        ['sc_submissions', 'phone', 'nama', 'pangkat_korps', 'Pemohon SC'],
        ['applicants', 'no_wa', 'nama_lengkap', null, 'Pemohon PESS'],
        ['backup_share_guests', 'whatsapp', 'nama', 'pangkat', 'Tamu folder berbagi'],
    ];

    /** @return array<int, array{nama: string, sebagai: string}> kosong bila nomor tidak dikenal */
    public static function cari(?string $nomor): array
    {
        $inti = self::inti($nomor);
        if (strlen($inti) < 7) {
            return [];
        }

        $hasil = [];
        foreach (self::SUMBER as [$tabel, $kolom, $nama, $pangkat, $sebagai]) {
            if (!Schema::hasTable($tabel)) {
                continue;
            }
            // Nomor tersimpan terenkripsi, jadi tidak bisa dicari lewat SQL.
            // shortcut: membuka semua nomor di tabel; tambah kolom hash nomor bila isinya sudah puluhan ribu.
            foreach (DB::table($tabel)->whereNotNull($kolom)->orderByDesc('id')->select(array_filter(['id', $kolom, $nama, $pangkat]))->cursor() as $b) {
                if (self::inti(self::buka($b->{$kolom})) === $inti) {
                    $hasil[] = ['nama' => trim(($pangkat ? self::buka($b->{$pangkat}) . ' ' : '') . self::buka($b->{$nama})), 'sebagai' => $sebagai];
                }
            }
        }

        // Nomor pemohon SKHPP terenkripsi, jadi tidak bisa dicari lewat SQL.
        // shortcut: hanya 1000 permintaan terbaru yang diperiksa; tambah kolom hash nomor bila datanya jauh lebih banyak.
        if (Schema::hasTable('skhpp_photo_requests') && Schema::hasColumn('skhpp_photo_requests', 'no_wa')) {
            foreach (SkhppPhotoRequest::whereNotNull('no_wa')->latest('id')->limit(1000)->get(['id', 'nama', 'no_wa']) as $r) {
                if (self::inti(rescue(fn () => $r->no_wa, null, false)) === $inti) {
                    $hasil[] = ['nama' => trim((string) $r->nama), 'sebagai' => 'Pemohon SKHPP'];
                }
            }
        }

        return collect($hasil)->filter(fn ($h) => $h['nama'] !== '')
            ->unique(fn ($h) => mb_strtolower($h['nama']) . '|' . $h['sebagai'])->values()->all();
    }

    /**
     * Kebalikan cari(): nomor (bentuk 62...) milik orang yang nama / pangkatnya memuat semua kata yang dicari.
     *
     * @return array<int, string>
     */
    public static function nomorDari(string $nama): array
    {
        $kata = preg_split('/\s+/', trim($nama), -1, PREG_SPLIT_NO_EMPTY);
        if (!$kata) {
            return [];
        }
        $cocok = function ($q, array $kolom) use ($kata) {
            foreach ($kata as $k) {
                $like = '%' . addcslashes($k, '%_\\') . '%';
                $q->where(function ($w) use ($kolom, $like) {
                    foreach ($kolom as $c) {
                        $w->orWhere($c, 'like', $like);
                    }
                });
            }
            return $q->orderByDesc('id')->limit(500);
        };

        $nomor = collect();
        foreach (self::SUMBER as [$tabel, $kolom, $kolomNama, $pangkat]) {
            if (Schema::hasTable($tabel)) {
                // Nama pengguna terenkripsi, jadi kata yang dicari dicocokkan di sini, bukan lewat SQL.
                foreach (DB::table($tabel)->whereNotNull($kolom)->orderByDesc('id')->select(array_filter(['id', $kolom, $kolomNama, $pangkat]))->cursor() as $b) {
                    $teks = self::buka($b->{$kolomNama}) . "\n" . ($pangkat ? self::buka($b->{$pangkat}) : '');
                    if (collect($kata)->every(fn ($k) => mb_stripos($teks, $k) !== false)) {
                        $nomor->push(self::buka($b->{$kolom}));
                    }
                }
            }
        }
        if (Schema::hasTable('skhpp_photo_requests') && Schema::hasColumn('skhpp_photo_requests', 'no_wa')) {
            $nomor = $nomor->merge($cocok(SkhppPhotoRequest::whereNotNull('no_wa'), ['nama'])->get(['id', 'no_wa'])
                ->map(fn ($r) => rescue(fn () => $r->no_wa, null, false)));
        }

        return $nomor->map(fn ($n) => self::inti($n))->filter(fn ($n) => strlen($n) >= 7)
            ->unique()->map(fn ($n) => '62' . $n)->values()->all();
    }

    /** Satu nomor yang rusak tidak boleh menggagalkan seluruh pencarian. */
    private static function buka(mixed $nomor): ?string
    {
        return rescue(fn () => \App\Casts\Rahasia::buka($nomor), null, false);
    }

    /** Nomor tanpa awalan 0 / 62 dan tanda baca. */
    private static function inti(?string $nomor): string
    {
        return preg_replace('/^(62|0)+/', '', preg_replace('/\D/', '', (string) $nomor));
    }
}
