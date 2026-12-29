<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pengajuan personel untuk memperbaiki nama, pangkat, atau NRP; diterapkan setelah disetujui Admin. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('profile_change_requests')) {
            Schema::create('profile_change_requests', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->json('perubahan'); // {"pangkat": {"lama": "...", "baru": "..."}}
                $t->string('alasan', 500);
                $t->string('status', 20)->default('menunggu')->index(); // menunggu | disetujui | ditolak
                $t->string('catatan_admin', 500)->nullable();
                $t->unsignedBigInteger('diproses_oleh')->nullable();
                $t->timestamp('diproses_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_change_requests');
    }
};
