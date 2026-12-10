<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SkhppMember extends Model
{
    use HasFactory;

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

    public function skhpp()
    {
        return $this->belongsTo(Skhpp::class, 'skhpp_id');
    }
}
