<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Surat dari, nomor, tanggal surat, dan peruntukan boleh kosong di permintaan foto: diisi petugas nanti di form SKHPP. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('skhpp_photo_requests', function (Blueprint $table) {
            $table->string('pengantar_dari')->nullable()->change();
            $table->string('pengantar_nomor')->nullable()->change();
            $table->date('pengantar_tanggal')->nullable()->change();
            $table->string('kegiatan')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Sengaja tidak mengembalikan NOT NULL: baris yang sudah kosong akan membuat rollback gagal.
    }
};
