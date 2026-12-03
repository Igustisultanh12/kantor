<?php

namespace App\Http\Controllers;

use App\Models\SkhppPhotoRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Petugas SKHPP: permintaan pas foto yang diunggah pemohon lewat QR/link sekali pakai. */
class SkhppPhotoRequestController extends Controller
{
    public const ATURAN_FOTO = 'image|mimes:jpeg,jpg,png|max:10240';

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nama' => 'required|string|max:255',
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
        ]);

        $r = SkhppPhotoRequest::create([...$data, 'status' => 'menunggu_foto', 'created_by' => $request->user()->id]);
        $r->issueLink();

        return response()->json($r->fresh()->toPetugasArray());
    }

    public function show(SkhppPhotoRequest $photoRequest): JsonResponse
    {
        return response()->json($photoRequest->toPetugasArray());
    }

    public function relink(SkhppPhotoRequest $photoRequest): JsonResponse
    {
        $this->terkunci($photoRequest, fn (SkhppPhotoRequest $r) => $r->issueLink());

        return response()->json($photoRequest->fresh()->toPetugasArray());
    }

    /** Minta foto ulang: hapus foto lama dari server, kembali menunggu foto, dan buat link baru. */
    public function requestAgain(SkhppPhotoRequest $photoRequest): JsonResponse
    {
        $this->terkunci($photoRequest, function (SkhppPhotoRequest $r) {
            self::hapusBerkas([$r->foto_1, $r->foto_2]);
            $r->forceFill([
                'foto_1' => null, 'foto_2' => null, 'uploaded_at' => null, 'uploaded_via' => null, 'status' => 'menunggu_foto',
            ])->save();
            $r->issueLink();
        });

        return response()->json($photoRequest->fresh()->toPetugasArray());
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
            self::hapusBerkas([$r->foto_1, $r->foto_2]);
            $r->forceFill(['status' => 'batal', 'foto_1' => null, 'foto_2' => null])->save();
            $r->consumeLink();
        });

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
            'foto_1' => $request->file('foto_1')->store('skhpp_photos', 'public'),
            'foto_2' => $r->is_pernikahan ? $request->file('foto_2')->store('skhpp_photos', 'public') : null,
            'uploaded_via' => $via,
            'uploaded_at' => now(),
            'status' => 'foto_diterima',
        ])->save();
        $r->consumeLink();
        self::hapusBerkas($lama);
    }

    private static function hapusBerkas(array $paths): void
    {
        foreach (array_filter($paths) as $p) {
            Storage::disk('public')->delete($p);
        }
    }

    private function pastikanTerbuka(SkhppPhotoRequest $r): void
    {
        abort_unless(in_array($r->status, SkhppPhotoRequest::STATUS_TERBUKA, true), 422, 'Permintaan foto ini sudah selesai atau dibatalkan.');
    }
}
