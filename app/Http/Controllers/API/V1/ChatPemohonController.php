<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ApiClientAuth;
use App\Models\ChatPemohon;
use App\Support\AksesPemohon;
use App\Support\ApiSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Live chat untuk ADMINTEL (hak pemohon.access). Pemohon yang sudah masuk memakai X-Pemohon-Akses, tamu memakai
 * X-Pemohon-Chat. Nama petugas tidak dikirim.
 */
class ChatPemohonController extends Controller
{
    public function tampil(Request $request): JsonResponse
    {
        $c = ChatPemohon::cari($this->akses($request), $request->header('X-Pemohon-Chat'));

        return $this->data($c);
    }

    public function kirim(Request $request): JsonResponse
    {
        $d = $request->validate([
            'isi' => 'required|string|max:1000',
            'nama' => 'nullable|string|max:100',
            'no_wa' => 'nullable|string|max:25',
        ]);
        $akses = $this->akses($request);
        $token = null;
        $c = ChatPemohon::cari($akses, $request->header('X-Pemohon-Chat'));
        if (!$c && $akses) {
            $c = ChatPemohon::milik($akses);
        } elseif (!$c) {
            if (blank($d['nama'] ?? null)) {
                return ApiClientAuth::error(410, 'chat_berakhir', 'Percakapan sudah berakhir.');
            }
            [$c, $token] = ChatPemohon::tamu($d['nama'], $d['no_wa'] ?? null);
        }
        $c->dariPemohon($d['isi']);

        return $this->data($c->fresh(), $token);
    }

    private function akses(Request $request): ?AksesPemohon
    {
        if (!$request->hasHeader('X-Pemohon-Akses')) {
            return null;
        }
        $a = AksesPemohon::baca(ApiSync::client($request)->id, $request->header('X-Pemohon-Akses'));
        if (!$a) {
            abort(ApiClientAuth::error(401, 'akses_berakhir', 'Sesi pemohon sudah berakhir.'));
        }
        if ($a->dariLinkQr()) {
            abort(ApiClientAuth::error(403, 'akses_terbatas', 'Akses dari QR hanya untuk mengunggah foto.'));
        }

        return $a;
    }

    private function data(?ChatPemohon $c, ?string $token = null): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => [
            'token' => $token,
            'chat' => $c ? [
                'nama' => $c->nama,
                'status' => $c->status,
                'pesan' => $c->isiPercakapan()->map(fn ($p) => ['id' => $p->id, 'dari' => $p->user_id ? 'petugas' : 'pemohon', 'isi' => $p->isi, 'waktu' => ApiSync::iso($p->created_at)]),
            ] : null,
        ]])->header('Cache-Control', 'private, no-store');
    }
}
