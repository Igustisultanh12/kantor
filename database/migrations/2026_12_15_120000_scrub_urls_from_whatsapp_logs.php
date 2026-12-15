<?php

use App\Models\WhatsappLog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bersihkan kolom error Log WhatsApp yang terlanjur memuat alamat gateway beserta isi pesan
 * (bisa berisi kode OTP/token). Hanya mengubah kolom error, tidak menghapus baris.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('whatsapp_logs')) {
            return;
        }

        DB::table('whatsapp_logs')
            ->where(fn ($q) => $q->where('error', 'like', '%http%')->orWhere('error', 'like', '%msg=%'))
            ->orderBy('id')
            ->each(function ($row) {
                DB::table('whatsapp_logs')->where('id', $row->id)
                    ->update(['error' => WhatsappLog::bersihkanError($row->error)]);
            });
    }

    public function down(): void
    {
        // Isi lama memang sengaja tidak dipulihkan.
    }
};
