<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Skhpp extends Model
{
    use HasFactory, \App\Models\Concerns\BisaDicariTerenkripsi;

    protected $table = 'skhpps';

    protected $fillable = [
        'kategori_personel',
        'is_pernikahan',
        'is_mitra_pks',
        'nomor_skhpp',
        'nomor_urut',
        'bulan_romawi',
        'tahun',
        'tanggal_skhpp',
        'surat_pengantar',
        'nama',
        'pangkat_korps_nrp',
        'nik',
        'jenis_identitas',
        'letter_sub_category_id',
        'nomor_manual',
        'nomor_tulis_tangan',
        'jabatan_pekerjaan',
        'tempat_lahir',
        'tanggal_lahir',
        'jenis_kelamin',
        'agama',
        'alamat',
        'has_pengikut',
        'satuan',
        'peruntukan',
        'kegiatan',
        'foto_1',
        'foto_2',
        'label_foto_1',
        'label_foto_2',
        'status',
        'ttd_mode',
        'signed_file',
        'signed_uploaded_by',
        'signed_uploaded_at',
        'verification_code',
        'submitted_by',
        'operator_name',
        'operator_nrp_pangkat',
        'submitted_at',
        'approved_by',
        'approved_at',
        'catatan_revisi',
        'tinjauan_status',
        'tinjauan_catatan',
        'tinjauan_at',
    ];

    protected $casts = [
        'is_pernikahan' => 'boolean',
        'has_pengikut' => 'boolean',
        'is_mitra_pks' => 'boolean',
        'nomor_tulis_tangan' => 'boolean',
        'nik' => \App\Casts\Rahasia::class,
        'nomor_skhpp' => \App\Casts\Rahasia::class,
        'nomor_manual' => \App\Casts\Rahasia::class,
        'surat_pengantar' => \App\Casts\Rahasia::class,
        'nama' => \App\Casts\Rahasia::class,
        'pangkat_korps_nrp' => \App\Casts\Rahasia::class,
        'jabatan_pekerjaan' => \App\Casts\Rahasia::class,
        'tempat_lahir' => \App\Casts\Rahasia::class,
        'jenis_kelamin' => \App\Casts\Rahasia::class,
        'agama' => \App\Casts\Rahasia::class,
        'alamat' => \App\Casts\Rahasia::class,
        'satuan' => \App\Casts\Rahasia::class,
        'peruntukan' => \App\Casts\Rahasia::class,
        'kegiatan' => \App\Casts\Rahasia::class,
        'label_foto_1' => \App\Casts\Rahasia::class,
        'label_foto_2' => \App\Casts\Rahasia::class,
        'operator_name' => \App\Casts\Rahasia::class,
        'operator_nrp_pangkat' => \App\Casts\Rahasia::class,
        'catatan_revisi' => \App\Casts\Rahasia::class,
        'tinjauan_catatan' => \App\Casts\Rahasia::class,
        'tanggal_lahir' => \App\Casts\Rahasia::class . ':tanggal', // tanpa jam: kalau dikirim sebagai UTC, form Edit memundurkannya sehari
        'tanggal_skhpp' => 'date',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'signed_uploaded_at' => 'datetime',
        'tinjauan_at' => 'datetime',
    ];

    // Path berkas bertanda tangan tidak dikirim ke browser; cukup penanda ada/tidaknya.
    protected $hidden = ['signed_file', 'identitas_hash'];
    protected $appends = ['has_signed_file', 'komandan_ttd'];

    /** Kolom yang diperiksa pemohon di ADMINTEL; bila berubah, tinjauannya harus diulang. */
    public const KOLOM_TINJAUAN = [
        'nama', 'pangkat_korps_nrp', 'nik', 'jenis_identitas', 'jabatan_pekerjaan', 'tempat_lahir', 'tanggal_lahir',
        'jenis_kelamin', 'agama', 'alamat', 'peruntukan',
    ];

    protected static function booted(): void
    {
        static::saving(function (Skhpp $s) {
            if (!$s->exists || $s->isDirty(['pangkat_korps_nrp', 'nik', 'jenis_identitas'])) {
                $s->identitas_hash = \App\Support\IdentitasPemohon::dariSkhpp($s);
            }
            if ($s->exists && $s->tinjauan_status && $s->isDirty(self::KOLOM_TINJAUAN)) {
                $s->forceFill(['tinjauan_status' => null, 'tinjauan_catatan' => null, 'tinjauan_at' => null]);
            }
        });
    }

    /** Sidik data yang diperiksa: "Sudah benar" hanya berlaku untuk data yang benar-benar dilihat pemohon. */
    public function versiTinjauan(): string
    {
        return hash('sha256', json_encode(array_map(fn ($k) => (string) \App\Casts\Rahasia::buka($this->getRawOriginal($k)), self::KOLOM_TINJAUAN)));
    }

    public function getHasSignedFileAttribute(): bool
    {
        return !empty($this->attributes['signed_file'] ?? null);
    }

    /** Komandan penanda tangan sesuai tanggal SKHPP (untuk pratinjau di halaman). */
    public function getKomandanTtdAttribute(): array
    {
        $k = \App\Support\Komandan::pada($this->tanggal_skhpp ?? $this->approved_at);
        return ['nama' => $k['nama'], 'pangkat_nrp' => $k['pangkat_nrp']];
    }

    /** Awalan poin 3; operator cukup mengisi kegiatannya (mis. "Seleksi Diktukpa LVI/56 TA. 2026"). */
    public const AWALAN_PERUNTUKAN = 'dalam rangka melengkapi administrasi ';

    /** Judul lampiran pengikut (sama dengan judulLampiran() di resources/js/Utils/skhppIdentitas.js). */
    public function judulLampiran(): string
    {
        $satuan = trim((string) $this->satuan);
        $kegiatan = trim((string) $this->kegiatan);
        // Data lama tanpa kolom kegiatan: ambil dari peruntukan bila berawalan baku.
        if ($kegiatan === '' && stripos((string) $this->peruntukan, self::AWALAN_PERUNTUKAN) === 0) {
            $kegiatan = rtrim(trim(substr($this->peruntukan, strlen(self::AWALAN_PERUNTUKAN))), '.');
        }
        // SKHPP-P (perusahaan): tanpa "PERSONEL <satuan>", mis. "DAFTAR NAMA YANG MELAKSANAKAN SC MITRA PKS ...".
        if ($this->kategori_personel === 'perusahaan' && $kegiatan !== '') {
            return mb_strtoupper("DAFTAR NAMA YANG MELAKSANAKAN SC {$kegiatan}");
        }
        if ($satuan === '' || $kegiatan === '') {
            return 'DAFTAR NAMA-NAMA ANGGOTA PENGIKUT';
        }
        return mb_strtoupper("DAFTAR NAMA PERSONEL {$satuan} YANG MELAKSANAKAN SC {$kegiatan}");
    }

    /** Jenis identitas; data lama tanpa jenis_identitas ditebak dari kolom terisi (sama dengan Utils/skhppIdentitas.js). */
    public function jenisIdentitasNaskah(): string
    {
        return $this->jenis_identitas ?: ($this->pangkat_korps_nrp ? 'NRP' : 'NIK');
    }

    /** Label kolom identitas pada tabel lampiran pengikut. */
    public function labelIdentitasLampiran(): string
    {
        return ['NRP' => 'Pangkat/Korp/NRP', 'NIP' => 'Pangkat/Gol/NIP', 'NIM' => 'NIM'][$this->jenisIdentitasNaskah()] ?? 'NIK';
    }

    /** Kolom USAHA di lampiran hanya untuk SKHPP-P Mitra / PKS. */
    public function lampiranBerusaha(): bool
    {
        return $this->kategori_personel === 'perusahaan' && (bool) $this->is_mitra_pks;
    }

    public function jumlahPengikut(): int
    {
        return $this->has_pengikut ? count($this->members) : 0;
    }

    /**
     * Baris data personel naskah SKHPP (label => isi), urutan mengikuti naskah acuan.
     * Dipakai bersama oleh PDF (pdf/skhpp.blade.php) dan DOCX (App\Services\SkhppDocx).
     */
    public function barisDataNaskah(string $tanggalLahirIndo): array
    {
        $jenisId = $this->jenisIdentitasNaskah();
        $berpangkat = in_array($jenisId, ['NRP', 'NIP']);

        $baris = ['Nama' => $this->nama];
        if ($berpangkat) {
            $baris[$jenisId === 'NIP' ? 'Pangkat/Gol/NIP' : 'Pangkat/Korp/NRP'] = $this->pangkat_korps_nrp;
            $baris['Jabatan'] = $this->jabatan_pekerjaan;
        } else {
            $baris[$jenisId === 'NIM' ? 'NIM' : 'NIK'] = $this->nik ?: '-';
        }
        $baris['Tempat/tgl lahir'] = $this->tempat_lahir . ', ' . $tanggalLahirIndo;
        $baris['Jenis kelamin'] = $this->jenis_kelamin;
        $baris['Agama/kepercayaan'] = $this->agama;
        if (!$berpangkat) {
            $baris['Pekerjaan'] = $this->jabatan_pekerjaan;
        }
        $baris['Alamat rumah/tlp'] = $this->alamat;
        if ($this->jumlahPengikut() > 0) {
            $baris['Pengikut'] = $this->jumlahPengikut() . ' orang (daftar nama terlampir)';
        }

        return $baris;
    }

    public function members()
    {
        return $this->hasMany(SkhppMember::class, 'skhpp_id')->orderBy('no_urut', 'asc');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
