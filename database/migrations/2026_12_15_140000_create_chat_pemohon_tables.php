<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Live chat pemohon (ADMINTEL) dengan petugas (SINDEN). */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('chat_pemohon')) {
            Schema::create('chat_pemohon', function (Blueprint $t) {
                $t->id();
                $t->string('token_hash', 64)->nullable()->unique(); // tamu: token di cookie ADMINTEL
                $t->string('pemilik', 64)->nullable()->index(); // pemohon yang sudah masuk: HMAC nomor identitas + tanggal lahir
                $t->string('nama', 100);
                $t->text('no_wa')->nullable(); // terenkripsi
                $t->unsignedBigInteger('skhpp_id')->nullable();
                $t->string('status', 10)->default('terbuka'); // terbuka | selesai
                $t->unsignedInteger('belum_dibaca')->default(0); // pesan pemohon yang belum dilihat petugas
                $t->unsignedBigInteger('petugas_id')->nullable(); // yang terakhir membalas
                $t->timestamp('pesan_terakhir_at')->nullable()->index();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('chat_pemohon_pesan')) {
            Schema::create('chat_pemohon_pesan', function (Blueprint $t) {
                $t->id();
                $t->foreignId('chat_pemohon_id')->constrained('chat_pemohon')->cascadeOnDelete();
                $t->unsignedBigInteger('user_id')->nullable(); // petugas; kosong = pemohon
                $t->text('isi'); // terenkripsi
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_pemohon_pesan');
        Schema::dropIfExists('chat_pemohon');
    }
};
