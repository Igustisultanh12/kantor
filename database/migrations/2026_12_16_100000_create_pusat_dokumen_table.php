<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pusat Dokumen: format/naskah kosong yang bisa diunduh personel. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pusat_dokumen')) {
            Schema::create('pusat_dokumen', function (Blueprint $t) {
                $t->id();
                $t->string('judul', 150);
                $t->string('kategori', 60);
                $t->string('path'); // disk local (di luar web root)
                $t->string('ekstensi', 5);
                $t->unsignedBigInteger('ukuran');
                $t->unsignedBigInteger('user_id')->nullable(); // pengunggah
                $t->timestamps();
                $t->unique(['kategori', 'judul']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pusat_dokumen');
    }
};
