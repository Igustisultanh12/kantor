<?php

namespace App\Support;

use App\Models\ScSubmission;
use App\Models\Skhpp;

/**
 * Sidik jari nomor identitas pemohon (NIK/NRP/NIP/NIM) untuk pencarian dari ADMINTEL.
 *
 * Memakai HMAC-SHA256 berkunci, bukan SHA-256 polos: ruang nomor NIK/NRP kecil sehingga hash tanpa kunci
 * bisa ditebak seluruhnya bila database bocor.
 */
class IdentitasPemohon
{
    private const MIN_PANJANG = 4;

    /** NIM boleh berhuruf; NRP/NIP/NIK hanya angkanya yang dipakai ("22608/P" = "22608"). */
    public static function normal(?string $nomor, ?string $jenis): ?string
    {
        $n = strtoupper((string) $jenis) === 'NIM' ? self::hurufAngka($nomor) : self::angka($nomor);

        return strlen($n) >= self::MIN_PANJANG ? $n : null;
    }

    public static function hash(?string $nomor, ?string $jenis): ?string
    {
        $n = self::normal($nomor, $jenis);

        return $n === null ? null : self::sidik($n);
    }

    /**
     * Hash yang mungkin untuk nomor ketikan pemohon (jenisnya tidak ditanyakan).
     *
     * @return list<string>
     */
    public static function kandidat(string $nomor): array
    {
        $bentuk = array_filter([self::hurufAngka($nomor), self::angka($nomor)], fn ($n) => strlen($n) >= self::MIN_PANJANG);

        return array_values(array_map(self::sidik(...), array_unique($bentuk)));
    }

    public static function dariSkhpp(Skhpp $s): ?string
    {
        $jenis = $s->jenisIdentitasNaskah();

        return self::hash(self::nomorSkhpp($s), $jenis);
    }

    /** Nomor identitas saja, tanpa pangkat (NRP/NIP tersimpan menyatu dengan pangkat). */
    public static function nomorSkhpp(Skhpp $s): ?string
    {
        if (!in_array($s->jenisIdentitasNaskah(), ['NRP', 'NIP'], true)) {
            return $s->nik;
        }
        $teks = (string) $s->pangkat_korps_nrp;
        if (preg_match('/\b(?:NRP|NIP)\b[.:]?\s*(.+)$/i', $teks, $m)) {
            return $m[1];
        }

        return preg_match('/\d{4,}/', $teks, $m) ? $m[0] : null;
    }

    public static function dariSc(ScSubmission $s): ?string
    {
        return self::hash($s->identifier_number, $s->identifier_type);
    }

    /** "3515081205640009" -> "************0009" */
    public static function samarkan(?string $nomor): string
    {
        $n = self::hurufAngka($nomor);

        return $n === '' ? '-' : str_repeat('*', max(0, strlen($n) - 4)) . substr($n, -4);
    }

    public static function sidik(string $nilai): string
    {
        $kunci = (string) config('services.admintel.identitas_key');
        if ($kunci === '') {
            $kunci = hash_hmac('sha256', 'identitas-pemohon-v1', (string) config('app.key'));
        }

        return hash_hmac('sha256', $nilai, $kunci);
    }

    private static function angka(?string $nomor): string
    {
        return (string) preg_replace('/\D/', '', (string) $nomor);
    }

    private static function hurufAngka(?string $nomor): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $nomor));
    }
}
