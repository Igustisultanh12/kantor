<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'avatar',
        'password',
        'pangkat',
        'nrp',
        'phone',
        'role',
        'is_active',
        'can_access_mitra',
        'can_access_technical_cash',
        'can_manage_koperasi',
        'can_access_ibu_beti',
        'activation_token',
        'must_change_password', // TAMBAHKAN INI: Agar sistem tahu user perlu ganti password
        'reset_token',
        'token_expires_at',
        'birth_date',
        'google_id',
        'google_email',
        'google_avatar',
        'mfa_enabled',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'activation_token', // Sembunyikan token dari respon JSON demi keamanan
        // Audit K03: token reset & identitas Google tidak boleh ikut terserialisasi lewat relasi.
        'reset_token',
        'token_expires_at',
        'google_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'can_access_mitra' => 'boolean',
            'can_access_technical_cash' => 'boolean',
            'can_manage_koperasi' => 'boolean',
            'can_access_ibu_beti' => 'boolean',
            'mfa_enabled' => 'boolean',
            'must_change_password' => 'boolean', // Tambahkan cast agar logika Vue Bapak akurat
            'token_expires_at' => 'datetime',
            'name' => \App\Casts\Rahasia::class,
            'pangkat' => \App\Casts\Rahasia::class,
            'nrp' => \App\Casts\Rahasia::class,
            'email' => \App\Casts\Rahasia::class,
            'google_email' => \App\Casts\Rahasia::class,
            'phone' => \App\Casts\Rahasia::class,
            'birth_date' => \App\Casts\Rahasia::class . ':tanggal-teks',
            'activation_token' => \App\Casts\Rahasia::class,
            'reset_token' => \App\Casts\Rahasia::class,
        ];
    }

    /** Pencarian & urutan kolom terenkripsi (login, unique, orderBy nama) ditangani di sana. */
    public function newEloquentBuilder($query)
    {
        return new \App\Support\KueriPengguna($query);
    }

    /** Akun dengan NRP/email dan token aktivasi ini (token tersimpan terenkripsi, jadi dicocokkan di sini). */
    public static function untukAktivasi(string $identitas, string $token): ?self
    {
        return $token === '' ? null : static::whereNotNull('activation_token')
            ->where(fn ($q) => $q->where('nrp', $identitas)->orWhere('email', $identitas))->get()
            ->first(fn (self $u) => hash_equals(strtoupper((string) $u->activation_token), strtoupper($token)));
    }

    /** Aturan validasi pengganti unique:users,phone (nomor tersimpan terenkripsi). */
    public static function nomorBelumDipakai(?int $kecualiId = null): \Closure
    {
        return function (string $kolom, mixed $nilai, \Closure $gagal) use ($kecualiId) {
            $inti = fn ($n) => preg_replace('/^(62|0)+/', '', preg_replace('/\D/', '', (string) $n));
            $lain = static::query()->when($kecualiId, fn ($q) => $q->whereKeyNot($kecualiId));
            if ($inti($nilai) !== '' && \App\Casts\Rahasia::idCocok($lain, 'phone', fn ($n) => $inti($n) === $inti($nilai))) {
                $gagal('validation.unique')->translate();
            }
        };
    }

    /**
     * Relasi Rekening Koperasi Anggota
     */
    public function koperasiAccount()
    {
        return $this->hasOne(KoperasiAccount::class, 'user_id');
    }

    /**
     * Relasi Pinjaman Koperasi
     */
    public function koperasiLoans()
    {
        return $this->hasMany(KoperasiLoan::class, 'user_id')->latest();
    }

    /**
     * Relasi Presensi Personel
     */
    public function attendances()
    {
        return $this->hasMany(Attendance::class, 'user_id')->latest('attendance_date');
    }

    /**
     * Cek apakah user adalah pengurus koperasi atau admin
     */
    public function isPengurusKoperasi(): bool
    {
        return \App\Support\MobileAccess::isSuperAdmin($this) || (bool) $this->can_manage_koperasi;
    }
}
