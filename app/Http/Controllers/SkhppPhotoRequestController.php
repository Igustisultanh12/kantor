<?php

namespace App\Http\Controllers;

use App\Models\ScSubmission;
use App\Models\Skhpp;
use App\Models\SkhppPhotoRequest;
use App\Support\AksesPemohon;
use App\Support\IdentitasPemohon;
use App\Support\SkhppFoto;
use App\Support\TrackingSc;
use App\Support\TrackingWa;
use App\Support\UndanganFotoWa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Petugas SKHPP: permintaan pas foto yang diunggah pemohon lewat QR/link sekali pakai. */
class SkhppPhotoRequestController extends Controller
{
    public const ATURAN_FOTO = 'image|mimes:jpeg,jpg,png|max:10240';

    /** 08..., 62..., atau +62...; spasi dan strip boleh. */
    private const ATURAN_WA = ['nullable', 'string', 'max:25', 'regex:/^\s*(\+?62|0)[\s-]?8(?:[\s-]?\d){7,12}\s*$/'];
    private const PESAN_WA = ['no_wa.regex' => 'Nomor WhatsApp tidak benar. Contoh: 081234567890.'];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nama' => 'required|string|max:255',
            // Kunci masuk pemohon di ADMINTEL: nomor identitas + tanggal lahir.
            'jenis_identitas' => 'required|in:NRP,NIP,NIM,NIK',
            'nomor_identitas' => ['required', 'string', 'max:50', function ($attr, $value, $fail) use ($request) {
                if (IdentitasPemohon::normal((string) $value, (string) $request->input('jenis_identitas')) === null) {
                    $fail('Nomor identitas terlalu pendek atau tidak berisi angka.');
                }
            }],
            'tanggal_lahir' => 'required|date_format:Y-m-d|before:today',
            'no_wa' => self::ATURAN_WA,
            // Data surat boleh kosong: diisi petugas nanti di form SKHPP.
            'pengantar_dari' => 'nullable|string|max:255',
            'pengantar_nomor' => 'nullable|string|max:255',
            'pengantar_tanggal' => 'nullable|date',
            'kegiatan' => 'nullable|string|max:255',
            'is_pernikahan' => 'required|boolean',
            'format' => 'required|in:dinas,perusahaan',
            // Jenis Surat harus milik kategori Agenda Surat format terpilih (SKHPP-D / SKHPP-P).
            'letter_sub_category_id' => ['nullable', 'integer', function ($attr, $value, $fail) use ($request) {
                $kode = $request->input('format') === 'perusahaan' ? 'SKHPP-P' : 'SKHPP-D';
                $cocok = \App\Models\SubCategory::whereKey($value)
                    ->whereHas('category', fn ($q) => $q->where('code', $kode))->exists();
                if (!$cocok) {
                    $fail('Jenis surat tidak sesuai dengan format SKHPP yang dipilih.');
                }
            }],
        ], self::PESAN_WA);

        $r = SkhppPhotoRequest::create([...$data, 'status' => 'menunggu_foto', 'created_by' => $request->user()->id]);
        $r->issueLink();
        TrackingSc::linkFotoDibuat($r);
        UndanganFotoWa::kirim($r);

        return response()->json($r->fresh()->toPetugasArray());
    }

    /** Pemohon terkunci karena terlalu banyak salah mengisi nomor/tanggal lahir di ADMINTEL. */
    public function bukaKunci(Request $request): JsonResponse
    {
        AksesPemohon::bukaKunci($request->validate(['nomor' => 'required|string|max:50'])['nomor']);

        return response()->json(['ok' => true]);
    }

    public function show(SkhppPhotoRequest $photoRequest): JsonResponse
    {
        return response()->json($photoRequest->toPetugasArray());
    }

    /** Pas foto yang sudah diunggah, untuk pratinjau petugas. */
    public function foto(SkhppPhotoRequest $photoRequest, int $nomor)
    {
        return SkhppFoto::respons($photoRequest->{"foto_{$nomor}"});
    }

    public function relink(SkhppPhotoRequest $photoRequest): JsonResponse
    {
        $this->terkunci($photoRequest, fn (SkhppPhotoRequest $r) => $r->issueLink());
        UndanganFotoWa::kirim($photoRequest->fresh());

        return response()->json($photoRequest->fresh()->toPetugasArray());
    }

    /** Minta foto ulang: hapus foto lama dari server, kembali menunggu foto, dan buat link baru. */
    public function requestAgain(SkhppPhotoRequest $photoRequest): JsonResponse
    {
        $this->terkunci($photoRequest, function (SkhppPhotoRequest $r) {
            SkhppFoto::hapus([$r->foto_1, $r->foto_2]);
            $r->forceFill([
                'foto_1' => null, 'foto_2' => null, 'uploaded_at' => null, 'uploaded_via' => null, 'status' => 'menunggu_foto',
            ])->save();
            $r->issueLink();
        });
        TrackingSc::fotoDimintaUlang($photoRequest->fresh());
        UndanganFotoWa::kirim($photoRequest->fresh(), ulang: true);

        return response()->json($photoRequest->fresh()->toPetugasArray());
    }

    /**
     * Perbaiki nomor WhatsApp pemohon dan (kecuali kirim = false) kirim pesannya: petunjuk mengunggah foto selama
     * foto belum ada, posisi berkas (tracking) bila foto sudah masuk.
     */
    public function kirimWa(Request $request, SkhppPhotoRequest $photoRequest): JsonResponse
    {
        [$no, $kirim] = $this->isianWa($request);
        $this->terkunci($photoRequest, function (SkhppPhotoRequest $r) use ($no, $kirim) {
            $r->forceFill(['no_wa' => $no])->save();
            if ($kirim && $r->status === 'menunggu_foto' && !$r->linkTerbuka()) {
                $r->issueLink(); // link kedaluwarsa: jangan kirim petunjuk tanpa link yang berlaku
            }
        });
        $r = $photoRequest->fresh();
        TrackingSc::nomorDiubah($r);

        $hasil = null; // petunjuk foto dikirim setelah respons; hasilnya dibaca panel lewat wa_status
        if ($kirim && $r->status === 'menunggu_foto') {
            UndanganFotoWa::kirim($r);
        } elseif ($kirim) {
            $hasil = $this->kirimTracking(TrackingSc::berkasFoto($r));
        }

        return response()->json([...$r->fresh()->toPetugasArray(), 'wa_hasil' => $hasil]);
    }

    /** Nomor WhatsApp pemohon dari SKHPP yang sudah dibuat. */
    public function nomorWaSkhpp(Skhpp $skhpp): JsonResponse
    {
        return response()->json(['no_wa' => ScSubmission::where('skhpp_id', $skhpp->id)->value('phone')
            ?: SkhppPhotoRequest::where('skhpp_id', $skhpp->id)->first()?->no_wa]);
    }

    /** Seperti kirimWa(), untuk SKHPP yang sudah dibuat: fotonya pasti ada, jadi selalu tracking. */
    public function kirimWaSkhpp(Request $request, Skhpp $skhpp): JsonResponse
    {
        [$no, $kirim] = $this->isianWa($request);
        $sc = TrackingSc::berkasSkhpp($skhpp);
        abort_if(!$sc, 422, 'Berkas ini belum ada di Tracking SC, jadi nomor belum bisa disimpan.');
        $sc->update(['phone' => $no]);
        SkhppPhotoRequest::where('skhpp_id', $skhpp->id)->first()?->update(['no_wa' => $no]);

        return response()->json(['no_wa' => $no, 'wa_hasil' => $kirim ? $this->kirimTracking($sc) : null]);
    }

    /** @return array{string, bool} nomor dan apakah pesannya dikirim */
    private function isianWa(Request $request): array
    {
        $data = $request->validate(['no_wa' => ['required', ...self::ATURAN_WA], 'kirim' => 'sometimes|boolean'],
            self::PESAN_WA + ['no_wa.required' => 'Isi nomor WhatsApp pemohon.']);

        return [trim($data['no_wa']), $request->boolean('kirim', true)];
    }

    private function kirimTracking(?ScSubmission $sc): string
    {
        abort_if(!$sc, 422, 'Nomor tersimpan, tetapi berkas ini belum ada di Tracking SC sehingga pesan tidak dikirim.');

        return TrackingWa::kirim($sc);
    }

    /** Petugas melewati QR dan mengunggah foto sendiri. */
    public function upload(Request $request, SkhppPhotoRequest $photoRequest): JsonResponse
    {
        $this->pastikanTerbuka($photoRequest);
        $request->validate([
            'foto_1' => 'required|' . self::ATURAN_FOTO,
            'foto_2' => ($photoRequest->is_pernikahan ? 'required|' : 'nullable|') . self::ATURAN_FOTO,
        ]);

        $this->terkunci($photoRequest, fn (SkhppPhotoRequest $r) => self::simpanFoto($r, $request, 'petugas'));

        return response()->json($photoRequest->fresh()->toPetugasArray());
    }

    public function destroy(SkhppPhotoRequest $photoRequest): JsonResponse
    {
        $this->terkunci($photoRequest, function (SkhppPhotoRequest $r) {
            SkhppFoto::hapus([$r->foto_1, $r->foto_2]);
            $r->forceFill(['status' => 'batal', 'foto_1' => null, 'foto_2' => null])->save();
            $r->consumeLink();
        });
        TrackingSc::fotoDibatalkan($photoRequest);

        return response()->json(['ok' => true]);
    }

    /**
     * Jalankan aksi pada baris yang dikunci dan dicek ulang statusnya. Tanpa ini, aksi yang bersamaan dengan
     * "Lanjutkan ke SKHPP" bisa menghapus foto yang sudah dipakai SKHPP.
     */
    private function terkunci(SkhppPhotoRequest $r, \Closure $aksi): void
    {
        DB::transaction(function () use ($r, $aksi) {
            $baris = SkhppPhotoRequest::whereKey($r->id)->lockForUpdate()->first();
            abort_if(!$baris, 404);
            $this->pastikanTerbuka($baris);
            $aksi($baris);
        });
    }

    /** Simpan foto baru, hapus foto lama, tandai diterima, dan habiskan link. Dipakai juga oleh halaman pemohon. */
    public static function simpanFoto(SkhppPhotoRequest $r, Request $request, string $via): void
    {
        $lama = [$r->foto_1, $r->foto_2];
        $r->forceFill([
            'foto_1' => SkhppFoto::simpan($request->file('foto_1')),
            'foto_2' => $r->is_pernikahan ? SkhppFoto::simpan($request->file('foto_2')) : null,
            'uploaded_via' => $via,
            'uploaded_at' => now(),
            'status' => 'foto_diterima',
        ])->save();
        $r->consumeLink();
        TrackingSc::fotoDiterima($r);
        SkhppFoto::hapus($lama);
    }


    private function pastikanTerbuka(SkhppPhotoRequest $r): void
    {
        abort_unless(in_array($r->status, SkhppPhotoRequest::STATUS_TERBUKA, true), 422, 'Permintaan foto ini sudah selesai atau dibatalkan.');
    }
}
