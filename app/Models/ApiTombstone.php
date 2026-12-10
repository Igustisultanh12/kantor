<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Jejak data yang dihapus, agar aplikasi luar yang sinkron incremental ikut menghapusnya. */
class ApiTombstone extends Model
{
    public $timestamps = false;

    protected $fillable = ['resource', 'record_id', 'pc_id', 'is_secret', 'deleted_at'];

    protected $casts = ['deleted_at' => 'datetime', 'is_secret' => 'boolean'];
}
