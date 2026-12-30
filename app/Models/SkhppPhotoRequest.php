<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Permintaan pas foto SKHPP: petugas mengisi data singkat, pemohon mengunggah foto
 * lewat link/QR sekali pakai. Link dicari lewat hash token; token disimpan terenkripsi
 * hanya agar petugas bisa menampilkan QR yang sama lagi.
 */
class SkhppPhotoRequest extends Model
{
    use \App\Models\Concerns\BisaDicariTerenkripsi;

    public const MASA_LINK_JAM = 72;
    public const STATUS_TERBUKA = ['menunggu_foto', 'foto_diterima'];

    protected $fillable = [
        'nama', 'jenis_identitas', 'nomor_identitas', 'tanggal_lahir', 'no_wa', 'wa_status', 'wa_at', 'pengantar_dari', 'pengantar_nomor', 'pengantar_tanggal', 'kegiatan', 'is_pernikahan',
        'format', 'letter_sub_category_id',
        'token_hash', 'token_hash_lama', 'token', 'expires_at', 'foto_1', 'foto_2', 'uploaded_at', 'uploaded_via',
        'status', 'skhpp_id', 'created_by',
    ];

    protected $hidden = ['token', 'token_hash', 'token_hash_lama', 'nomor_identitas', 'tanggal_lahir', 'identitas_hash', 'no_wa'];

    protected $casts = [
        'is_pernikahan' => 'boolean',
        'nama' => \App\Casts\Rahasia::class,
        'pengantar_dari' => \App\Casts\Rahasia::class,
        'pengantar_nomor' => \App\Casts\Rahasia::class,
        'kegiatan' => \App\Casts\Rahasia::class,
        'pengantar_tanggal' => 'date',
        'expires_at' => 'datetime',
        'uploaded_at' => 'datetime',
        'token' => 'encrypted',
        'nomor_identitas' => 'encrypted',
        'no_wa' => 'encrypted',
        'wa_at' => 'datetime',
        'tanggal_lahir' => 'encrypted', // teks Y-m-d
    ];

    protected static function booted(): void
    {
        static::saving(function (SkhppPhotoRequest $r) {
            if ($r->isDirty(['nomor_identitas', 'jenis_identitas'])) {
                $r->identitas_hash = \App\Support\IdentitasPemohon::hash($r->nomor_identitas, $r->jenis_identitas);
            }
        });
    }

    /** Link untuk pemohon: ADMINTEL bila sudah dipakai (token setelah "#" tidak tercatat di log server), selain itu SINDEN. */
    public static function urlPemohon(string $token): string
    {
        $admintel = \App\Support\Admintel::url();

        return $admintel ? "{$admintel}/foto#{$token}" : route('foto-skhpp.show', $token);
    }

    /** Buat link baru (link lama otomatis tidak berlaku); kembalikan URL absolut. */
    public function issueLink(): string
    {
        $token = Str::random(40);
        $this->forceFill([
            // Link yang digantikan masih dikenali, supaya pemohon melihat "tidak berlaku", bukan 404.
            'token_hash_lama' => $this->token_hash ?? $this->token_hash_lama,
            'token_hash' => hash('sha256', $token),
            'token' => $token,
            'expires_at' => now()->addHours(self::MASA_LINK_JAM),
        ])->save();

        return self::urlPemohon($token);
    }

    public static function findOpenByToken(string $token): ?self
    {
        $r = static::where('token_hash', hash('sha256', $token))->first();
        return $r && $r->linkTerbuka() ? $r : null;
    }

    public function linkTerbuka(): bool
    {
        return $this->token_hash !== null
            && $this->expires_at !== null && $this->expires_at->isFuture()
            && in_array($this->status, self::STATUS_TERBUKA, true);
    }

    public function link(): ?string
    {
        return $this->linkTerbuka() && $this->token ? self::urlPemohon($this->token) : null;
    }

    /**
     * Tutup link. Hash token dipertahankan supaya link yang sudah terpakai masih dikenali
     * (pemohon melihat "Foto sudah diterima", bukan 404); link tetap tertutup karena expires_at kosong.
     */
    public function consumeLink(): void
    {
        $this->forceFill(['token' => null, 'expires_at' => null])->save();
    }

    /** Siapa yang mengunggah foto. Foto yang ditambahkan petugas di formulir SKHPP tidak mengisi uploaded_via. */
    public function pengunggah(): string
    {
        return $this->uploaded_via === 'pemohon' ? 'pemohon' : 'petugas';
    }

    /** @return array{foto_1: string, foto_2: ?string} */
    public function labelFoto(): array
    {
        return $this->is_pernikahan
            ? ['foto_1' => 'Foto Calon Suami', 'foto_2' => 'Foto Calon Istri']
            : ['foto_1' => 'Foto Utama Personel', 'foto_2' => null];
    }

    public function toPetugasArray(): array
    {
        // Relatif, tidak bergantung pada APP_URL. Foto privat: dibuka lewat rute wajib login; ?v= berganti saat foto diganti.
        $url = fn (int $n) => $this->{"foto_{$n}"} ? "/skhpp/permintaan-foto/{$this->id}/foto/{$n}?v=" . rawurlencode(basename($this->{"foto_{$n}"})) : null;

        return [
            'id' => $this->id,
            'nama' => $this->nama,
            'jenis_identitas' => $this->jenis_identitas,
            'nomor_identitas' => $this->nomor_identitas,
            'tanggal_lahir' => $this->tanggal_lahir,
            'no_wa' => $this->no_wa,
            'wa_status' => $this->wa_status,
            'wa_at' => $this->wa_at?->toIso8601String(),
            'pengantar_dari' => $this->pengantar_dari,
            'pengantar_nomor' => $this->pengantar_nomor,
            'pengantar_tanggal' => $this->pengantar_tanggal?->format('Y-m-d'),
            'kegiatan' => $this->kegiatan,
            'is_pernikahan' => $this->is_pernikahan,
            'format' => $this->format ?: 'dinas',
            'letter_sub_category_id' => $this->letter_sub_category_id ? (int) $this->letter_sub_category_id : null,
            'status' => $this->status,
            'link' => $this->link(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'link_kedaluwarsa' => $this->status === 'menunggu_foto' && !$this->linkTerbuka(),
            'foto_1_url' => $url(1),
            'foto_2_url' => $url(2),
            'label_foto' => $this->labelFoto(),
            'uploaded_via' => $this->uploaded_via,
            'uploaded_at' => $this->uploaded_at?->toIso8601String(),
        ];
    }
}
