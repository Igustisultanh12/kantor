<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tukar Libur: pasangan perwira yang giliran liburnya ditukar ([{a: {nama, nrp}, b: {nama, nrp}}]). */
    public function up(): void
    {
        Schema::table('sp_jagas', function (Blueprint $table) {
            $table->json('tukar_libur')->nullable()->after('perwira_tertua_jabatan');
        });
    }

    public function down(): void
    {
        Schema::table('sp_jagas', function (Blueprint $table) {
            $table->dropColumn('tukar_libur');
        });
    }
};
