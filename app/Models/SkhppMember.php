<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SkhppMember extends Model
{
    use HasFactory, \App\Models\Concerns\BisaDicariTerenkripsi;

    protected $table = 'skhpp_members';

    /** API Integrasi: perubahan data anak ikut memperbarui updated_at induknya (sinkron incremental). */
    protected $touches = ['skhpp'];

    protected $fillable = [
        'skhpp_id',
        'no_urut',
        'nama',
        'pangkat_nrp_nik',
        'jabatan',
        'usaha',
        'lokasi_usaha',
    ];

    protected $casts = [
        'nama' => \App\Casts\Rahasia::class,
        'pangkat_nrp_nik' => \App\Casts\Rahasia::class,
        'jabatan' => \App\Casts\Rahasia::class,
        'usaha' => \App\Casts\Rahasia::class,
        'lokasi_usaha' => \App\Casts\Rahasia::class,
    ];

    public function skhpp()
    {
        return $this->belongsTo(Skhpp::class, 'skhpp_id');
    }
}
