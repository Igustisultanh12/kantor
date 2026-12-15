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
 * agar tidak tercatat di log server/proxy. Permintaan berkunci sah dicatat di api_request_logs, termasuk yang
 * ditolak; kunci yang tidak valid dicatat di log server.
 */
class ApiClientAuth
{
    public const DENIED_LOGS_PER_MINUTE = 30;
    public const PER_MINUTE = 120;
    public const UPLOAD_PER_MINUTE = 600;

    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        // Klien mesin: kesalahan validasi/404 selalu dijawab JSON, bukan redirect halaman web.
        $request->headers->set('Accept', 'application/json');

        $plain = $request->bearerToken() ?: $request->header('X-Api-Key');
        $client = ApiClient::findByKey(is_string($plain) ? trim($plain) : null);

        if (!$client) {
            // Tidak terkait klien mana pun: catat di log server, paling banyak sekali per menit per IP.
            RateLimiter::attempt('api-v1-invalid:' . $request->ip(), 1, fn () => Log::warning('[API_V1] Kunci API tidak valid dari ' . $request->ip()));
            return self::error(401, 'invalid_key', 'Kunci API tidak valid.');
        }
        if ($client->isExpired()) {
            return $this->deny($client, $request, self::error(401, 'key_expired', 'Kunci API sudah kedaluwarsa. Minta Admin SISINDEN membuat kunci baru.'));
        }
        if (!$client->is_active) {
            return $this->deny($client, $request, self::error(403, 'client_inactive', 'Klien API ini dinonaktifkan oleh Admin.'));
        }
        if (!$client->allowsIp($request->ip())) {
            return $this->deny($client, $request, self::error(403, 'ip_not_allowed', 'Alamat IP ini tidak diizinkan untuk klien API ini.'));
        }
        foreach ($scopes as $scope) {
            if (!$client->hasScope($scope)) {
                return $this->deny($client, $request, self::error(403, 'forbidden', 'Klien API ini tidak memiliki hak untuk tindakan ini.', ['required_scope' => $scope]));
            }
        }

        $isUpload = $request->isMethod('post') && $request->routeIs('api.v1.storage.uploads');
        // Satu klien ADMINTEL melayani semua pemohon; percobaan masuk dibatasi sendiri per nomor & IP (AksesPemohon).
        $isPemohon = $request->routeIs('api.v1.pemohon.*');
        // Chat dicek tiap beberapa detik; hitungannya dipisah supaya tidak menghabiskan jatah masuk dan unggah foto.
        $isChat = $request->routeIs('api.v1.pemohon.chat*');
        $limit = $isUpload || $isPemohon ? self::UPLOAD_PER_MINUTE : self::PER_MINUTE;
        $key = 'api-v1:' . $client->id . ($isUpload ? ':upload' : ($isChat ? ':chat' : ($isPemohon ? ':pemohon' : '')));
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $retry = RateLimiter::availableIn($key);
            return $this->deny($client, $request, self::error(429, 'rate_limited', 'Terlalu banyak permintaan. Coba lagi dalam ' . $retry . ' detik.')
                ->header('Retry-After', (string) $retry));
        }
        RateLimiter::hit($key, 60);

        $request->attributes->set('api_client', $client);
        $started = microtime(true);

        $response = $next($request);

        if (!($isChat && $request->isMethod('get') && $response->isSuccessful())) { // pengecekan chat yang lancar hanya memenuhi log
            $this->record($client, $request, $response, $started);
        }

        return $response;
    }

    /** Permintaan berkunci sah yang ditolak ikut tercatat, dibatasi per menit agar log tidak bisa dibanjiri. */
    private function deny(ApiClient $client, Request $request, Response $response): Response
    {
        RateLimiter::attempt('api-v1-deny:' . $client->id, self::DENIED_LOGS_PER_MINUTE, function () use ($client, $request, $response) {
            try {
                $this->log($client, $request, $response, microtime(true));
            } catch (\Throwable $e) {
                Log::warning('[API_V1] Gagal mencatat permintaan: ' . $e->getMessage());
            }
        });
        return $response;
    }

    private function log(ApiClient $client, Request $request, Response $response, float $started): void
    {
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
    }

    private function record(ApiClient $client, Request $request, Response $response, float $started): void
    {
        try {
            $this->log($client, $request, $response, $started);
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
