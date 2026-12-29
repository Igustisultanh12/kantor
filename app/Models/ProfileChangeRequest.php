<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pengajuan perubahan identitas dinas (nama, pangkat, NRP) oleh personel. */
class ProfileChangeRequest extends Model
{
    public const KOLOM = ['name' => 'Nama', 'pangkat' => 'Pangkat', 'nrp' => 'NRP'];

    protected $fillable = ['user_id', 'perubahan', 'alasan', 'status', 'catatan_admin', 'diproses_oleh', 'diproses_at'];

    protected $casts = ['perubahan' => 'array', 'diproses_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** "Pangkat: Serda -> Sertu", untuk notifikasi dan log audit. */
    public function ringkasan(): string
    {
        return collect($this->perubahan)->map(fn ($p, $k) => self::KOLOM[$k] . ': ' . ($p['lama'] ?: '-') . " -> {$p['baru']}")->implode('; ');
    }

    public function keArray(): array
    {
        return [
            'id' => $this->id,
            'perubahan' => collect($this->perubahan)->map(fn ($p, $k) => ['label' => self::KOLOM[$k], ...$p])->values(),
            'alasan' => $this->alasan,
            'status' => $this->status,
            'catatan_admin' => $this->catatan_admin,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
