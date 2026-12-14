<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ApiClientAuth;
use App\Models\ApiClient;
use App\Models\Backup;
use App\Models\Pc;
use App\Services\BackupStorageService;
use App\Services\FileSecurityService;
use App\Services\StorageException;
use App\Support\ApiPayload;
use App\Support\ApiSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * API Integrasi: Penyimpanan (PC Backup). Klien hanya melihat PC yang dipilih Admin; PC lain dijawab 404
 * agar keberadaannya tidak bocor. Aturan unggah sama dengan web lewat BackupStorageService.
 */
class StorageController extends Controller
{
    /** Batas unggah langsung (di bawah batas 100 MB Cloudflare). Berkas lebih besar: unggah per potongan. */
    public const DIRECT_MAX_KB = 92160;

    public function __construct(private readonly BackupStorageService $storage)
    {
    }

    // ---------------------------------------------------------------- baca

    public function pcs(Request $request): JsonResponse
    {
        $client = ApiSync::client($request);
        $pcs = Pc::with('user:id,name')->whereIn('id', $client->pcIds())->orderBy('id')->get();
        return response()->json([
            'status' => 'success',
            'data' => $pcs->map(fn ($pc) => ApiPayload::pc($pc))->values(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function items(Request $request, int $pc): JsonResponse
    {
        $pc = $this->pc($request, $pc);
        if (!$pc) {
            return $this->notFound();
        }
        $q = Backup::where('pc_id', $pc->id);
        if (!$request->boolean('recursive')) {
            $parent = $request->query('parent_id');
            if ($parent !== null && $parent !== '' && !Backup::where('pc_id', $pc->id)->where('id', (int) $parent)->where('is_folder', true)->exists()) {
                return $this->notFound('Folder tidak ditemukan.');
            }
            $parent === null || $parent === '' ? $q->whereNull('parent_id') : $q->where('parent_id', (int) $parent);
        }
        return ApiSync::page($q, $request, fn (Backup $b) => ApiPayload::storageItem($b));
    }

    public function ids(Request $request, int $pc): JsonResponse
    {
        $pc = $this->pc($request, $pc);
        if (!$pc) {
            return $this->notFound();
        }
        return response()->json([
            'status' => 'success',
            'ids' => Backup::where('pc_id', $pc->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->values(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $item = $this->item($request, $id);
        if (!$item) {
            return $this->notFound();
        }
        $path = [];
        $seen = [];
        $parentId = $item->parent_id;
        while ($parentId && !isset($seen[$parentId])) {
            $seen[$parentId] = true;
            $folder = Backup::where('pc_id', $item->pc_id)->find($parentId);
            if (!$folder) {
                break;
            }
            array_unshift($path, ['id' => $folder->id, 'name' => $folder->file_name]);
            $parentId = $folder->parent_id;
        }
        return response()->json([
            'status' => 'success',
            'data' => ApiPayload::storageItem($item) + ['path' => $path],
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function download(Request $request, int $id)
    {
        $item = $this->item($request, $id);
        if (!$item) {
            return $this->notFound();
        }
        if ($item->is_folder) {
            return ApiClientAuth::error(422, 'is_folder', 'Folder tidak bisa diunduh langsung. Unduh berkas di dalamnya satu per satu.');
        }
        try {
            $fullPath = FileSecurityService::verifySafeStoragePath($item->file_path);
        } catch (\Throwable) {
            return ApiClientAuth::error(404, 'file_not_found', 'Berkas fisik tidak ditemukan.');
        }
        if (!file_exists($fullPath)) {
            return ApiClientAuth::error(404, 'file_not_found', 'Berkas fisik tidak ditemukan.');
        }

        $etag = '"' . ApiPayload::storageItem($item)['etag'] . '"';
        if ($request->header('If-None-Match') === $etag) {
            return response('', 304, ['ETag' => $etag]);
        }

        $range = $request->server('HTTP_RANGE') ?: $request->header('Range');
        if ($range) {
            // Rentang terbuka "bytes=N-" diminta sampai akhir berkas (melanjutkan unduhan), bukan sepotong 4 MB.
            if (preg_match('/^bytes=\s*(\d+)-\s*$/i', $range, $m)) {
                $size = FileSecurityService::plaintextSize($fullPath);
                $full = 'bytes=' . $m[1] . '-' . max(0, $size - 1);
                $request->server->set('HTTP_RANGE', $full);
                $request->headers->set('Range', $full);
            }
            $response = FileSecurityService::streamMediaWithRange($fullPath, $item->file_name, 'application/octet-stream');
        } else {
            $response = FileSecurityService::streamDecryptedDownload($fullPath, $item->file_name, 'application/octet-stream');
            $response->headers->set('Accept-Ranges', 'bytes');
        }
        $response->headers->set('ETag', $etag);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . addslashes($item->file_name) . '"');
        return $response;
    }

    // ---------------------------------------------------------------- tulis

    public function createFolder(Request $request, int $pc): JsonResponse
    {
        $pc = $this->pc($request, $pc);
        if (!$pc) {
            return $this->notFound();
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'regex:/^[^\\\\\/:*?"<>|\x00-\x1F]+$/u'],
            'parent_id' => 'nullable',
        ], ['name.regex' => 'Nama folder memuat karakter terlarang.']);

        try {
            $parent = $this->storage->resolveParent($pc, $data['parent_id'] ?? null);
        } catch (StorageException $e) {
            return ApiClientAuth::error(422, 'invalid_parent', $e->getMessage());
        }

        $name = strtoupper(trim($data['name']));
        $existing = Backup::where('pc_id', $pc->id)->where('is_folder', true)->where('file_name', $name)
            ->when($parent, fn ($q) => $q->where('parent_id', $parent->id), fn ($q) => $q->whereNull('parent_id'))
            ->first();
        if ($existing) {
            return response()->json(['status' => 'success', 'created' => false, 'data' => ApiPayload::storageItem($existing)]);
        }

        $folder = $this->storage->createFolder($pc, $name, $parent);
        return response()->json(['status' => 'success', 'created' => true, 'data' => ApiPayload::storageItem($folder)], 201);
    }

    public function uploadFile(Request $request, int $pc): JsonResponse
    {
        $pc = $this->pc($request, $pc);
        if (!$pc) {
            return $this->notFound();
        }
        $data = $request->validate([
            'file' => 'required|file|max:' . self::DIRECT_MAX_KB,
            'parent_id' => 'nullable',
            'sha256' => 'nullable|string|size:64|regex:/^[a-fA-F0-9]+$/',
        ], ['file.max' => 'Berkas lebih dari 90 MB: gunakan unggah per potongan (/uploads).']);

        $file = $request->file('file');
        $name = BackupStorageService::cleanFileName((string) $file->getClientOriginalName());
        if ($name === null) {
            return ApiClientAuth::error(422, 'invalid_name', 'Nama berkas memuat karakter terlarang.');
        }
        if (BackupStorageService::isBlockedExtension($name)) {
            Log::critical("SECURITY ALERT [Blocked API Upload Extension]: {$name}");
            return ApiClientAuth::error(422, 'blocked_extension', 'Ekstensi berkas ini dilarang demi alasan keamanan.');
        }
        if (!empty($data['sha256']) && !hash_equals(strtolower($data['sha256']), hash_file('sha256', $file->getRealPath()))) {
            return ApiClientAuth::error(422, 'checksum_mismatch', 'Checksum SHA-256 tidak cocok dengan berkas yang diterima.');
        }

        try {
            $item = $this->storage->storeFile($pc, $file->getRealPath(), $name, $this->storage->resolveParent($pc, $data['parent_id'] ?? null));
        } catch (StorageException $e) {
            return ApiClientAuth::error(422, 'rejected', $e->getMessage());
        }

        return $this->stored($item, $pc);
    }

    public function uploadChunk(Request $request, int $pc): JsonResponse
    {
        $pc = $this->pc($request, $pc);
        if (!$pc) {
            return $this->notFound();
        }
        $data = $request->validate([
            'upload_id' => 'required|string|regex:/^[a-zA-Z0-9_\-]+$/|max:100',
            'chunk_index' => 'required|integer|min:0',
            'total_chunks' => 'required|integer|min:1|max:100000',
            'file_name' => 'required|string|max:255',
            'file_size' => 'required|integer|min:1|max:' . BackupStorageService::MAX_FILE_BYTES,
            'parent_id' => 'nullable',
            'sha256' => 'nullable|string|size:64|regex:/^[a-fA-F0-9]+$/',
            'chunk' => 'required|file|max:20480',
        ]);
        $index = (int) $data['chunk_index'];
        $total = (int) $data['total_chunks'];
        if ($index >= $total) {
            return ApiClientAuth::error(422, 'invalid_parameter', 'chunk_index harus lebih kecil dari total_chunks.');
        }

        $name = BackupStorageService::cleanFileName($data['file_name']);
        if ($name === null) {
            return ApiClientAuth::error(422, 'invalid_name', 'Nama berkas memuat karakter terlarang.');
        }
        if (BackupStorageService::isBlockedExtension($name)) {
            Log::critical("SECURITY ALERT [Blocked API Chunk Upload Extension]: {$name}");
            return ApiClientAuth::error(422, 'blocked_extension', 'Ekstensi berkas ini dilarang demi alasan keamanan.');
        }
        try {
            $this->storage->assertQuota($pc, (int) $data['file_size']);
            $parent = $this->storage->resolveParent($pc, $data['parent_id'] ?? null);
        } catch (StorageException $e) {
            return ApiClientAuth::error(422, 'rejected', $e->getMessage());
        }

        $owner = self::chunkOwner(ApiSync::client($request));
        $dir = BackupStorageService::chunkDir($owner, $data['upload_id']);
        BackupStorageService::cleanupStaleChunks($owner);

        // Batas potongan tertunda = sisa kuota semua PC yang boleh dipakai klien ini.
        $maxPending = (int) Pc::whereIn('id', ApiSync::client($request)->pcIds())->get()
            ->sum(fn ($p) => max(0, (int) $p->max_quota - (int) $p->current_usage));
        try {
            $this->storage->assertChunkFits($owner, $dir, $index, (int) $request->file('chunk')->getSize(), (int) $data['file_size'], $maxPending);
        } catch (StorageException $e) {
            return ApiClientAuth::error(422, 'chunk_too_large', $e->getMessage());
        }

        if (!$this->storage->saveChunk($dir, $index, $total, $request->file('chunk')->getRealPath())) {
            return response()->json([
                'status' => 'chunk_saved',
                'chunk_index' => $index,
                'total_chunks' => $total,
                'progress' => round((($index + 1) / $total) * 100, 1),
            ]);
        }

        $lock = BackupStorageService::assembleLock($owner, $data['upload_id']);
        if (!$lock->get()) {
            return response()->json(['status' => 'processing', 'message' => 'Berkas sedang digabungkan.'], 202);
        }
        $assembled = null;
        $keepChunks = false;
        try {
            try {
                $assembled = $this->storage->assembleChunks($dir, $total, (int) $data['file_size']);
            } catch (StorageException $e) {
                if (str_contains($e->getMessage(), 'hilang')) {
                    // Potongan lain tetap disimpan: klien cukup mengirim ulang yang hilang.
                    $keepChunks = true;
                    return ApiClientAuth::error(422, 'missing_chunk', $e->getMessage());
                }
                throw $e;
            }
            if (!empty($data['sha256']) && !hash_equals(strtolower($data['sha256']), hash_file('sha256', $assembled))) {
                throw new StorageException('Checksum SHA-256 tidak cocok dengan berkas yang diterima.');
            }
            $item = $this->storage->storeFile($pc, $assembled, $name, $parent);
            return $this->stored($item, $pc);
        } catch (StorageException $e) {
            $code = str_contains($e->getMessage(), 'Checksum') ? 'checksum_mismatch' : 'rejected';
            return ApiClientAuth::error(422, $code, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error("[API_V1] Gagal menggabungkan unggahan pada PC ID {$pc->id}: " . $e->getMessage());
            return ApiClientAuth::error(500, 'server_error', 'Gagal menyimpan berkas di server.');
        } finally {
            if ($assembled) {
                @unlink($assembled);
            }
            if (!$keepChunks) {
                BackupStorageService::removeChunkDirectory($dir);
            }
            $lock->release();
        }
    }

    public function cancelUpload(Request $request, string $uploadId): JsonResponse
    {
        if (!preg_match('/^[a-zA-Z0-9_\-]{1,100}$/', $uploadId)) {
            return ApiClientAuth::error(422, 'invalid_parameter', 'upload_id tidak valid.');
        }
        BackupStorageService::removeChunkDirectory(BackupStorageService::chunkDir(self::chunkOwner(ApiSync::client($request)), $uploadId));
        return response()->json(['status' => 'success', 'message' => 'Unggahan dibatalkan.']);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $item = $this->item($request, $id);
        if (!$item) {
            return $this->notFound();
        }
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[^\\\\\/:*?"<>|\x00-\x1F]+$/u'],
            'parent_id' => 'sometimes|nullable',
        ], ['name.regex' => 'Nama memuat karakter terlarang.']);

        $changes = [];
        if (array_key_exists('name', $data)) {
            $name = trim($data['name']);
            if (!$item->is_folder && BackupStorageService::isBlockedExtension($name)) {
                return ApiClientAuth::error(422, 'blocked_extension', 'Ekstensi berkas ini dilarang demi alasan keamanan.');
            }
            $changes['file_name'] = $item->is_folder ? strtoupper($name) : $name;
        }
        if (array_key_exists('parent_id', $data)) {
            $pc = Pc::find($item->pc_id);
            try {
                $parent = $this->storage->resolveParent($pc, $data['parent_id']);
            } catch (StorageException $e) {
                return ApiClientAuth::error(422, 'invalid_parent', $e->getMessage());
            }
            if ($parent && $item->is_folder && $this->storage->isWithin($parent->id, $item->id)) {
                return ApiClientAuth::error(422, 'invalid_parent', 'Folder tidak bisa dipindah ke dalam dirinya sendiri atau sub-foldernya.');
            }
            $changes['parent_id'] = $parent?->id;
        }
        if ($changes !== []) {
            $item->update($changes);
        }
        return response()->json(['status' => 'success', 'data' => ApiPayload::storageItem($item->fresh())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $item = $this->item($request, $id);
        if (!$item) {
            return $this->notFound();
        }
        $pc = Pc::findOrFail($item->pc_id);
        $count = $this->storage->deleteRecursively($item, $pc);
        return response()->json(['status' => 'success', 'deleted' => $count, 'pc' => ApiPayload::pc($pc->fresh('user'))]);
    }

    // ---------------------------------------------------------------- bantuan

    public static function chunkOwner(ApiClient $client): string
    {
        return 'api-' . $client->id;
    }

    private function pc(Request $request, int $pcId): ?Pc
    {
        return ApiSync::client($request)->allowsPc($pcId) ? Pc::with('user:id,name')->find($pcId) : null;
    }

    private function item(Request $request, int $id): ?Backup
    {
        $item = Backup::find($id);
        return $item && ApiSync::client($request)->allowsPc((int) $item->pc_id) ? $item : null;
    }

    private function stored(Backup $item, Pc $pc): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => ApiPayload::storageItem($item),
            'pc' => ApiPayload::pc($pc->fresh('user')),
        ], 201);
    }

    private function notFound(string $message = 'Data tidak ditemukan.'): JsonResponse
    {
        return ApiClientAuth::error(404, 'not_found', $message);
    }
}
