<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SpJagaAnggota extends Model
{
    use HasFactory, \App\Models\Concerns\BisaDicariTerenkripsi;

    protected $fillable = [
        'sp_jaga_id',
        'divisi_no',
        'tanggal_list_text',
        'tanggal_array',
        'anggota_items',
    ];

    protected $casts = [
        'tanggal_array' => \App\Casts\Rahasia::class . ':array',
        'anggota_items' => \App\Casts\Rahasia::class . ':array',
        'tanggal_list_text' => \App\Casts\Rahasia::class,
    ];

    public function spJaga()
    {
        return $this->belongsTo(SpJaga::class, 'sp_jaga_id');
    }
}