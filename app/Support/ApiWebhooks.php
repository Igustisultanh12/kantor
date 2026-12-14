<?php

namespace App\Support;

use App\Models\ApiClient;
use App\Models\ApiWebhookDelivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Webhook API Integrasi: memberi tahu aplikasi luar bahwa data suatu modul berubah.
 *
 * Sumber sinyal sama dengan Realtime (setiap INSERT/UPDATE/DELETE ditandai per modul), tetapi berjalan
 * walau Reverb belum aktif. Isi data tidak dikirim; klien menarik sendiri lewat ?updated_since.
 * Dikirim setelah respons terkirim; gagal dicoba ulang oleh perintah api:webhooks-retry (tiap menit).
 */
class ApiWebhooks
{
    /** Modul Realtime => modul API. */
    public const MODULE_MAP = ['letters' => 'letters', 'skhpp' => 'skhpp', 'sc' => 'sc', 'backup' => 'storage'];

    /** Jeda coba ulang (menit) setelah percobaan ke-1, 2, 3, ... Setelah habis: gagal. */
    public const RETRY_MINUTES = [1, 5, 15, 60, 240];

    /** Perubahan beruntun dalam jendela ini digabung menjadi satu kiriman. */
    public const COALESCE_SECONDS = 30;

    public const TIMEOUT_SECONDS = 5;

    /** @var array<string, true> */
    private static array $pending = [];

    public static function touchRealtimeModule(string $realtimeModule): void
    {
        if (isset(self::MODULE_MAP[$realtimeModule])) {
            self::$pending[self::MODULE_MAP[$realtimeModule]] = true;
        }
    }

    /** @return list<string> */
    public static function pending(): array
    {
        return array_keys(self::$pending);
    }

    public static function reset(): void
    {
        self::$pending = [];
    }

    /** Buat kiriman untuk setiap klien yang berhak, lalu kirim yang sudah jatuh tempo. */
    public static function flush(): void
    {
        $modules = array_keys(self::$pending);
        self::$pending = [];
        if ($modules === []) {
            return;
        }
        try {
            if (!Schema::hasTable('api_clients')) {
                return;
            }
            $clients = ApiClient::where('is_active', true)->whereNotNull('webhook_url')->where('webhook_url', '!=', '')->get();
            foreach ($clients as $client) {
                if ($client->isExpired()) {
                    continue;
                }
                $mine = array_values(array_intersect($modules, $client->modules()));
                if ($mine === []) {
                    continue;
                }
                $delivery = self::queue($client, $mine);
                if ($delivery->next_attempt_at && $delivery->next_attempt_at->lte(now())) {
                    self::send($delivery);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[API_V1] Gagal menyiapkan webhook: ' . $e->getMessage());
        }
    }

    /** Gabung ke kiriman yang belum terkirim, atau buat baru (ditunda bila baru saja mengirim). */
    public static function queue(ApiClient $client, array $modules): ApiWebhookDelivery
    {
        $open = ApiWebhookDelivery::where('api_client_id', $client->id)
            ->where('status', ApiWebhookDelivery::PENDING)->where('attempts', 0)
            ->latest('id')->first();
        if ($open) {
            $open->modules = array_values(array_unique(array_merge($open->modules ?? [], $modules)));
            $open->payload = self::payload($open->id, $open->modules);
            $open->save();
            return $open;
        }

        $lastSent = ApiWebhookDelivery::where('api_client_id', $client->id)
            ->where('status', ApiWebhookDelivery::SENT)->latest('updated_at')->value('updated_at');
        $due = now();
        if ($lastSent && \Illuminate\Support\Carbon::parse($lastSent)->gt(now()->subSeconds(self::COALESCE_SECONDS))) {
            $due = \Illuminate\Support\Carbon::parse($lastSent)->addSeconds(self::COALESCE_SECONDS);
        }

        $delivery = ApiWebhookDelivery::create([
            'api_client_id' => $client->id,
            'event' => 'data.changed',
            'modules' => array_values($modules),
            'payload' => '{}',
            'status' => ApiWebhookDelivery::PENDING,
            'next_attempt_at' => $due,
        ]);
        $delivery->payload = self::payload($delivery->id, $delivery->modules);
        $delivery->save();
        return $delivery;
    }

    public static function payload(int $deliveryId, array $modules, string $event = 'data.changed'): string
    {
        return json_encode([
            'event' => $event,
            'delivery_id' => $deliveryId,
            'modules' => array_values($modules),
            'occurred_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES);
    }

    /** Tanda tangan: HMAC-SHA256 dari "<timestamp>.<body>" dengan rahasia webhook klien. */
    public static function signature(string $secret, string $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** Kirim satu kiriman. Mengembalikan true bila tujuan menjawab 2xx. */
    public static function send(ApiWebhookDelivery $delivery): bool
    {
        $client = $delivery->client;
        if (!$client || !$client->webhook_url || !$client->webhook_secret) {
            $delivery->update(['status' => ApiWebhookDelivery::FAILED, 'last_error' => 'Webhook klien tidak diatur.', 'next_attempt_at' => null]);
            return false;
        }

        $error = self::urlProblem($client->webhook_url);
        $status = null;
        if ($error === null) {
            $timestamp = (string) now()->timestamp;
            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(self::TIMEOUT_SECONDS)
                    ->withoutRedirecting()
                    ->withHeaders([
                        'Content-Type' => 'application/json',
                        'User-Agent' => 'SISINDEN-Webhook/1.0',
                        'X-Sisinden-Event' => $delivery->event,
                        'X-Sisinden-Delivery' => (string) $delivery->id,
                        'X-Sisinden-Timestamp' => $timestamp,
                        'X-Sisinden-Signature' => self::signature($client->webhook_secret, $timestamp, $delivery->payload),
                    ])
                    ->withBody($delivery->payload, 'application/json')
                    ->post($client->webhook_url);
                $status = $response->status();
                if ($response->successful()) {
                    $delivery->update([
                        'status' => ApiWebhookDelivery::SENT, 'attempts' => $delivery->attempts + 1,
                        'response_status' => $status, 'last_error' => null, 'next_attempt_at' => null,
                    ]);
                    return true;
                }
                $error = 'Tujuan menjawab HTTP ' . $status . '.';
            } catch (\Throwable $e) {
                $error = mb_substr('Tidak terjangkau: ' . $e->getMessage(), 0, 480);
            }
        }

        $attempts = $delivery->attempts + 1;
        $delay = self::RETRY_MINUTES[$attempts - 1] ?? null;
        $delivery->update([
            'attempts' => $attempts,
            'response_status' => $status,
            'last_error' => $error,
            'status' => $delay === null ? ApiWebhookDelivery::FAILED : ApiWebhookDelivery::PENDING,
            'next_attempt_at' => $delay === null ? null : now()->addMinutes($delay),
        ]);
        return false;
    }

    /** Kirim ulang semua kiriman yang jatuh tempo (dipanggil penjadwal tiap menit). */
    public static function retryDue(int $max = 100): int
    {
        $sent = 0;
        $due = ApiWebhookDelivery::where('status', ApiWebhookDelivery::PENDING)
            ->where('next_attempt_at', '<=', now())->orderBy('next_attempt_at')->limit($max)->get();
        foreach ($due as $delivery) {
            if (self::send($delivery)) {
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * URL webhook wajib HTTPS (HTTP hanya di lingkungan lokal) dan tidak boleh menuju server SISINDEN
     * sendiri (loopback / link-local), agar tidak bisa dipakai menembak layanan internal seperti gateway WA.
     * Alamat jaringan lokal (LAN) juga ditolak, kecuali host-nya didaftarkan di API_WEBHOOK_LAN_HOSTS (.env).
     */
    public static function urlProblem(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if ($host === '' || !in_array($scheme, ['https', 'http'], true)) {
            return 'URL webhook tidak valid.';
        }
        if ($scheme === 'http' && !app()->environment('local', 'testing')) {
            return 'URL webhook wajib memakai HTTPS.';
        }
        $host = strtolower(rtrim(trim($host, '[]'), '.'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return 'URL webhook tidak boleh menuju server ini sendiri.';
        }
        $lanAllowed = in_array($host, config('services.api_webhook.lan_hosts', []), true);
        foreach (self::resolveHost($host) as $ip) {
            if (IpUtils::checkIp($ip, ['127.0.0.0/8', '::1/128', '::/128', '::ffff:0:0/96', '0.0.0.0/8', '169.254.0.0/16', 'fe80::/10'])) {
                return 'URL webhook tidak boleh menuju server ini sendiri.';
            }
            if (!$lanAllowed && IpUtils::checkIp($ip, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fc00::/7'])) {
                return 'URL webhook tidak boleh menuju jaringan lokal. Bila memang perlu, daftarkan host-nya di API_WEBHOOK_LAN_HOSTS pada .env server.';
            }
        }
        return null;
    }

    /** Semua alamat IPv4 & IPv6 sebuah host. @return list<string> */
    private static function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        if (app()->environment('testing')) {
            return [];
        }
        return array_merge(gethostbynamel($host) ?: [], array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
    }
}
