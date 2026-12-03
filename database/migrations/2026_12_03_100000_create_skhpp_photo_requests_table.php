<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Permintaan pas foto SKHPP yang diunggah pemohon lewat QR/link sekali pakai. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skhpp_photo_requests', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('pengantar_dari');
            $table->string('pengantar_nomor');
            $table->date('pengantar_tanggal');
            $table->string('kegiatan');
            $table->boolean('is_pernikahan')->default(false);
            $table->string('format', 20)->default('dinas'); // dinas (SKHPP-D) | perusahaan (SKHPP-P)
            $table->unsignedBigInteger('letter_sub_category_id')->nullable(); // Jenis Surat di Agenda Surat
            $table->string('token_hash', 64)->nullable()->unique();
            $table->text('token')->nullable(); // terenkripsi, untuk "Tampilkan QR" lagi
            $table->timestamp('expires_at')->nullable();
            $table->string('foto_1')->nullable();
            $table->string('foto_2')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->string('uploaded_via', 20)->nullable(); // pemohon | petugas
            $table->string('status', 20)->default('menunggu_foto'); // menunggu_foto | foto_diterima | selesai | batal
            $table->unsignedBigInteger('skhpp_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skhpp_photo_requests');
    }
};
