<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Perwira jaga bisa dinonaktifkan: tetap tersimpan di SP (terbawa ke bulan berikutnya) tetapi tidak masuk rotasi. */
    public function up(): void
    {
        Schema::table('sp_jaga_perwiras', function (Blueprint $table) {
            $table->boolean('aktif')->default(true)->after('nrp');
        });
    }

    public function down(): void
    {
        Schema::table('sp_jaga_perwiras', function (Blueprint $table) {
            $table->dropColumn('aktif');
        });
    }
};
