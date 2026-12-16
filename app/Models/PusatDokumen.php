<?php

namespace App\Models;

use App\Support\MobileAccess;
use Illuminate\Database\Eloquent\Model;

/** Format dokumen di menu Pusat Dokumen. Berkasnya di disk local, hanya keluar lewat rute wajib login. */
class PusatDokumen extends Model
{
    protected $table = 'pusat_dokumen';
    protected $fillable = ['judul', 'kategori', 'path', 'ekstensi', 'ukuran', 'user_id'];
    protected $hidden = ['path'];
    protected $casts = ['ukuran' => 'integer', 'user_id' => 'integer'];

    public function pengunggah()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function bolehDiubah(User $u): bool
    {
        return MobileAccess::isSuperAdmin($u)
            || ($this->user_id === $u->id && MobileAccess::can($u, 'documents.manage'));
    }

    public function namaUnduhan(): string
    {
        return trim(preg_replace('#[\\\\/:*?"<>|%\x00-\x1F]#u', '-', $this->judul)) . '.' . $this->ekstensi;
    }
}
