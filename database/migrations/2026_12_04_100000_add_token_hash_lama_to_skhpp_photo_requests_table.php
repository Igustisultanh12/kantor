<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Link sebelum "Buat link baru" tetap dikenali: pemohon melihat "Link tidak berlaku", bukan 404. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('skhpp_photo_requests', function (Blueprint $table) {
            $table->string('token_hash_lama', 64)->nullable()->index()->after('token');
        });
    }

    public function down(): void
    {
        Schema::table('skhpp_photo_requests', function (Blueprint $table) {
            $table->dropIndex(['token_hash_lama']);
            $table->dropColumn('token_hash_lama');
        });
    }
};
