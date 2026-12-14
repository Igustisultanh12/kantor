<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ApiClientAuth;
use App\Models\Letter;
use App\Models\ScSubmission;
use App\Models\Skhpp;
use App\Support\ApiPayload;
use App\Support\ApiSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * API Integrasi: data baca saja (Surat & Agenda, SKHPP, Pengajuan SC) untuk sinkron aplikasi luar.
 * Hak (scope) ditegakkan di route (middleware api.client:<scope>); aturan RAHASIA ada di ApiPayload.
 */
class DataController extends Controller
{
    // ---------------------------------------------------------------- Surat

    public function letters(Request $request): JsonResponse
    {
        $q = ApiPayload::lettersQuery(ApiSync::client($request))->with(ApiPayload::letterWith());
        if ($type = $request->query('type')) {
            $q->where('type', (string) $type);
        }
        return ApiSync::page($q, $request, fn (Letter $l) => ApiPayload::letter($l));
    }

    public function letter(Request $request, int $id): JsonResponse
    {
        $letter = ApiPayload::lettersQuery(ApiSync::client($request))->with(ApiPayload::letterWith())->find($id);
        return $letter ? $this->one(ApiPayload::letter($letter)) : $this->notFound();
    }

    public function letterIds(Request $request): JsonResponse
    {
        return $this->ids(ApiPayload::lettersQuery(ApiSync::client($request)));
    }

    public function letterFile(Request $request, int $id)
    {
        $client = ApiSync::client($request);
        if (!$client->include_files) {
            return $this->filesDisabled();
        }
        $letter = ApiPayload::lettersQuery($client)->find($id);
        if (!$letter) {
            return $this->notFound();
        }
        // Sama dengan web: sebelum Komandan mendisposisi, berkas surat masuk belum boleh dibuka pihak lain.
        if ($letter->isAwaitingDisposition()) {
            return ApiClientAuth::error(403, 'awaiting_disposition', 'Surat masuk ini masih menunggu disposisi Komandan.');
        }
        foreach (['local', 'public'] as $disk) {
            if ($letter->file_path && Storage::disk($disk)->exists($letter->file_path)) {
                return $this->file(Storage::disk($disk)->path($letter->file_path), 'surat-' . $letter->id . '.pdf', 'application/pdf');
            }
        }
        return ApiClientAuth::error(404, 'file_not_found', 'Berkas surat tidak tersedia.');
    }

    public function letterNumbers(Request $request): JsonResponse
    {
        $q = ApiPayload::letterNumbersQuery(ApiSync::client($request))->with('category:id,name,code');
        return ApiSync::page($q, $request, fn ($n) => ApiPayload::letterNumber($n));
    }

    public function letterNumber(Request $request, int $id): JsonResponse
    {
        $n = ApiPayload::letterNumbersQuery(ApiSync::client($request))->with('category:id,name,code')->find($id);
        return $n ? $this->one(ApiPayload::letterNumber($n)) : $this->notFound();
    }

    public function letterNumberIds(Request $request): JsonResponse
    {
        return $this->ids(ApiPayload::letterNumbersQuery(ApiSync::client($request)));
    }

    // ---------------------------------------------------------------- SKHPP

    public function skhppIndex(Request $request): JsonResponse
    {
        $q = Skhpp::query()->with('members');
        if ($status = $request->query('status')) {
            $q->where('status', (string) $status);
        }
        return ApiSync::page($q, $request, fn (Skhpp $s) => ApiPayload::skhpp($s));
    }

    public function skhpp(int $id): JsonResponse
    {
        $s = Skhpp::with('members')->find($id);
        return $s ? $this->one(ApiPayload::skhpp($s)) : $this->notFound();
    }

    public function skhppIds(): JsonResponse
    {
        return $this->ids(Skhpp::query());
    }

    public function skhppFile(Request $request, int $id)
    {
        if (!ApiSync::client($request)->include_files) {
            return $this->filesDisabled();
        }
        $s = Skhpp::with('members')->find($id);
        if (!$s) {
            return $this->notFound();
        }
        if ($s->status !== 'approved') {
            return ApiClientAuth::error(404, 'file_not_found', 'Naskah SKHPP baru tersedia setelah disetujui.');
        }
        $name = 'skhpp-' . $s->id . '.pdf';
        $signed = $s->getRawOriginal('signed_file');
        if ($signed && Storage::disk('local')->exists($signed)) {
            return $this->file(Storage::disk('local')->path($signed), $name, Storage::disk('local')->mimeType($signed) ?: 'application/pdf');
        }
        $pdf = \App\Support\SkhppPdf::buat($s)->output();
        return response($pdf, 200, $this->fileHeaders($name, 'application/pdf') + ['Content-Length' => (string) strlen($pdf)]);
    }

    public function skhppPhoto(Request $request, int $id, int $index)
    {
        if (!ApiSync::client($request)->include_files) {
            return $this->filesDisabled();
        }
        $s = Skhpp::find($id);
        if (!$s) {
            return $this->notFound();
        }
        $path = $index === 1 ? $s->foto_1 : ($index === 2 ? $s->foto_2 : null);
        if (!$path || !Storage::disk('public')->exists($path)) {
            return ApiClientAuth::error(404, 'file_not_found', 'Foto tidak tersedia.');
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'jpg';
        return $this->file(Storage::disk('public')->path($path), "skhpp-{$s->id}-foto-{$index}.{$ext}", Storage::disk('public')->mimeType($path) ?: 'image/jpeg');
    }

    // ---------------------------------------------------------------- Pengajuan SC

    public function scIndex(Request $request): JsonResponse
    {
        $client = ApiSync::client($request);
        return ApiSync::page(ScSubmission::query()->with('logs'), $request, fn (ScSubmission $s) => ApiPayload::scSubmission($s, $client));
    }

    public function sc(Request $request, int $id): JsonResponse
    {
        $s = ScSubmission::with('logs')->find($id);
        return $s ? $this->one(ApiPayload::scSubmission($s, ApiSync::client($request))) : $this->notFound();
    }

    public function scIds(): JsonResponse
    {
        return $this->ids(ScSubmission::query());
    }

    // ---------------------------------------------------------------- bantuan

    private function one(array $data): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $data, 'server_time' => now()->toIso8601String()]);
    }

    private function ids($query): JsonResponse
    {
        $table = $query->getModel()->getTable();
        return response()->json([
            'status' => 'success',
            'ids' => $query->orderBy("{$table}.id")->pluck("{$table}.id")->map(fn ($id) => (int) $id)->values(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    private function notFound(): JsonResponse
    {
        return ApiClientAuth::error(404, 'not_found', 'Data tidak ditemukan.');
    }

    private function filesDisabled(): JsonResponse
    {
        return ApiClientAuth::error(403, 'files_disabled', 'Klien API ini tidak diizinkan mengunduh berkas. Minta Admin mengaktifkan "Sertakan berkas".');
    }

    private function fileHeaders(string $name, string $mime): array
    {
        return [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
    }

    private function file(string $path, string $name, string $mime)
    {
        return response()->file($path, $this->fileHeaders($name, $mime));
    }
}
