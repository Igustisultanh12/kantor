<?php

namespace App\Http\Controllers;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Setting;
use App\Models\SkhppPhotoRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Halaman publik (tanpa login) untuk pemohon mengunggah pas foto SKHPP lewat link/QR sekali pakai.
 * Hanya nama pemohon dan label foto yang ditampilkan; data surat lain tidak pernah dikirim.
 */
class SkhppFotoPemohonController extends Controller
{
    public function show(Request $request, string $token)
    {
        $r = $this->cari($token);
        $props = ['settings' => $this->settingsPublik(), 'token' => $token];

        if (!$this->linkIniTerbuka($r, $token)) {
            // "Foto sudah diterima" hanya bila foto memang dikirim pemohon lewat link ini (juga setelah SKHPP dibuat).
            $terkirim = $r->uploaded_via === 'pemohon' && in_array($r->status, ['foto_diterima', 'selesai'], true)
                && $r->token_hash === hash('sha256', $token);
            return Inertia::render('Skhpp/FotoPemohon', [...$props, 'state' => $terkirim ? 'terkirim' : 'tidak_berlaku']);
        }

        return Inertia::render('Skhpp/FotoPemohon', [
            ...$props,
            'state' => 'buka',
            'nama' => $r->nama,
            'labelFoto' => $r->labelFoto(),
        ]);
    }

    public function store(Request $request, string $token)
    {
        $r = $this->cari($token);
        $aturan = SkhppPhotoRequestController::ATURAN_FOTO;

        // Validasi sebelum link dihabiskan: berkas salah tidak membuat link hangus.
        if ($this->linkIniTerbuka($r, $token)) {
            $request->validate([
                'foto_1' => 'required|' . $aturan,
                'foto_2' => ($r->is_pernikahan ? 'required|' : 'nullable|') . $aturan,
            ], [
                'foto_1.required' => 'Pilih foto terlebih dahulu.',
                'foto_2.required' => 'Pilih foto calon istri terlebih dahulu.',
                '*.image' => 'Berkas harus berupa foto (JPG atau PNG).',
                '*.mimes' => 'Berkas harus berupa foto (JPG atau PNG).',
                '*.max' => 'Ukuran foto maksimal 10 MB.',
            ]);
        }

        // Kunci baris: dua kiriman bersamaan dengan link yang sama tidak bisa sama-sama lolos.
        $diterima = DB::transaction(function () use ($r, $request, $token) {
            $baris = SkhppPhotoRequest::whereKey($r->id)->lockForUpdate()->first();
            if (!$baris || !$this->linkIniTerbuka($baris, $token)) {
                return false;
            }
            SkhppPhotoRequestController::simpanFoto($baris, $request, 'pemohon');
            return true;
        });

        if (!$diterima) {
            return redirect()->route('foto-skhpp.show', $token)
                ->withErrors(['link' => 'Link sudah tidak berlaku. Minta link baru kepada petugas.']);
        }

        return redirect()->route('foto-skhpp.show', ['token' => $token, 'terkirim' => 1]);
    }

    /** Cari permintaan lewat hash token, termasuk link terpakai atau yang sudah digantikan (untuk pesan yang tepat). */
    private function cari(string $token): SkhppPhotoRequest
    {
        $hash = hash('sha256', $token);
        $r = SkhppPhotoRequest::where('token_hash', $hash)->first()
            ?? SkhppPhotoRequest::where('token_hash_lama', $hash)->first();
        abort_if(!$r, 404);
        return $r;
    }

    /** Link aktif DAN token ini adalah link terbaru (bukan link lama yang sudah digantikan). */
    private function linkIniTerbuka(SkhppPhotoRequest $r, string $token): bool
    {
        return $r->linkTerbuka() && $r->token_hash === hash('sha256', $token);
    }

    private function settingsPublik(): array
    {
        return HandleInertiaRequests::publicSettings(Setting::pluck('value', 'key')->all());
    }
}
