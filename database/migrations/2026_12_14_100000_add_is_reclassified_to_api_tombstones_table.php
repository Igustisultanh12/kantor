<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Menandai surat biasa yang berubah menjadi RAHASIA: terhapus hanya bagi klien API tanpa izin RAHASIA. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('api_tombstones', 'is_reclassified')) {
            Schema::table('api_tombstones', function (Blueprint $table) {
                $table->boolean('is_reclassified')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::table('api_tombstones', function (Blueprint $table) {
            $table->dropColumn('is_reclassified');
        });
    }
};
