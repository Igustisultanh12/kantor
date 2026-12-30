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
            // Nomor di tabel bisa ditulis 0812-3456 789 atau +62812...; samakan dulu sebelum dibandingkan.
            $polos = "REPLACE(REPLACE(REPLACE(REPLACE({$kolom}, ' ', ''), '-', ''), '.', ''), '+', '')";
            $baris = DB::table($tabel)->whereRaw("{$polos} LIKE ?", ['%' . $inti])->orderByDesc('id')->limit(20)->get();
            foreach ($baris as $b) {
                if (self::inti($b->{$kolom}) === $inti) {
                    $hasil[] = ['nama' => trim(($pangkat ? ($b->{$pangkat} ?? '') . ' ' : '') . $b->{$nama}), 'sebagai' => $sebagai];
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

    /** Nomor tanpa awalan 0 / 62 dan tanda baca. */
    private static function inti(?string $nomor): string
    {
        return preg_replace('/^(62|0)+/', '', preg_replace('/\D/', '', (string) $nomor));
    }
}
