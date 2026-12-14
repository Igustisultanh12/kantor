<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ApiClientAuth;
use App\Models\ApiClient;
use App\Models\ApiTombstone;
use App\Models\Backup;
use App\Models\Pc;
use App\Models\ScSubmission;
use App\Models\Skhpp;
use App\Support\ApiPayload;
use App\Support\ApiSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** API Integrasi: uji koneksi, ringkasan modul yang berubah, dan daftar data terhapus. */
class SyncController extends Controller
{
    /** resource tombstone => scope yang berhak. */
    private const RESOURCE_SCOPES = [
        'letters' => 'letters.read',
        'letter-numbers' => 'letters.read',
        'skhpp' => 'skhpp.read',
        'sc-submissions' => 'sc.read',
        'storage-items' => 'storage.read',
    ];

    public function ping(Request $request): JsonResponse
    {
        $client = ApiSync::client($request);
        $pcs = $client->hasScope('storage.read') || $client->hasScope('storage.write')
            ? Pc::with('user:id,name')->whereIn('id', $client->pcIds())->get()->map(fn ($pc) => ApiPayload::pc($pc))->values()
            : [];

        return response()->json([
            'status' => 'success',
            'client' => [
                'id' => $client->id,
                'name' => $client->name,
                'scopes' => array_values($client->scopes ?? []),
                'include_files' => $client->include_files,
                'include_secret' => $client->include_secret,
                'expires_at' => ApiSync::iso($client->expires_at),
            ],
            'storage_pcs' => $pcs,
            'api_version' => '1',
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function changes(Request $request): JsonResponse
    {
        $since = ApiSync::parseTime($request->query('since'));
        if (!$since) {
            return ApiClientAuth::error(422, 'invalid_parameter', 'since wajib diisi dengan waktu ISO 8601.');
        }
        $client = ApiSync::client($request);
        $serverTime = now()->toIso8601String();

        $changed = [];
        foreach ($client->modules() as $module) {
            $changed[$module] = match ($module) {
                'letters' => $this->newer(ApiPayload::lettersQuery($client), $since)
                    || $this->newer(ApiPayload::letterNumbersQuery($client), $since)
                    || $this->deletedSince($client, ['letters', 'letter-numbers'], $since),
                'skhpp' => $this->newer(Skhpp::query(), $since) || $this->deletedSince($client, ['skhpp'], $since),
                'sc' => $this->newer(ScSubmission::query(), $since) || $this->deletedSince($client, ['sc-submissions'], $since),
                'storage' => $this->newer(Backup::whereIn('pc_id', $client->pcIds()), $since)
                    || $this->newer(Pc::whereIn('id', $client->pcIds()), $since)
                    || $this->deletedSince($client, ['storage-items'], $since),
                default => false,
            };
        }

        return response()->json(['status' => 'success', 'changed' => $changed, 'server_time' => $serverTime]);
    }

    public function deleted(Request $request): JsonResponse
    {
        $since = ApiSync::parseTime($request->query('since'));
        if ($since === false) {
            return ApiClientAuth::error(422, 'invalid_parameter', 'since harus berupa waktu ISO 8601.');
        }
        $client = ApiSync::client($request);
        $resources = $this->allowedResources($client);
        if ($wanted = $request->query('resource')) {
            if (!isset(self::RESOURCE_SCOPES[$wanted])) {
                return ApiClientAuth::error(422, 'invalid_parameter', 'resource tidak dikenal.');
            }
            if (!in_array($wanted, $resources, true)) {
                return ApiClientAuth::error(403, 'forbidden', 'Klien API ini tidak memiliki hak untuk resource tersebut.', ['required_scope' => self::RESOURCE_SCOPES[$wanted]]);
            }
            $resources = [$wanted];
        }
        $after = (int) $request->query('cursor', 0);
        $limit = max(1, min(1000, (int) ($request->query('limit') ?: 500)));
        $serverTime = now()->toIso8601String();

        $rows = $this->tombstones($client, $resources, $since ?: null)
            ->where('id', '>', $after)->orderBy('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'status' => 'success',
            'data' => $rows->map(fn ($t) => [
                'resource' => $t->resource,
                'id' => (int) $t->record_id,
                'pc_id' => $t->pc_id ? (int) $t->pc_id : null,
                'deleted_at' => ApiSync::iso($t->deleted_at),
            ])->values(),
            'next_cursor' => $hasMore ? (string) $rows->last()->id : null,
            'server_time' => $serverTime,
        ]);
    }

    /** @return list<string> */
    private function allowedResources(ApiClient $client): array
    {
        return array_keys(array_filter(self::RESOURCE_SCOPES, fn ($scope) => $client->hasScope($scope)));
    }

    private function tombstones(ApiClient $client, array $resources, ?string $since)
    {
        $q = ApiTombstone::query()->whereIn('resource', $resources);
        if ($since) {
            $q->where('deleted_at', '>=', $since);
        }
        // Surat yang berubah jadi RAHASIA hanya "terhapus" bagi klien yang tidak boleh melihat RAHASIA.
        $q->where($client->include_secret ? 'is_reclassified' : 'is_secret', false);
        if (in_array('storage-items', $resources, true)) {
            $pcIds = $client->pcIds();
            $q->where(fn ($w) => $w->where('resource', '!=', 'storage-items')->orWhereIn('pc_id', $pcIds ?: [0]));
        }
        return $q;
    }

    private function deletedSince(ApiClient $client, array $resources, string $since): bool
    {
        return $this->tombstones($client, $resources, $since)->exists();
    }

    private function newer($query, string $since): bool
    {
        $table = $query->getModel()->getTable();
        return $query->whereRaw(ApiSync::stampExpr($table) . ' >= ?', [$since])->exists();
    }
}
