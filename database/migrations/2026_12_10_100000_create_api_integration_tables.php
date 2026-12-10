<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API Integrasi (/api/v1): klien API (aplikasi lain), log permintaan, catatan data terhapus (tombstone)
 * untuk sinkron incremental, dan antrean pengiriman webhook.
 * Lihat docs/superpowers/specs/2026-12-10-api-integrasi-design.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('api_clients')) {
            Schema::create('api_clients', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->text('description')->nullable();
                $table->string('key_prefix', 16)->unique();
                $table->string('key_hash', 64);
                $table->json('scopes')->nullable();
                $table->json('pc_ids')->nullable();
                $table->boolean('include_files')->default(false);
                $table->boolean('include_secret')->default(false);
                $table->json('allowed_ips')->nullable();
                $table->string('webhook_url', 500)->nullable();
                $table->text('webhook_secret')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_used_at')->nullable();
                $table->string('last_ip', 64)->nullable();
                $table->foreignId('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('api_request_logs')) {
            Schema::create('api_request_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('api_client_id')->index();
                $table->string('method', 10);
                $table->string('path', 255);
                $table->unsignedSmallInteger('status');
                $table->string('ip', 64)->nullable();
                $table->unsignedInteger('duration_ms')->default(0);
                $table->unsignedBigInteger('bytes')->default(0);
                $table->timestamp('created_at')->nullable()->index();
            });
        }

        if (!Schema::hasTable('api_tombstones')) {
            Schema::create('api_tombstones', function (Blueprint $table) {
                $table->id();
                $table->string('resource', 40);
                $table->unsignedBigInteger('record_id');
                $table->unsignedBigInteger('pc_id')->nullable();
                $table->boolean('is_secret')->default(false);
                $table->timestamp('deleted_at')->nullable();
                $table->index(['resource', 'deleted_at']);
            });
        }

        if (!Schema::hasTable('api_webhook_deliveries')) {
            Schema::create('api_webhook_deliveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('api_client_id')->index();
                $table->string('event', 40);
                $table->json('modules');
                $table->text('payload');
                $table->string('status', 10)->default('pending')->index();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->unsignedSmallInteger('response_status')->nullable();
                $table->string('last_error', 500)->nullable();
                $table->timestamp('next_attempt_at')->nullable()->index();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('api_webhook_deliveries');
        Schema::dropIfExists('api_tombstones');
        Schema::dropIfExists('api_request_logs');
        Schema::dropIfExists('api_clients');
    }
};
