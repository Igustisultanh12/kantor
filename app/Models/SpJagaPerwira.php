<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SpJagaPerwira extends Model
{
    use HasFactory, \App\Models\Concerns\BisaDicariTerenkripsi;

    protected $fillable = [
        'sp_jaga_id',
        'user_id',
        'no_urut',
        'nama',
        'pangkat_korps',
        'nrp',
        'aktif',
        'tgl_1',
        'tgl_2',
        'tgl_3',
        'tgl_4',
        'tgl_5',
        'tgl_6',
        'tgl_7',
        'tgl_list',
    ];

    protected $casts = [
        'tgl_list' => \App\Casts\Rahasia::class . ':array',
        'nama' => \App\Casts\Rahasia::class,
        'pangkat_korps' => \App\Casts\Rahasia::class,
        'nrp' => \App\Casts\Rahasia::class,
        'tgl_1' => \App\Casts\Rahasia::class,
        'tgl_2' => \App\Casts\Rahasia::class,
        'tgl_3' => \App\Casts\Rahasia::class,
        'tgl_4' => \App\Casts\Rahasia::class,
        'tgl_5' => \App\Casts\Rahasia::class,
        'tgl_6' => \App\Casts\Rahasia::class,
        'tgl_7' => \App\Casts\Rahasia::class,
        'aktif' => 'boolean',
    ];

    /** Ada tanggal jaga yang terisi (tgl_1..tgl_7 / tgl_list). */
    public function punyaTanggal(): bool
    {
        return self::adaTanggal($this->toArray());
    }

    /** Baris tampil di lampiran & dihitung personel: aktif, atau nonaktif tapi sudah punya tanggal jaga (dinonaktifkan di tengah bulan). */
    public static function tampil(array $p): bool
    {
        return self::aktifInput($p) || self::adaTanggal($p);
    }

    /** Nilai aktif dari input form / array (default aktif). */
    public static function aktifInput(array $p): bool
    {
        return filter_var($p['aktif'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
    }

    public static function adaTanggal(array $p): bool
    {
        for ($i = 1; $i <= 7; $i++) {
            $v = trim((string) ($p["tgl_{$i}"] ?? ''));
            if ($v !== '' && $v !== '-') {
                return true;
            }
        }
        return !empty(array_filter((array) ($p['tgl_list'] ?? [])));
    }

    public function spJaga()
    {
        return $this->belongsTo(SpJaga::class, 'sp_jaga_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}