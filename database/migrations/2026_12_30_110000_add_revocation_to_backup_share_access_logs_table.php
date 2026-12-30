<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('backup_share_access_logs') && !Schema::hasColumn('backup_share_access_logs', 'revoked_at')) {
            Schema::table('backup_share_access_logs', function (Blueprint $table) {
                $table->timestamp('revoked_at')->nullable()->index();
                $table->unsignedBigInteger('revoked_by')->nullable();
                $table->string('revoke_reason', 500)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('backup_share_access_logs', 'revoked_at')) {
            Schema::table('backup_share_access_logs', function (Blueprint $table) {
                $table->dropIndex(['revoked_at']);
            });
            Schema::table('backup_share_access_logs', function (Blueprint $table) {
                $table->dropColumn(['revoked_at', 'revoked_by', 'revoke_reason']);
            });
        }
    }
};
