<?php

namespace App\Support;

use App\Models\ScSubmission;
use App\Models\ScSubmissionLog;
use App\Models\Skhpp;
use App\Models\SkhppPhotoRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Tracking SC mengikuti proses SKHPP di Denintel:
 * link foto dibuat = tahap 2, foto masuk = 3, naskah SKHPP jadi = 4, disahkan Komandan = 5.
 * Tahap 6 ke atas diatur Sintel lewat menu Tracking SC dan tidak pernah diubah dari sini.
 *
 * Kegagalan di sini hanya dicatat di log: tidak boleh menggagalkan unggah foto atau pengesahan SKHPP.
 * Catatan tahap terlihat oleh pemohon, jadi tidak boleh memuat catatan internal.
 */
class TrackingSc
{
    private const VALIDASI = 2;
    private const PENERBITAN = 3;
    private const MENUNGGU_TTD = 4;
    private const TERBIT = 5;

    private const CATATAN = [
        1 => 'Data pemohon sudah diterima Denintel.',
        2 => 'Berkas sedang divalidasi Denintel. Pemohon diminta mengunggah pas foto.',
        3 => 'Pas foto sudah diterima. SKHPP sedang diproses.',
        4 => 'Naskah SKHPP sudah jadi dan menunggu tanda tangan Komandan.',
        5 => 'SKHPP sudah disahkan Komandan. Berkas dilanjutkan ke Staf Intelijen.',
    ];

    public static function linkFotoDibuat(SkhppPhotoRequest $r): void
    {
        self::jalankan($r, null, self::VALIDASI, bolehMundur: false);
    }

    public static function fotoDimintaUlang(SkhppPhotoRequest $r): void
    {
        self::jalankan($r, null, self::VALIDASI, catatan: 'Pas foto perlu diunggah ulang.');
    }

    public static function fotoDiterima(SkhppPhotoRequest $r): void
    {
        self::jalankan($r, null, self::PENERBITAN, bolehMundur: false);
    }

    public static function skhppDiajukan(Skhpp $s): void
    {
        self::jalankan(null, $s, self::MENUNGGU_TTD);
    }

    public static function skhppDirevisi(Skhpp $s): void
    {
        self::jalankan(null, $s, self::PENERBITAN, catatan: 'Naskah SKHPP sedang diperbaiki Denintel.');
    }

    public static function skhppTerbit(Skhpp $s, string $nomor): void
    {
        self::jalankan(null, $s, self::TERBIT, nomor: $nomor);
    }

    public static function fotoDibatalkan(SkhppPhotoRequest $r): void
    {
        self::lepas(fn () => ScSubmission::where('skhpp_photo_request_id', $r->id)->whereNull('skhpp_id')->first());
    }

    public static function skhppDihapus(int $skhppId): void
    {
        self::lepas(fn () => ScSubmission::where('skhpp_id', $skhppId)->where('current_stage', '<', self::TERBIT)->first());
    }

    /** Masukkan proses yang sudah berjalan tetapi belum ada di tracking. Mengembalikan jumlah berkas baru. */
    public static function sinkronkan(): int
    {
        $sebelum = ScSubmission::count();
        $adaSkhpp = ScSubmission::whereNotNull('skhpp_id')->pluck('skhpp_id')->flip();
        Skhpp::whereIn('status', ['approved', 'pending', 'rejected'])->orderBy('id')->get()->reject(fn ($s) => $adaSkhpp->has($s->id))
            ->each(fn (Skhpp $s) => self::ikuti($s));
        $adaFoto = ScSubmission::whereNotNull('skhpp_photo_request_id')->pluck('skhpp_photo_request_id')->flip();
        SkhppPhotoRequest::whereIn('status', SkhppPhotoRequest::STATUS_TERBUKA)->orderBy('id')->get()->reject(fn ($r) => $adaFoto->has($r->id))
            ->each(fn (SkhppPhotoRequest $r) => $r->status === 'foto_diterima' ? self::fotoDiterima($r) : self::linkFotoDibuat($r));

        return ScSubmission::count() - $sebelum;
    }

    /** Berkas tracking milik SKHPP; SKHPP lama yang belum masuk tracking didaftarkan dulu. */
    public static function berkasSkhpp(Skhpp $s): ?ScSubmission
    {
        $cari = fn () => ScSubmission::where('skhpp_id', $s->id)->first();
        if ($sc = $cari()) {
            return $sc;
        }
        self::ikuti($s);

        return $cari();
    }

    /** Berkas tracking milik permintaan foto yang fotonya sudah masuk. */
    public static function berkasFoto(SkhppPhotoRequest $r): ?ScSubmission
    {
        $cari = fn () => ScSubmission::where('skhpp_photo_request_id', $r->id)->first();
        if ($sc = $cari()) {
            return $sc;
        }
        self::fotoDiterima($r);

        return $cari();
    }

    /** Nomor WhatsApp diperbaiki petugas: pemberitahuan tahap berikutnya harus ke nomor yang baru. */
    public static function nomorDiubah(SkhppPhotoRequest $r): void
    {
        try {
            ScSubmission::where('skhpp_photo_request_id', $r->id)->first()?->update(['phone' => $r->no_wa]);
        } catch (\Throwable $e) {
            Log::warning('Nomor WhatsApp di Tracking SC gagal diperbarui: ' . $e->getMessage());
        }
    }

    private static function ikuti(Skhpp $s): void
    {
        match ($s->status) {
            'approved' => self::skhppTerbit($s, (string) $s->nomor_skhpp),
            'pending' => self::skhppDiajukan($s),
            'rejected' => self::skhppDirevisi($s),
            default => null,
        };
    }

    private static function jalankan(?SkhppPhotoRequest $foto, ?Skhpp $skhpp, int $tahap, bool $bolehMundur = true, ?string $catatan = null, ?string $nomor = null): void
    {
        try {
            DB::transaction(function () use ($foto, $skhpp, $tahap, $bolehMundur, $catatan, $nomor) {
                $foto ??= SkhppPhotoRequest::where('skhpp_id', $skhpp->id)->first();
                $data = array_filter($skhpp ? self::dataSkhpp($skhpp, $foto) : self::dataFoto($foto), 'filled');
                if (empty($data['identifier_number'])) {
                    return; // permintaan foto lama tanpa nomor identitas
                }
                $sc = self::cari($foto, $skhpp, $data);
                if ($sc && !$skhpp && $sc->skhpp_id) {
                    return; // SKHPP-nya sudah dibuat: tahap mengikuti SKHPP, bukan fotonya lagi
                }
                if ($sc && ($sc->current_stage > self::TERBIT || in_array($sc->status, ['ditolak', 'selesai'], true))) {
                    $sc->update(array_filter(['nomor_skhpp' => $nomor, 'skhpp_id' => $skhpp?->id]));
                    return;
                }

                $lama = $sc?->current_stage ?? 0;
                $baru = $bolehMundur ? $tahap : max($tahap, $lama);
                $sc ??= new ScSubmission(['tracking_code' => $kode = 'SC-' . date('Ymd') . '-' . strtoupper(Str::random(5)), 'nomor_resi' => $kode,
                    'status' => 'proses', 'otomatis' => true, 'created_by' => Auth::id()]);
                // Isian yang diketik petugas di Tracking SC tidak ditimpa, hanya dilengkapi.
                $sc->fill($sc->otomatis ? $data : array_filter($data, fn ($k) => blank($sc->getRawOriginal($k)), ARRAY_FILTER_USE_KEY));
                $sc->fill(array_filter(['skhpp_photo_request_id' => $foto?->id, 'skhpp_id' => $skhpp?->id, 'nomor_skhpp' => $nomor]));
                $sc->current_stage = $baru;
                $catatan ??= self::CATATAN[$baru] ?? null;
                if ($baru !== $lama) {
                    $sc->catatan_petugas = $catatan;
                }
                $sc->save();

                foreach ($baru > $lama ? range($lama + 1, $baru) : ($baru < $lama ? [$baru] : []) as $t) {
                    ScSubmissionLog::create([
                        'sc_submission_id' => $sc->id, 'stage' => $t, 'stage_title' => ScSubmission::STAGES[$t]['title'],
                        'notes' => $t === $baru ? $catatan : self::CATATAN[$t],
                        'user_id' => Auth::id(), 'user_name' => Auth::user()?->name ?? 'Sistem',
                    ]);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Tracking SC gagal mengikuti SKHPP: ' . $e->getMessage());
        }
    }

    /** Berkas yang dibuat otomatis ikut hilang bila prosesnya dibatalkan; yang didaftarkan petugas hanya dilepas. */
    private static function lepas(\Closure $cari): void
    {
        try {
            DB::transaction(function () use ($cari) {
                $sc = $cari();
                if (!$sc) {
                    return;
                }
                if ($sc->otomatis && $sc->current_stage < self::TERBIT && !$sc->file_skhpp && !$sc->file_sc_preview) {
                    $sc->logs()->delete();
                    $sc->delete();
                } else {
                    $sc->update(['skhpp_id' => null, 'skhpp_photo_request_id' => null]);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Tracking SC gagal dilepas dari SKHPP: ' . $e->getMessage());
        }
    }

    private static function cari(?SkhppPhotoRequest $foto, ?Skhpp $skhpp, array $data): ?ScSubmission
    {
        return ($skhpp ? ScSubmission::where('skhpp_id', $skhpp->id)->first() : null)
            ?? ($foto ? ScSubmission::where('skhpp_photo_request_id', $foto->id)->first() : null)
            // Orang yang sama sudah terdaftar dan belum punya SKHPP: lanjutkan berkas itu, jangan dobel.
            ?? ScSubmission::where('identitas_hash', IdentitasPemohon::hash($data['identifier_number'], $data['identifier_type']))
                ->whereNull('skhpp_id')->where('current_stage', '<=', self::TERBIT)->whereNotIn('status', ['ditolak', 'selesai'])
                ->where(fn ($q) => $q->whereNull('tanggal_lahir')->orWhereDate('tanggal_lahir', $data['tanggal_lahir'] ?? '0001-01-01'))
                ->latest('id')->first();
    }

    private static function dataFoto(SkhppPhotoRequest $r): array
    {
        return [
            'kategori_sc' => $r->format === 'perusahaan' ? 'perusahaan' : 'dinas',
            'nama' => $r->nama,
            'identifier_type' => strtolower((string) $r->jenis_identitas),
            'identifier_number' => IdentitasPemohon::normal($r->nomor_identitas, $r->jenis_identitas),
            'tanggal_lahir' => $r->tanggal_lahir,
            'phone' => $r->no_wa,
            'keperluan' => $r->kegiatan,
        ];
    }

    private static function dataSkhpp(Skhpp $s, ?SkhppPhotoRequest $foto): array
    {
        $jenis = $s->jenisIdentitasNaskah();

        return [
            'kategori_sc' => $s->kategori_personel === 'perusahaan' ? 'perusahaan' : 'dinas',
            'nama' => $s->nama,
            'pangkat_korps' => $s->pangkat_korps_nrp,
            'identifier_type' => strtolower($jenis),
            'identifier_number' => IdentitasPemohon::normal(IdentitasPemohon::nomorSkhpp($s), $jenis) ?? 'NRP-' . $s->id,
            'tanggal_lahir' => $s->tanggal_lahir?->format('Y-m-d'),
            'kesatuan' => $s->alamat ?: 'Kodaeral V',
            'jabatan' => $s->jabatan_pekerjaan,
            'phone' => $foto?->no_wa,
            'keperluan' => $s->peruntukan,
        ];
    }
}