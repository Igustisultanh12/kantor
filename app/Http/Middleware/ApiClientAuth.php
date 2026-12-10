<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use App\Models\ApiRequestLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentikasi API Integrasi (/api/v1) memakai kunci klien API.
 *
 * Pemakaian di route:  ->middleware('api.client')                 (cukup kunci sah)
 *                      ->middleware('api.client:letters.read')    (kunci + scope)
 *
 * Kunci dari header "Authorization: Bearer snd_..." atau "X-Api-Key: snd_...". Kunci di query string ditolak
 * agar tidak tercatat di log server/proxy. Setiap permintaan yang lolos autentikasi dicatat di api_request_logs.
 */
class ApiClientAuth
{
    public const PER_MINUTE = 120;
    public const UPLOAD_PER_MINUTE = 600;

    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        // Klien mesin: kesalahan validasi/404 selalu dijawab JSON, bukan redirect halaman web.
        $request->headers->set('Accept', 'application/json');

        $plain = $request->bearerToken() ?: $request->header('X-Api-Key');
        $client = ApiClient::findByKey(is_string($plain) ? trim($plain) : null);

        if (!$client) {
            return self::error(401, 'invalid_key', 'Kunci API tidak valid.');
        }
        if ($client->isExpired()) {
            return self::error(401, 'key_expired', 'Kunci API sudah kedaluwarsa. Minta Admin SISINDEN membuat kunci baru.');
        }
        if (!$client->is_active) {
            return self::error(403, 'client_inactive', 'Klien API ini dinonaktifkan oleh Admin.');
        }
        if (!$client->allowsIp($request->ip())) {
            Log::warning('[API_V1] IP ditolak untuk klien #' . $client->id . ': ' . $request->ip());
            return self::error(403, 'ip_not_allowed', 'Alamat IP ini tidak diizinkan untuk klien API ini.');
        }
        foreach ($scopes as $scope) {
            if (!$client->hasScope($scope)) {
                return self::error(403, 'forbidden', 'Klien API ini tidak memiliki hak untuk tindakan ini.', ['required_scope' => $scope]);
            }
        }

        $isUpload = $request->isMethod('post') && $request->routeIs('api.v1.storage.uploads');
        $limit = $isUpload ? self::UPLOAD_PER_MINUTE : self::PER_MINUTE;
        $key = 'api-v1:' . $client->id . ($isUpload ? ':upload' : '');
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $retry = RateLimiter::availableIn($key);
            return self::error(429, 'rate_limited', 'Terlalu banyak permintaan. Coba lagi dalam ' . $retry . ' detik.')
                ->header('Retry-After', (string) $retry);
        }
        RateLimiter::hit($key, 60);

        $request->attributes->set('api_client', $client);
        $started = microtime(true);

        $response = $next($request);

        $this->record($client, $request, $response, $started);

        return $response;
    }

    private function record(ApiClient $client, Request $request, Response $response, float $started): void
    {
        try {
            ApiRequestLog::create([
                'api_client_id' => $client->id,
                'method' => $request->method(),
                'path' => substr('/' . ltrim($request->path(), '/'), 0, 255),
                'status' => $response->getStatusCode(),
                'ip' => $request->ip(),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'bytes' => (int) ($response->headers->get('Content-Length') ?: strlen((string) $response->getContent())),
                'created_at' => now(),
            ]);
            if (!$client->last_used_at || $client->last_used_at->lt(now()->subMinute()) || $client->last_ip !== $request->ip()) {
                $client->forceFill(['last_used_at' => now(), 'last_ip' => $request->ip()])->saveQuietly();
            }
        } catch (\Throwable $e) {
            Log::warning('[API_V1] Gagal mencatat permintaan: ' . $e->getMessage());
        }
    }

    public static function error(int $status, string $code, string $message, array $extra = []): \Illuminate\Http\JsonResponse
    {
        return response()->json(array_merge(['status' => 'error', 'code' => $code, 'message' => $message], $extra), $status);
    }
}
