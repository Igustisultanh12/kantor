<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SpJaga extends Model
{
    use HasFactory, \App\Models\Concerns\BisaDicariTerenkripsi;

    protected $fillable = [
        'revisi_dari_id',
        'revisi_ke',
        'revisi_alasan',
        'nomor_sprin',
        'nomor_urut',
        'bulan',
        'tahun',
        'bulan_romawi',
        'tmt_mulai',
        'tmt_selesai',
        'tanggal_surat',
        'perwira_tertua_user_id',
        'perwira_tertua_nama',
        'perwira_tertua_pangkat_nrp',
        'perwira_tertua_jabatan',
        'tukar_libur',
        'total_personel_count',
        'total_personel_terbilang',
        'ttd_type',
        'status',
        'signed_file_path',
        'verification_code',
        'penandatangan_user_id',
        'penandatangan_nama',
        'penandatangan_pangkat_nrp',
        'penandatangan_jabatan',
        'approved_by',
        'approved_at',
        'created_by',
    ];

    protected $casts = [
        'nomor_urut' => 'string',
        'tmt_mulai' => 'date:Y-m-d',
        'tmt_selesai' => 'date:Y-m-d',
        'tanggal_surat' => 'date:Y-m-d',
        'approved_at' => 'datetime',
        'tukar_libur' => \App\Casts\Rahasia::class . ':array',
        'nomor_sprin' => \App\Casts\Rahasia::class,
        'revisi_alasan' => \App\Casts\Rahasia::class,
        'perwira_tertua_nama' => \App\Casts\Rahasia::class,
        'perwira_tertua_pangkat_nrp' => \App\Casts\Rahasia::class,
        'perwira_tertua_jabatan' => \App\Casts\Rahasia::class,
        'penandatangan_nama' => \App\Casts\Rahasia::class,
        'penandatangan_pangkat_nrp' => \App\Casts\Rahasia::class,
        'penandatangan_jabatan' => \App\Casts\Rahasia::class,
    ];

    private const ROMAWI = [1 => 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    /**
     * Nomor Sprin: romawi bulan & tahun mengikuti TANGGAL SURAT dikeluarkan, bukan bulan periode jaga
     * (SP Juni 2026 dikeluarkan Mei -> "/V/2026"; SP Desember dikeluarkan 30 Nov -> "/XI/2026").
     *
     * @return array{0: string, 1: string} [nomor_sprin, bulan_romawi]
     */
    public static function nomorSprin(string $nomorUrut, $tanggalSurat): array
    {
        $tgl = \Carbon\Carbon::parse($tanggalSurat ?: now());
        $romawi = self::ROMAWI[(int) $tgl->format('n')];
        return ["Sprin/ {$nomorUrut} /{$romawi}/{$tgl->format('Y')}", $romawi];
    }

    protected $appends = [
        'tmt_mulai_formatted',
        'tmt_selesai_formatted',
        'tanggal_surat_formatted',
    ];

    public function getTmtMulaiFormattedAttribute(): string
    {
        $raw = $this->attributes['tmt_mulai'] ?? null;
        if (!$raw) return '';
        return substr((string)$raw, 0, 10);
    }

    public function getTmtSelesaiFormattedAttribute(): string
    {
        $raw = $this->attributes['tmt_selesai'] ?? null;
        if (!$raw) return '';
        return substr((string)$raw, 0, 10);
    }

    public function getTanggalSuratFormattedAttribute(): string
    {
        $raw = $this->attributes['tanggal_surat'] ?? null;
        if (!$raw) return '';
        return substr((string)$raw, 0, 10);
    }

    public function perwiras()
    {
        return $this->hasMany(SpJagaPerwira::class, 'sp_jaga_id')->orderBy('no_urut', 'asc');
    }

    public function anggotas()
    {
        return $this->hasMany(SpJagaAnggota::class, 'sp_jaga_id')->orderBy('divisi_no', 'asc');
    }

    /** Revisi dari SP ini (hanya pada SP asli), urut revisi ke-1, ke-2, ... */
    public function revisions()
    {
        return $this->hasMany(SpJaga::class, 'revisi_dari_id')->orderBy('revisi_ke', 'asc');
    }

    /** SP asli yang direvisi (hanya pada baris revisi). */
    public function induk()
    {
        return $this->belongsTo(SpJaga::class, 'revisi_dari_id');
    }

    public function isRevisi(): bool
    {
        return !empty($this->revisi_dari_id);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function perwiraTertua()
    {
        return $this->belongsTo(User::class, 'perwira_tertua_user_id');
    }
}