<?php

use App\Casts\Rahasia;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Kolom yang akan berisi teks terenkripsi harus bertipe teks (dulu date / varchar pendek / json). Isinya tidak diubah. */
return new class extends Migration
{
    private const KOLOM = [
        'users' => ['phone' => 'text', 'birth_date' => 'text'],
        'personnels' => ['phone' => 'text', 'birth_date' => 'text'],
        'skhpps' => ['nik' => 'text', 'tanggal_lahir' => 'text'],
        'sc_submissions' => ['identifier_number' => 'text', 'tanggal_lahir' => 'text', 'phone' => 'text'],
        'applicants' => ['nomor_identitas' => 'text', 'no_wa' => 'text'],
        'submissions' => ['answers_json' => 'longText'],
        'soldier_violations' => ['case_description' => 'longText', 'case_development' => 'longText', 'lampiran_berkas' => 'longText'],
        'backup_share_guests' => ['whatsapp' => 'text'],
        'backup_share_access_logs' => ['whatsapp' => 'text'],
    ];

    private const TANGGAL = ['users' => 'birth_date', 'personnels' => 'birth_date', 'skhpps' => 'tanggal_lahir', 'sc_submissions' => 'tanggal_lahir'];

    public function up(): void
    {
        foreach (self::KOLOM as $tabel => $kolom) {
            if (!Schema::hasTable($tabel)) {
                continue;
            }
            $kolom = array_filter($kolom, fn ($k) => Schema::hasColumn($tabel, $k), ARRAY_FILTER_USE_KEY);
            // Indeks tidak berguna untuk teks terenkripsi, dan MySQL menolak indeks penuh pada kolom TEXT.
            foreach (Schema::getIndexes($tabel) as $indeks) {
                if (count($indeks['columns']) === 1 && isset($kolom[$indeks['columns'][0]])) {
                    Schema::table($tabel, fn (Blueprint $t) => $indeks['unique'] ? $t->dropUnique($indeks['name']) : $t->dropIndex($indeks['name']));
                }
            }
            Schema::table($tabel, function (Blueprint $t) use ($kolom) {
                foreach ($kolom as $nama => $tipe) {
                    $t->{$tipe}($nama)->nullable()->change();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TANGGAL as $tabel => $kolom) {
            if (!Schema::hasTable($tabel) || !Schema::hasColumn($tabel, $kolom)) {
                continue;
            }
            if (Rahasia::terkunci(DB::table($tabel)->where($kolom, 'like', 'eyJpdiI6%')->value($kolom))) {
                throw new RuntimeException('Data masih terenkripsi. Jalankan dulu: php artisan data:enkripsi --balik --simpan');
            }
            Schema::table($tabel, fn (Blueprint $t) => $t->date($kolom)->nullable()->change());
        }
    }
};
