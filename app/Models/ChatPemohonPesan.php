<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatPemohonPesan extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'chat_pemohon_pesan';
    protected $fillable = ['chat_pemohon_id', 'user_id', 'isi'];
    protected $casts = ['isi' => 'encrypted'];

    public function petugas()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
