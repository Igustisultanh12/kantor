<?php

namespace App\Support;

use App\Http\Middleware\ApiClientAuth;
use App\Models\ApiClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Paginasi sinkron incremental untuk API Integrasi.
 *
 * Data diurutkan menurut (waktu ubah, id). Kursor menyimpan pasangan terakhir yang sudah dikirim sehingga
 * tarikan berikutnya melanjutkan tepat setelahnya, walau banyak baris punya updated_at yang sama.
 */
class ApiSync
{
    public const MAX_LIMIT = 500;
    public const DEFAULT_LIMIT = 100;

    public static function client(Request $request): ApiClient
    {
        return $request->attributes->get('api_client');
    }

    /** Ekspresi waktu ubah (baris lama tanpa updated_at memakai created_at). */
    public static function stampExpr(string $table): string
    {
        return "COALESCE({$table}.updated_at, {$table}.created_at, '1970-01-01 00:00:00')";
    }

    /**
     * @param callable(\Illuminate\Database\Eloquent\Model): array $map
     */
    public static function page(Builder $query, Request $request, callable $map): JsonResponse
    {
        $since = self::parseTime($request->query('updated_since'));
        if ($since === false) {
            return ApiClientAuth::error(422, 'invalid_parameter', 'updated_since harus berupa waktu ISO 8601, mis. 2026-12-10T08:00:00+07:00.');
        }
        $cursor = self::decodeCursor($request->query('cursor'));
        if ($cursor === false) {
            return ApiClientAuth::error(422, 'invalid_parameter', 'cursor tidak valid.');
        }
        $limit = (int) ($request->query('limit') ?: self::DEFAULT_LIMIT);
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $model = $query->getModel();
        $table = $model->getTable();
        $stamp = self::stampExpr($table);
        $serverTime = now();

        if ($since) {
            $query->whereRaw("{$stamp} >= ?", [$since]);
        }
        if ($cursor) {
            [$ts, $id] = $cursor;
            $query->where(function ($q) use ($stamp, $ts, $id, $table) {
                $q->whereRaw("{$stamp} > ?", [$ts])
                    ->orWhere(fn ($q2) => $q2->whereRaw("{$stamp} = ?", [$ts])->where("{$table}.id", '>', $id));
            });
        }

        $rows = $query->orderByRaw("{$stamp} asc")->orderBy("{$table}.id")->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        $next = null;
        if ($hasMore && ($last = $rows->last())) {
            $next = self::encodeCursor(self::rowStamp($last), (int) $last->getKey());
        }

        return response()->json([
            'status' => 'success',
            'data' => $rows->map($map)->values(),
            'next_cursor' => $next,
            'server_time' => $serverTime->toIso8601String(),
        ]);
    }

    public static function rowStamp($row): string
    {
        $raw = $row->getRawOriginal('updated_at') ?? $row->getRawOriginal('created_at') ?? '1970-01-01 00:00:00';
        return Carbon::parse($raw)->format('Y-m-d H:i:s');
    }

    /** null = tidak dikirim, false = format salah, string = waktu lokal aplikasi "Y-m-d H:i:s". */
    public static function parseTime($value): string|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            return false;
        }
        try {
            return Carbon::parse($value)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function encodeCursor(string $stamp, int $id): string
    {
        return rtrim(strtr(base64_encode($stamp . '|' . $id), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: int}|null|false */
    public static function decodeCursor($value): array|null|false
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            return false;
        }
        $raw = base64_decode(strtr($value, '-_', '+/'), true);
        if ($raw === false || !preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d+)$/', $raw, $m)) {
            return false;
        }
        return [$m[1], (int) $m[2]];
    }

    /** Waktu (ISO 8601) atau null. */
    public static function iso($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Tanggal saja (Y-m-d) atau null. */
    public static function date($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
