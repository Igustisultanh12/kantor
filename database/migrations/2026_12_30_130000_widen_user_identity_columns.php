<?php

use App\Casts\Rahasia;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Nama, pangkat, NRP, dan email pengguna akan berisi teks terenkripsi. Isinya tidak diubah di sini. */
return new class extends Migration
{
    private const KOLOM = ['name', 'pangkat', 'nrp', 'email', 'google_email'];

    public function up(): void
    {
        $kolom = array_values(array_filter(self::KOLOM, fn ($k) => Schema::hasColumn('users', $k)));
        // Indeks unik tidak berguna untuk teks terenkripsi; kembar dicegah App\Support\CekKeberadaan.
        foreach (Schema::getIndexes('users') as $i) {
            if (!$i['primary'] && array_intersect($i['columns'], $kolom)) {
                Schema::table('users', fn (Blueprint $t) => $i['unique'] ? $t->dropUnique($i['name']) : $t->dropIndex($i['name']));
            }
        }
        Schema::table('users', function (Blueprint $t) use ($kolom) {
            foreach ($kolom as $k) {
                $t->text($k)->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        $kolom = array_values(array_filter(self::KOLOM, fn ($k) => Schema::hasColumn('users', $k)));
        foreach ($kolom as $k) {
            if (Rahasia::terkunci(DB::table('users')->where($k, 'like', 'eyJpdiI6%')->value($k))) {
                throw new RuntimeException('Data masih terenkripsi. Jalankan dulu: php artisan data:enkripsi --balik --simpan');
            }
        }
        Schema::table('users', function (Blueprint $t) use ($kolom) {
            foreach ($kolom as $k) {
                $t->string($k)->nullable()->change();
            }
        });
        Schema::table('users', function (Blueprint $t) {
            $t->unique('email');
            $t->unique('nrp');
        });
    }
};
