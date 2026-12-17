<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tracking SC yang mengikuti SKHPP: asal permintaan foto dan penanda berkas dibuat otomatis. Hanya menambah kolom. */
return new class extends Migration
{
    private const KOLOM = ['skhpp_photo_request_id', 'otomatis'];

    public function up(): void
    {
        // Tabelnya bisa dibuat belakangan oleh ScSubmission::ensureSchema(), yang sudah memuat kolom ini.
        if (!Schema::hasTable('sc_submissions')) {
            return;
        }
        if (!Schema::hasColumn('sc_submissions', 'skhpp_photo_request_id')) {
            Schema::table('sc_submissions', fn (Blueprint $t) => $t->unsignedBigInteger('skhpp_photo_request_id')->nullable()->index());
        }
        if (!Schema::hasColumn('sc_submissions', 'otomatis')) {
            Schema::table('sc_submissions', fn (Blueprint $t) => $t->boolean('otomatis')->nullable()->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sc_submissions')) {
            Schema::table('sc_submissions', function (Blueprint $t) {
                $t->dropIndex(['skhpp_photo_request_id']);
                $t->dropColumn(self::KOLOM);
            });
        }
    }
};