<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_logs')) {
            return;
        }

        Schema::create('whatsapp_logs', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 32)->nullable();
            $table->string('status', 16)->index(); // terkirim | tidak_pasti | gagal
            $table->string('summary', 160)->nullable(); // baris pertama pesan, kode disamarkan
            $table->string('source', 120)->nullable(); // fitur pengirim (Kelas::metode)
            $table->string('error', 255)->nullable();
            $table->boolean('essential')->default(false);
            $table->foreignId('user_id')->nullable(); // pengguna yang memicu pengiriman
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_logs');
    }
};
