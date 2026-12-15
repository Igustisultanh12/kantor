<?php

namespace App\Models;

use App\Support\AksesPemohon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Percakapan pemohon (ADMINTEL) dengan petugas. Pemohon yang sudah masuk dikenali dari aksesnya (kolom pemilik);
 * tamu dari token acak. Yang punya token_hash berarti identitasnya belum terbukti.
 */
class ChatPemohon extends Model
{
    public const MAKS_PESAN = 200;
    public const SIMPAN_HARI = 90;

    protected $table = 'chat_pemohon';
    protected $fillable = ['token_hash', 'pemilik', 'nama', 'no_wa', 'skhpp_id', 'status', 'belum_dibaca', 'petugas_id', 'pesan_terakhir_at'];
    protected $hidden = ['token_hash', 'pemilik'];
    protected $casts = ['no_wa' => 'encrypted', 'belum_dibaca' => 'integer', 'pesan_terakhir_at' => 'datetime'];
    protected $attributes = ['status' => 'terbuka', 'belum_dibaca' => 0];

    public function pesan()
    {
        return $this->hasMany(ChatPemohonPesan::class);
    }

    public function petugas()
    {
        return $this->belongsTo(User::class, 'petugas_id');
    }

    public function terverifikasi(): bool
    {
        return $this->pemilik !== null;
    }

    public static function cari(?AksesPemohon $akses, ?string $token): ?self
    {
        if ($akses) {
            return self::where('pemilik', $akses->pemilikChat())->latest('id')->first();
        }

        return $token ? self::where('token_hash', hash('sha256', $token))->first() : null;
    }

    public static function milik(AksesPemohon $akses): self
    {
        $skhpp = $akses->skhpp()->latest('id')->first();

        return self::create([
            'pemilik' => $akses->pemilikChat(),
            'nama' => Str::limit($skhpp?->nama ?? $akses->foto()->first()?->nama ?? $akses->sc()->latest('id')->first()?->nama ?? 'Pemohon', 97),
            'skhpp_id' => $skhpp?->id,
        ]);
    }

    /** @return array{0: self, 1: string} percakapan dan token aslinya (hanya tersedia saat dibuat) */
    public static function tamu(string $nama, ?string $noWa): array
    {
        $token = 'cht_' . Str::random(48);

        return [self::create(['token_hash' => hash('sha256', $token), 'nama' => $nama, 'no_wa' => $noWa]), $token];
    }

    public function dariPemohon(string $isi): void
    {
        $baru = DB::transaction(function () use ($isi) {
            $c = self::whereKey($this->id)->lockForUpdate()->first();
            $this->pesan()->create(['isi' => $isi]);
            $c->update(['status' => 'terbuka', 'belum_dibaca' => $c->belum_dibaca + 1, 'pesan_terakhir_at' => now()]);

            return $c->belum_dibaca === 1;
        });
        // Satu notifikasi sampai petugas membukanya, bukan satu per pesan.
        if ($baru) {
            try {
                AppNotification::notify($this->petugas_id, $this->petugas_id ? null : 'admin', 'Chat pemohon', "{$this->nama} mengirim pesan lewat ADMINTEL.", 'info', "/chat-pemohon?id={$this->id}");
            } catch (\Throwable $e) {
                Log::warning('Gagal mengirim notifikasi chat pemohon: ' . $e->getMessage());
            }
        }
    }

    public function dariPetugas(User $petugas, string $isi): void
    {
        DB::transaction(function () use ($petugas, $isi) {
            $this->pesan()->create(['user_id' => $petugas->id, 'isi' => $isi]);
            $this->update(['status' => 'terbuka', 'belum_dibaca' => 0, 'petugas_id' => $petugas->id, 'pesan_terakhir_at' => now()]);
        });
    }

    /** Pesan terbaru, urut dari yang lama. */
    public function isiPercakapan()
    {
        return $this->pesan()->with('petugas:id,name')->latest('id')->limit(self::MAKS_PESAN)->get()->reverse()->values();
    }

    /** Anggota Sintel hanya membuka Tracking SC & SP Jaga (sama dengan menu samping). */
    public static function bolehMembalas(?User $u): bool
    {
        return $u && strtolower(preg_replace('/[\s_-]+/', '', (string) $u->role)) !== 'anggotasintel'
            && ($u->role === 'admin' || !str_contains(strtolower((string) $u->jabatan), 'anggota sintel'));
    }
}
