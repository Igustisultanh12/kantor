<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu permintaan klien API Integrasi (disimpan 90 hari, lihat perintah api:prune). */
class ApiRequestLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['api_client_id', 'method', 'path', 'status', 'ip', 'duration_ms', 'bytes', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];
}
