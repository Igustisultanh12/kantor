<?php

use App\Casts\Rahasia;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom Tracking SC, Agenda Surat, arsip surat, antrean TTD, dan notifikasi yang akan berisi teks terenkripsi diubah menjadi teks. Isinya tidak diubah di sini.
 * Nomor surat dibiarkan terbaca: indeks uniknya mencegah nomor kembar. */
return new class extends Migration
{
    private const KOLOM = [
        'sc_submissions' => ['nama', 'pangkat_korps', 'jabatan', 'kesatuan', 'keperluan', 'catatan_petugas', 'taken_by'],
        'letter_logs' => ['subject', 'recipient'],
        'letters' => ['subject', 'issuer'],
        'signature_requests' => ['subject', 'document_title', 'person_name', 'pangkat_nrp', 'jabatan', 'peruntukan', 'note'],
        'app_notifications' => ['message'],
    ];

    public function up(): void
    {
        foreach (self::KOLOM as $tabel => $kolom) {
            if (!Schema::hasTable($tabel)) {
                continue;
            }
            $kolom = array_filter($kolom, fn ($k) => Schema::hasColumn($tabel, $k));
            foreach (Schema::getIndexes($tabel) as $i) {
                if (!$i['primary'] && array_intersect($i['columns'], $kolom)) {
                    Schema::table($tabel, fn (Blueprint $t) => $i['unique'] ? $t->dropUnique($i['name']) : $t->dropIndex($i['name']));
                }
            }
            Schema::table($tabel, function (Blueprint $t) use ($kolom) {
                foreach ($kolom as $k) {
                    $t->text($k)->nullable()->change();
                }
            });
        }
    }

    /** Kode versi lama berjalan normal dengan kolom teks, jadi tipenya dibiarkan; yang wajib hanya isinya sudah dibuka. */
    public function down(): void
    {
        foreach (self::KOLOM as $tabel => $kolom) {
            foreach ($kolom as $k) {
                if (Schema::hasTable($tabel) && Schema::hasColumn($tabel, $k)
                    && Rahasia::terkunci(DB::table($tabel)->where($k, 'like', 'eyJpdiI6%')->value($k))) {
                    throw new RuntimeException('Data masih terenkripsi. Jalankan dulu: php artisan data:enkripsi --balik --simpan');
                }
            }
        }
    }
};
