<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom untuk ADMINTEL: pencarian pemohon lewat hash nomor identitas + tanggal lahir, dan hasil tinjauan pemohon.
 * Hanya menambah kolom. Setelah migrasi jalankan: php artisan pemohon:isi-identitas --simpan
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->tambah('skhpp_photo_requests', [
            'jenis_identitas' => fn (Blueprint $t) => $t->string('jenis_identitas', 5)->nullable(),
            'nomor_identitas' => fn (Blueprint $t) => $t->text('nomor_identitas')->nullable(), // terenkripsi
            'tanggal_lahir' => fn (Blueprint $t) => $t->text('tanggal_lahir')->nullable(), // terenkripsi
            'identitas_hash' => fn (Blueprint $t) => $t->string('identitas_hash', 64)->nullable()->index(),
            'no_wa' => fn (Blueprint $t) => $t->text('no_wa')->nullable(), // terenkripsi
            'wa_status' => fn (Blueprint $t) => $t->string('wa_status', 15)->nullable(), // mengirim | terkirim | tidak_pasti | gagal
            'wa_at' => fn (Blueprint $t) => $t->timestamp('wa_at')->nullable(),
        ]);
        $this->tambah('skhpps', [
            'identitas_hash' => fn (Blueprint $t) => $t->string('identitas_hash', 64)->nullable()->index(),
            'tinjauan_status' => fn (Blueprint $t) => $t->string('tinjauan_status', 10)->nullable(), // benar | koreksi
            'tinjauan_catatan' => fn (Blueprint $t) => $t->text('tinjauan_catatan')->nullable(),
            'tinjauan_at' => fn (Blueprint $t) => $t->timestamp('tinjauan_at')->nullable(),
        ]);
        $this->tambah('sc_submissions', [
            'tanggal_lahir' => fn (Blueprint $t) => $t->date('tanggal_lahir')->nullable(),
            'identitas_hash' => fn (Blueprint $t) => $t->string('identitas_hash', 64)->nullable()->index(),
        ]);
    }

    public function down(): void
    {
        foreach ([
            'skhpp_photo_requests' => ['jenis_identitas', 'nomor_identitas', 'tanggal_lahir', 'identitas_hash', 'no_wa', 'wa_status', 'wa_at'],
            'skhpps' => ['identitas_hash', 'tinjauan_status', 'tinjauan_catatan', 'tinjauan_at'],
            'sc_submissions' => ['tanggal_lahir', 'identitas_hash'],
        ] as $tabel => $kolom) {
            if (Schema::hasTable($tabel)) {
                Schema::table($tabel, function (Blueprint $t) use ($kolom) {
                    $t->dropIndex(['identitas_hash']);
                    $t->dropColumn($kolom);
                });
            }
        }
    }

    /** @param array<string, \Closure> $kolom */
    private function tambah(string $tabel, array $kolom): void
    {
        // sc_submissions bisa dibuat belakangan oleh ScSubmission::ensureSchema().
        if (!Schema::hasTable($tabel)) {
            return;
        }
        foreach ($kolom as $nama => $buat) {
            if (!Schema::hasColumn($tabel, $nama)) {
                Schema::table($tabel, fn (Blueprint $t) => $buat($t));
            }
        }
    }
};
