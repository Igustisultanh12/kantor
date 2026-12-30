<?php

namespace App\Support;

use App\Models\ScSubmission;
use App\Models\Skhpp;
use App\Models\SkhppPhotoRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Akses satu pemohon lewat ADMINTEL. Semua data pemohon hanya boleh diambil lewat query di kelas ini, sehingga
 * kunci API ADMINTEL saja (tanpa nomor + tanggal lahir yang cocok) tidak bisa membuka data siapa pun.
 */
class AksesPemohon
{
    public const MASA_DIAM_DETIK = 15 * 60;
    public const MASA_MAKS_DETIK = 2 * 3600;
    public const MASA_IZIN_JAM = 24;

    /** [jumlah salah, detik] */
    private const BATAS_NOMOR = [[5, 15 * 60], [10, 24 * 3600]];
    private const BATAS_IP = [20, 15 * 60];

    /**
     * @param list<string> $hash  kandidat hash nomor identitas
     * @param ?int $fotoId  terisi bila akses dari QR: hanya membuka satu permintaan foto
     */
    private function __construct(
        private readonly int $klienId,
        private readonly array $hash,
        private readonly ?string $tanggalLahir,
        public readonly ?int $fotoId,
        private readonly int $dibuat,
    ) {
    }

    // ---------------------------------------------------------------- masuk

    /** @return array{status: 'ok', token: string}|array{status: 'tidak_cocok'}|array{status: 'terkunci', tunggu: int} */
    public static function masuk(int $klienId, string $nomor, string $tanggalLahir, ?string $ip): array
    {
        if ($tunggu = max(self::tungguIp($ip), self::tungguNomor($nomor))) {
            return ['status' => 'terkunci', 'tunggu' => $tunggu];
        }

        // Dihitung dulu, baru dicocokkan: puluhan tebakan yang datang bersamaan tidak bisa mendahului hitungan.
        if ($tunggu = self::hitungPercobaan($nomor, $ip)) {
            return ['status' => 'terkunci', 'tunggu' => $tunggu];
        }

        $akses = new self($klienId, IdentitasPemohon::kandidat($nomor), $tanggalLahir, null, now()->timestamp);
        if ($akses->hash === [] || !$akses->punyaData()) {
            return ['status' => 'tidak_cocok'];
        }

        // Berhasil: percobaan ini bukan kesalahan. Hitungan harian tetap menyimpan kesalahan sebelumnya.
        RateLimiter::clear(self::kunciNomor($nomor, 0));
        RateLimiter::decrement(self::kunciNomor($nomor, 1), self::BATAS_NOMOR[1][1]);
        RateLimiter::decrement(self::kunciIp($ip), self::BATAS_IP[1]);

        return ['status' => 'ok', 'token' => $akses->terbitkan()];
    }

    /** Akses dari token QR/link. @return array{status: 'ok', token: string}|array{status: 'terkirim', oleh: string}|array{status: 'tidak_berlaku'}|array{status: 'terkunci', tunggu: int} */
    public static function dariQr(int $klienId, string $tokenQr, ?string $ip): array
    {
        if ($tunggu = self::tungguIp($ip)) {
            return ['status' => 'terkunci', 'tunggu' => $tunggu];
        }
        $r = SkhppPhotoRequest::where('token_hash', hash('sha256', $tokenQr))->first();
        if ($r?->linkTerbuka()) {
            return ['status' => 'ok', 'token' => (new self($klienId, [], null, $r->id, now()->timestamp))->terbitkan()];
        }
        if ($r && in_array($r->status, ['foto_diterima', 'selesai'], true)) {
            return ['status' => 'terkirim', 'oleh' => $r->pengunggah()];
        }
        if (!$r) {
            RateLimiter::hit(self::kunciIp($ip), self::BATAS_IP[1]);
        }

        return ['status' => 'tidak_berlaku'];
    }

    /** Petugas membuka kunci nomor yang terlalu banyak salah. */
    public static function bukaKunci(string $nomor): void
    {
        foreach (array_keys(self::BATAS_NOMOR) as $i) {
            RateLimiter::clear(self::kunciNomor($nomor, $i));
        }
    }

    /** @return int detik menunggu bila percobaan ini sudah melewati batas, 0 bila boleh */
    private static function hitungPercobaan(string $nomor, ?string $ip): int
    {
        $tunggu = 0;
        $batas = [[self::kunciIp($ip), ...self::BATAS_IP]];
        foreach (self::BATAS_NOMOR as $i => [$maks, $detik]) {
            $batas[] = [self::kunciNomor($nomor, $i), $maks, $detik];
        }
        foreach ($batas as [$kunci, $maks, $detik]) {
            if (RateLimiter::hit($kunci, $detik) > $maks) {
                $tunggu = max($tunggu, 1, RateLimiter::availableIn($kunci));
            }
        }
        return $tunggu;
    }

    private static function tungguNomor(string $nomor): int
    {
        $tunggu = 0;
        foreach (self::BATAS_NOMOR as $i => [$maks]) {
            $kunci = self::kunciNomor($nomor, $i);
            if (RateLimiter::tooManyAttempts($kunci, $maks)) {
                $tunggu = max($tunggu, 1, RateLimiter::availableIn($kunci));
            }
        }
        return $tunggu;
    }

    private static function tungguIp(?string $ip): int
    {
        $kunci = self::kunciIp($ip);
        return RateLimiter::tooManyAttempts($kunci, self::BATAS_IP[0]) ? max(1, RateLimiter::availableIn($kunci)) : 0;
    }

    /** Berdasarkan angkanya, supaya "22608", "22608/P", dan "22608-X" berbagi satu hitungan. */
    private static function kunciNomor(string $nomor, int $i): string
    {
        $angka = preg_replace('/\D/', '', $nomor);
        return "pemohon-nomor{$i}:" . IdentitasPemohon::sidik($angka !== '' ? $angka : strtoupper(trim($nomor)));
    }

    private static function kunciIp(?string $ip): string
    {
        return 'pemohon-ip:' . IdentitasPemohon::sidik((string) $ip);
    }

    // ---------------------------------------------------------------- token

    private function terbitkan(): string
    {
        $token = 'pmh_' . Str::random(48);
        $this->simpan($token);
        return $token;
    }

    private function simpan(string $token): void
    {
        $sisa = self::MASA_MAKS_DETIK - (now()->timestamp - $this->dibuat);
        Cache::put(self::kunciToken($token), Crypt::encryptString(json_encode([
            'klien' => $this->klienId, 'hash' => $this->hash, 'lahir' => $this->tanggalLahir, 'foto' => $this->fotoId, 'dibuat' => $this->dibuat,
        ])), max(1, min(self::MASA_DIAM_DETIK, $sisa)));
    }

    /** Token sah milik klien ini; masa berlakunya diperpanjang (paling lama MASA_MAKS_DETIK sejak masuk). */
    public static function baca(int $klienId, ?string $token): ?self
    {
        $isi = $token ? Cache::get(self::kunciToken($token)) : null;
        if (!is_string($isi)) {
            return null;
        }
        $d = json_decode(Crypt::decryptString($isi), true);
        if ($d['klien'] !== $klienId || now()->timestamp - $d['dibuat'] >= self::MASA_MAKS_DETIK) {
            return null;
        }
        $akses = new self($d['klien'], $d['hash'], $d['lahir'], $d['foto'], $d['dibuat']);
        $akses->simpan($token);

        return $akses;
    }

    public static function cabut(?string $token): void
    {
        if ($token) {
            Cache::forget(self::kunciToken($token));
        }
    }

    private static function kunciToken(string $token): string
    {
        return 'pemohon-akses:' . hash('sha256', $token);
    }

    // ---------------------------------------------------------------- data milik pemohon ini

    public function dariLinkQr(): bool
    {
        return $this->fotoId !== null;
    }

    /** Tanda pemilik chat. Hash terakhir = angkanya saja, jadi "22608/P" dan "22608" membuka percakapan yang sama. */
    public function pemilikChat(): string
    {
        return IdentitasPemohon::sidik('chat|' . $this->hash[array_key_last($this->hash)] . '|' . $this->tanggalLahir);
    }

    public function punyaData(): bool
    {
        return $this->skhpp()->exists() || $this->sc()->exists() || $this->foto()->isNotEmpty();
    }

    public function skhpp(): Builder
    {
        return Skhpp::query()->whereIn('identitas_hash', $this->hash)
            ->whereIntegerInRaw('id', self::idLahir(Skhpp::whereIn('identitas_hash', $this->hash), $this->tanggalLahir));
    }

    public function sc(): Builder
    {
        $milik = ScSubmission::whereIn('identitas_hash', $this->hash);
        // Berkas tanpa tanggal lahir memakai tanggal lahir SKHPP yang tertaut.
        $skhppTertaut = Skhpp::whereIn('id', (clone $milik)->whereNull('tanggal_lahir')->whereNotNull('skhpp_id')->pluck('skhpp_id'));

        return ScSubmission::query()->whereIn('identitas_hash', $this->hash)
            ->where(fn ($q) => $q->whereIntegerInRaw('id', self::idLahir($milik, $this->tanggalLahir))
                ->orWhere(fn ($q2) => $q2->whereNull('tanggal_lahir')->whereIntegerInRaw('skhpp_id', self::idLahir($skhppTertaut, $this->tanggalLahir))));
    }

    /** Tanggal lahir tersimpan terenkripsi, jadi dicocokkan di sini. @return list<int> */
    private static function idLahir(Builder $query, ?string $lahir): array
    {
        return $lahir === null ? [] : \App\Casts\Rahasia::idCocok($query, 'tanggal_lahir', fn ($t) => hash_equals($lahir, substr($t, 0, 10)));
    }

    /** Permintaan foto yang masih terbuka (lewat QR: juga yang baru saja selesai). Tanggal lahirnya terenkripsi, jadi dicocokkan di sini. @return Collection<int, SkhppPhotoRequest> */
    public function foto(): Collection
    {
        if ($this->dariLinkQr()) {
            return SkhppPhotoRequest::whereKey($this->fotoId)->whereIn('status', [...SkhppPhotoRequest::STATUS_TERBUKA, 'selesai'])->get();
        }

        return SkhppPhotoRequest::whereIn('identitas_hash', $this->hash)->whereIn('status', SkhppPhotoRequest::STATUS_TERBUKA)->latest('id')->get()
            ->filter(fn ($r) => $r->tanggal_lahir !== null && hash_equals((string) $r->tanggal_lahir, (string) $this->tanggalLahir))->values();
    }

    /** Tidak ada permintaan foto terbuka, tetapi fotonya sudah ada di SKHPP. @return ?array{skhpp: Skhpp, oleh: string} */
    public function fotoDiSkhpp(): ?array
    {
        $s = $this->dariLinkQr() ? null : $this->skhpp()->whereNotNull('foto_1')->latest('id')->first();
        if (!$s) {
            return null;
        }
        // Foto pemohon yang kemudian diganti petugas di formulir berbeda berkasnya.
        $r = SkhppPhotoRequest::where('skhpp_id', $s->id)->where('foto_1', $s->foto_1)->latest('id')->first();

        return ['skhpp' => $s, 'oleh' => $r?->pengunggah() ?? 'petugas'];
    }

    // ---------------------------------------------------------------- izin unggah

    /**
     * Izin mengunggah untuk satu permintaan foto, tetap berlaku walau token akses habis (antrean ADMINTEL).
     * Terikat ke token_hash: "Buat link baru" atau "Minta foto ulang" otomatis membatalkan izin lama.
     */
    public static function izinUnggah(SkhppPhotoRequest $r): string
    {
        return Crypt::encryptString(json_encode([
            'tujuan' => 'unggah-foto-skhpp', 'id' => $r->id, 'hash' => $r->token_hash, 'sampai' => now()->addHours(self::MASA_IZIN_JAM)->timestamp,
        ]));
    }

    public static function izinCocok(?string $izin, SkhppPhotoRequest $r): bool
    {
        try {
            $d = json_decode(Crypt::decryptString((string) $izin), true);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return false;
        }

        return is_array($d) && ($d['tujuan'] ?? null) === 'unggah-foto-skhpp' && $d['id'] === $r->id
            && $r->token_hash !== null && hash_equals($r->token_hash, (string) $d['hash']) && $d['sampai'] > now()->timestamp;
    }
}
