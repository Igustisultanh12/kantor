<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu kiriman webhook ke aplikasi luar (dicoba ulang oleh api:webhooks-retry bila gagal). */
class ApiWebhookDelivery extends Model
{
    public const PENDING = 'pending';
    public const SENT = 'sent';
    public const FAILED = 'failed';

    protected $fillable = [
        'api_client_id', 'event', 'modules', 'payload', 'status', 'attempts', 'response_status', 'last_error', 'next_attempt_at',
    ];

    protected $casts = ['modules' => 'array', 'next_attempt_at' => 'datetime'];

    public function client()
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }
}
