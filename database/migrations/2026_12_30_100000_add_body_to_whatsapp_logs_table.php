<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_logs') && !Schema::hasColumn('whatsapp_logs', 'body')) {
            Schema::table('whatsapp_logs', function (Blueprint $table) {
                $table->text('body')->nullable()->after('summary'); // isi pesan terenkripsi, kode rahasia disamarkan
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('whatsapp_logs', 'body')) {
            Schema::table('whatsapp_logs', fn (Blueprint $table) => $table->dropColumn('body'));
        }
    }
};
