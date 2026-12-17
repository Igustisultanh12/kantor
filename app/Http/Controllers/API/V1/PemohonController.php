<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SkhppPhotoRequestController;
use App\Http\Middleware\ApiClientAuth;
use App\Models\AppNotification;
use App\Models\ScSubmission;
use App\Models\Skhpp;
use App\Models\SkhppPhotoRequest;
use App\Services\PdfWatermarkService;
use App\Support\AksesPemohon;
use App\Support\ApiSync;
use App\Support\IdentitasPemohon;
use App\Support\ScBerkas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * API untuk ADMINTEL (hak pemohon.access). Setiap data diambil lewat AksesPemohon: hanya milik pemohon yang
 * nomor identitas dan tanggal lahirnya cocok. Nama petugas, nomor HP, dan path berkas tidak pernah dikirim.
 */
class PemohonController extends Controller
{
    private const MAKS_DATA = 10;

    // ---------------------------------------------------------------- akses

    public function masuk(Request $request): JsonResponse
    {
        $d = $request->validate([
            'nomor' => 'required|string|max:50',
            'tanggal_lahir' => 'required|date_format:Y-m-d',
        ]);

        return $this->jawabanAkses(AksesPemohon::masuk(ApiSync::client($request)->id, $d['nomor'], $d['tanggal_lahir'], $this->ipPemohon($request)));
    }

    public function qr(Request $request): JsonResponse
    {
        $d = $request->validate(['token' => 'required|string|max:100']);

        return $this->jawabanAkses(AksesPemohon::dariQr(ApiSync::client($request)->id, $d['token'], $this->ipPemohon($request)));
    }

    public function keluar(Request $request): JsonResponse
    {
        AksesPemohon::cabut($request->header('X-Pemohon-Akses'));

        return response()->json(['status' => 'success']);
    }

    private function jawabanAkses(array $hasil): JsonResponse
    {
        return match ($hasil['status']) {
            'ok' => $this->data(['token' => $hasil['token'], 'berlaku_detik' => AksesPemohon::MASA_DIAM_DETIK]),
            'terkunci' => ApiClientAuth::error(429, 'terkunci', 'Terlalu banyak percobaan.', ['tunggu' => $hasil['tunggu']])->header('Retry-After', (string) $hasil['tunggu']),
            'terkirim' => ApiClientAuth::error(410, 'sudah_terkirim', 'Foto sudah diterima.', ['oleh' => $hasil['oleh']]),
            'tidak_berlaku' => ApiClientAuth::error(410, 'link_tidak_berlaku', 'Link sudah tidak berlaku.'),
            default => ApiClientAuth::error(404, 'belum_terinput', 'Data belum terinput.'),
        };
    }

    /** IP pemohon diteruskan ADMINTEL; hanya dipakai untuk menghitung percobaan. */
    private function ipPemohon(Request $request): ?string
    {
        return filter_var($request->header('X-Pemohon-Ip'), FILTER_VALIDATE_IP) ?: null;
    }

    // ---------------------------------------------------------------- beranda

    public function ringkasan(Request $request): JsonResponse
    {
        $a = $this->akses($request);
        $foto = $a->foto();
        if ($a->dariLinkQr()) {
            return $this->data(['nama' => $foto->first()?->nama, 'dari_qr' => true, 'sc' => null, 'skhpp' => null, 'foto' => $this->ringkasanFoto($a, $foto)]);
        }
        $sc = $a->sc()->latest('id')->first();
        $skhpp = $a->skhpp()->latest('id')->first();

        return $this->data([
            'nama' => $skhpp?->nama ?? $foto->first()?->nama ?? $sc?->nama,
            'dari_qr' => false,
            'sc' => $sc ? ['tahap' => (int) $sc->current_stage, 'judul' => $sc->stage_title, 'status' => $sc->status] : null,
            'skhpp' => $skhpp ? ['status' => $skhpp->status, 'tinjauan' => $skhpp->tinjauan_status] : null,
            'foto' => $this->ringkasanFoto($a, $foto),
        ]);
    }

    /** "oleh" = pengunggah foto terbaru yang sudah masuk: pemohon atau petugas. */
    private function ringkasanFoto(AksesPemohon $a, $foto): ?array
    {
        if ($foto->isEmpty()) {
            $ada = $a->fotoDiSkhpp();
            return $ada ? ['menunggu' => 0, 'diterima' => 1, 'oleh' => $ada['oleh']] : null;
        }
        $diterima = $foto->where('status', '!=', 'menunggu_foto');

        return ['menunggu' => $foto->count() - $diterima->count(), 'diterima' => $diterima->count(), 'oleh' => $diterima->first()?->pengunggah()];
    }

    // ---------------------------------------------------------------- Tracking SC

    public function sc(Request $request): JsonResponse
    {
        $daftar = $this->aksesPenuh($request)->sc()->with('logs')->latest('id')->limit(self::MAKS_DATA)->get();
        $daftar->each->checkAndPurgeExpiredPreview();

        return $this->data([
            'tahapan' => array_map(fn ($t) => ['id' => $t['id'], 'judul' => $t['title'], 'keterangan' => $t['desc'], 'bagian' => $t['category']], array_values(ScSubmission::STAGES)),
            'pengajuan' => $daftar->map(fn (ScSubmission $s) => [
                'id' => $s->id,
                'nama' => $s->nama,
                'kode' => $s->tracking_code,
                'kesatuan' => $s->kesatuan,
                'keperluan' => $s->keperluan,
                'tahap' => (int) $s->current_stage,
                'status' => $s->status,
                'nomor_skhpp' => $s->nomor_skhpp,
                'nomor_sc' => $s->nomor_sc,
                'catatan' => $s->catatan_petugas,
                'sudah_diambil' => (bool) $s->is_taken,
                'pratinjau_jam' => $s->is_sc_preview_available ? $s->sc_preview_remaining_hours : null,
                'riwayat' => $s->logs->map(fn ($l) => ['tahap' => (int) $l->stage, 'judul' => $l->stage_title, 'waktu' => ApiSync::iso($l->created_at)])->values(),
                'dibuat' => ApiSync::iso($s->created_at),
            ]),
        ]);
    }

    public function scPratinjau(Request $request, int $id)
    {
        $s = $this->aksesPenuh($request)->sc()->whereKey($id)->first();
        if (!$s) {
            return $this->tidakAda();
        }
        if ($s->checkAndPurgeExpiredPreview() || !$s->is_sc_preview_available || !ScBerkas::disk($s->file_sc_preview)) {
            return ApiClientAuth::error(410, 'pratinjau_berakhir', 'Pratinjau SC sudah tidak tersedia.');
        }
        $path = PdfWatermarkService::applyWatermark($s->file_sc_preview);
        // Tanpa watermark, naskah SC tidak boleh keluar.
        if (!$path || !str_starts_with(basename($path), 'wm_')) {
            return ApiClientAuth::error(503, 'pratinjau_gagal', 'Pratinjau belum bisa ditampilkan.');
        }

        return ScBerkas::respons($path, 'PETINJAU_SC.pdf');
    }

    // ---------------------------------------------------------------- Foto SKHPP

    public function foto(Request $request): JsonResponse
    {
        $a = $this->akses($request);
        $foto = $a->foto();
        if ($foto->isEmpty() && $ada = $a->fotoDiSkhpp()) {
            return $this->data([['id' => null, 'nama' => $ada['skhpp']->nama, 'status' => 'foto_diterima', 'oleh' => $ada['oleh'], 'label' => [], 'izin' => null]]);
        }

        return $this->data($foto->map(fn (SkhppPhotoRequest $r) => [
            'id' => $r->id,
            'nama' => $r->nama,
            'status' => $r->status === 'menunggu_foto' ? 'menunggu_foto' : 'foto_diterima',
            'oleh' => $r->status === 'menunggu_foto' ? null : $r->pengunggah(),
            'label' => array_values(array_filter($r->labelFoto())),
            'izin' => $r->status === 'menunggu_foto' ? AksesPemohon::izinUnggah($r) : null,
        ])->values());
    }

    /** Cukup izin unggah (bukan token akses), supaya antrean ADMINTEL bisa mencoba lagi setelah sesi pemohon berakhir. */
    public function unggahFoto(Request $request, int $id): JsonResponse
    {
        $izin = $request->header('X-Pemohon-Izin');
        $r = SkhppPhotoRequest::find($id);
        if (!$r || !AksesPemohon::izinCocok($izin, $r)) {
            return ApiClientAuth::error(410, 'izin_tidak_berlaku', 'Izin unggah sudah tidak berlaku.');
        }
        $aturan = SkhppPhotoRequestController::ATURAN_FOTO;
        $request->validate([
            'foto_1' => 'required|' . $aturan,
            'foto_2' => ($r->is_pernikahan ? 'required|' : 'nullable|') . $aturan,
        ]);

        // Kunci baris: kiriman ganda atau "link baru" yang bersamaan tidak bisa sama-sama lolos.
        $hasil = DB::transaction(function () use ($r, $request, $izin) {
            $baris = SkhppPhotoRequest::whereKey($r->id)->lockForUpdate()->first();
            if (!$baris || !AksesPemohon::izinCocok($izin, $baris)) {
                return 'tidak_berlaku';
            }
            if ($baris->status !== 'menunggu_foto') {
                // Kiriman ulang karena jawaban pertama hilang di jaringan: fotonya memang sudah masuk.
                return $baris->uploaded_via === 'pemohon' && $baris->status !== 'batal' ? 'ok' : 'tidak_berlaku';
            }
            SkhppPhotoRequestController::simpanFoto($baris, $request, 'pemohon');
            return 'ok';
        });

        return $hasil === 'ok'
            ? response()->json(['status' => 'success'])
            : ApiClientAuth::error(410, 'izin_tidak_berlaku', 'Izin unggah sudah tidak berlaku.');
    }

    // ---------------------------------------------------------------- Review data SKHPP

    public function skhpp(Request $request): JsonResponse
    {
        return $this->data($this->aksesPenuh($request)->skhpp()->latest('id')->limit(self::MAKS_DATA)->get()->map(fn (Skhpp $s) => [
            'id' => $s->id,
            'status' => $s->status,
            'nomor_skhpp' => $s->status === 'approved' ? $s->nomor_skhpp : null,
            'bisa_ditinjau' => $s->status === 'pending',
            'versi' => $s->versiTinjauan(),
            'tinjauan' => $s->tinjauan_status,
            'tinjauan_catatan' => $s->tinjauan_catatan,
            'tinjauan_waktu' => ApiSync::iso($s->tinjauan_at),
            'baris' => $this->barisTinjauan($s),
            'diajukan' => ApiSync::iso($s->submitted_at ?? $s->created_at),
        ]));
    }

    public function tinjauan(Request $request, int $id): JsonResponse
    {
        $label = array_column($this->barisTinjauan(new Skhpp()), 'label', 'kunci');
        $d = $request->validate([
            'versi' => 'required|string|size:64',
            'hasil' => 'required|in:benar,koreksi',
            'koreksi' => 'required_if:hasil,koreksi|array|max:15',
            'koreksi.*.kunci' => ['required', 'distinct', Rule::in(array_keys($label))],
            'koreksi.*.isi' => 'required|string|max:500',
        ]);
        $akses = $this->aksesPenuh($request);

        return DB::transaction(function () use ($akses, $id, $d, $label) {
            $s = $akses->skhpp()->whereKey($id)->lockForUpdate()->first();
            if (!$s) {
                return $this->tidakAda();
            }
            if ($s->status !== 'pending') {
                return ApiClientAuth::error(409, 'tidak_bisa_ditinjau', 'SKHPP ini sudah tidak bisa diperiksa.');
            }
            if (!hash_equals($s->versiTinjauan(), $d['versi'])) {
                return ApiClientAuth::error(409, 'data_berubah', 'Data baru saja diubah petugas.');
            }
            $koreksi = $d['hasil'] === 'koreksi';
            $s->forceFill([
                'tinjauan_status' => $d['hasil'],
                'tinjauan_catatan' => $koreksi ? collect($d['koreksi'])->map(fn ($k) => "{$label[$k['kunci']]}: " . trim($k['isi']))->implode("\n") : null,
                'tinjauan_at' => now(),
            ]);
            // Kiriman yang sama dua kali (tombol ditekan ganda): tidak perlu notifikasi kedua.
            if (!$s->isDirty(['tinjauan_status', 'tinjauan_catatan'])) {
                return response()->json(['status' => 'success']);
            }
            $s->save();
            DB::afterCommit(fn () => $this->kabariPetugas($s, $koreksi));

            return response()->json(['status' => 'success']);
        });
    }

    /** @return list<array{kunci: string, label: string, isi: string}> */
    private function barisTinjauan(Skhpp $s): array
    {
        $pangkat = trim((string) preg_replace('/\s*\b(NRP|NIP)\b.*$/i', '', (string) $s->pangkat_korps_nrp));

        return [
            ['kunci' => 'nama', 'label' => 'Nama', 'isi' => (string) $s->nama],
            ['kunci' => 'nomor', 'label' => 'Nomor identitas', 'isi' => $s->jenisIdentitasNaskah() . ' ' . IdentitasPemohon::samarkan(IdentitasPemohon::nomorSkhpp($s))],
            ['kunci' => 'pangkat', 'label' => 'Pangkat / Golongan', 'isi' => $pangkat ?: '-'],
            ['kunci' => 'jabatan', 'label' => 'Jabatan / Pekerjaan', 'isi' => (string) $s->jabatan_pekerjaan],
            ['kunci' => 'tempat_lahir', 'label' => 'Tempat lahir', 'isi' => (string) $s->tempat_lahir],
            ['kunci' => 'tanggal_lahir', 'label' => 'Tanggal lahir', 'isi' => (string) $s->tanggal_lahir?->locale('id')->isoFormat('D MMMM Y')],
            ['kunci' => 'jenis_kelamin', 'label' => 'Jenis kelamin', 'isi' => (string) $s->jenis_kelamin],
            ['kunci' => 'agama', 'label' => 'Agama / Kepercayaan', 'isi' => (string) $s->agama],
            ['kunci' => 'alamat', 'label' => 'Alamat', 'isi' => (string) $s->alamat],
            ['kunci' => 'peruntukan', 'label' => 'Peruntukan', 'isi' => (string) $s->peruntukan],
        ];
    }

    private function kabariPetugas(Skhpp $s, bool $koreksi): void
    {
        try {
            AppNotification::notify(
                $s->submitted_by,
                $s->submitted_by ? null : 'admin',
                $koreksi ? 'Pemohon mengirim koreksi data SKHPP' : 'Pemohon menyatakan data SKHPP benar',
                $koreksi ? "{$s->nama} meminta perbaikan data. Buka detail SKHPP untuk melihat koreksinya." : "{$s->nama} sudah memeriksa datanya di ADMINTEL.",
                $koreksi ? 'warning' : 'success',
                "/skhpp/{$s->id}",
            );
        } catch (\Throwable $e) {
            Log::warning('Gagal mengirim notifikasi tinjauan SKHPP: ' . $e->getMessage());
        }
    }

    // ---------------------------------------------------------------- bantuan

    private function akses(Request $request): AksesPemohon
    {
        $a = AksesPemohon::baca(ApiSync::client($request)->id, $request->header('X-Pemohon-Akses'));
        if (!$a) {
            abort(ApiClientAuth::error(401, 'akses_berakhir', 'Sesi pemohon sudah berakhir.'));
        }
        return $a;
    }

    /** Akses dari QR hanya untuk foto, tidak membuka SC atau data SKHPP. */
    private function aksesPenuh(Request $request): AksesPemohon
    {
        $a = $this->akses($request);
        if ($a->dariLinkQr()) {
            abort(ApiClientAuth::error(403, 'akses_terbatas', 'Akses dari QR hanya untuk mengunggah foto.'));
        }
        return $a;
    }

    private function data(mixed $data): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $data])->header('Cache-Control', 'private, no-store');
    }

    private function tidakAda(): JsonResponse
    {
        return ApiClientAuth::error(404, 'not_found', 'Data tidak ditemukan.');
    }
}
