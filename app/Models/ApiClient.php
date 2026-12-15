<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Aplikasi luar yang boleh memakai API Integrasi (/api/v1).
 *
 * Kunci berbentuk "snd_<awalan 8>_<rahasia 40>". Yang disimpan hanya awalan (untuk mencari baris) dan
 * SHA-256 kunci utuh. Kunci asli hanya dikembalikan sekali oleh issueKey().
 */
class ApiClient extends Model
{
    /** Hak yang bisa diberikan Admin. */
    public const SCOPES = [
        'letters.read' => 'Surat & Agenda (baca)',
        'skhpp.read' => 'SKHPP (baca)',
        'sc.read' => 'Pengajuan SC (baca)',
        'pemohon.access' => 'ADMINTEL: layanan pemohon (hanya data pemohon yang cocok)',
        'storage.read' => 'Penyimpanan: lihat & unduh',
        'storage.write' => 'Penyimpanan: unggah, folder, ganti nama, pindah',
        'storage.delete' => 'Penyimpanan: hapus',
    ];

    /** Modul sinyal perubahan => scope yang berhak menerimanya. */
    public const MODULE_SCOPES = [
        'letters' => 'letters.read',
        'skhpp' => 'skhpp.read',
        'sc' => 'sc.read',
        'storage' => 'storage.read',
    ];

    protected $fillable = [
        'name', 'description', 'scopes', 'pc_ids', 'include_files', 'include_secret', 'allowed_ips',
        'webhook_url', 'webhook_secret', 'expires_at', 'is_active', 'last_used_at', 'last_ip', 'created_by',
    ];

    protected $hidden = ['key_hash', 'webhook_secret'];

    protected $casts = [
        'scopes' => 'array',
        'pc_ids' => 'array',
        'allowed_ips' => 'array',
        'include_files' => 'boolean',
        'include_secret' => 'boolean',
        'is_active' => 'boolean',
        'webhook_secret' => 'encrypted',
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    /** Buat (atau putar ulang) kunci. Mengembalikan kunci asli; simpan model setelahnya. */
    public function issueKey(): string
    {
        do {
            $prefix = Str::lower(Str::random(8));
        } while (static::where('key_prefix', $prefix)->where('id', '!=', $this->id ?? 0)->exists());

        $plain = 'snd_' . $prefix . '_' . Str::random(40);
        $this->key_prefix = $prefix;
        $this->key_hash = hash('sha256', $plain);

        return $plain;
    }

    /** Cari klien dari kunci asli. Null bila format salah atau hash tidak cocok. */
    public static function findByKey(?string $plain): ?self
    {
        if (!is_string($plain) || !preg_match('/^snd_([a-z0-9]{8})_[A-Za-z0-9]{40}$/', $plain, $m)) {
            return null;
        }
        $client = static::where('key_prefix', $m[1])->first();
        if (!$client || !hash_equals($client->key_hash, hash('sha256', $plain))) {
            return null;
        }
        return $client;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function allowsIp(?string $ip): bool
    {
        $list = array_values(array_filter($this->allowed_ips ?? [], fn ($v) => is_string($v) && trim($v) !== ''));
        if ($list === []) {
            return true;
        }
        return $ip !== null && IpUtils::checkIp($ip, array_map('trim', $list));
    }

    /** @return list<int> */
    public function pcIds(): array
    {
        return array_values(array_map('intval', $this->pc_ids ?? []));
    }

    public function allowsPc(int $pcId): bool
    {
        return in_array($pcId, $this->pcIds(), true);
    }

    /** Modul sinyal perubahan yang boleh diketahui klien ini. @return list<string> */
    public function modules(): array
    {
        return array_keys(array_filter(self::MODULE_SCOPES, fn ($scope) => $this->hasScope($scope)));
    }

    public function newWebhookSecret(): string
    {
        return $this->webhook_secret = 'whsec_' . Str::random(40);
    }

    public function logs()
    {
        return $this->hasMany(ApiRequestLog::class);
    }

    public function deliveries()
    {
        return $this->hasMany(ApiWebhookDelivery::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
