<?php

namespace App\Http\Controllers;

use App\Models\ApiClient;
use App\Models\ApiRequestLog;
use App\Models\ApiWebhookDelivery;
use App\Models\AuditLog;
use App\Models\Pc;
use App\Support\Admintel;
use App\Support\ApiWebhooks;
use App\Support\IntegrasiApiOtp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Pengaturan -> Integrasi API (khusus Admin): kelola aplikasi luar yang boleh memakai /api/v1.
 *
 * Tindakan yang memberi atau memperluas akses (buat, ubah, kunci baru, aktifkan, hapus) wajib gembok
 * (kata sandi + OTP WhatsApp). Menonaktifkan klien (darurat), melihat log, dan uji webhook tidak perlu gembok.
 * Kunci API dan rahasia webhook hanya dikembalikan sekali dalam respons JSON, tidak lewat sesi/flash.
 */
class ApiClientController extends Controller
{
    public function index(Request $request)
    {
        $since = now()->subDay();
        $hits = ApiRequestLog::where('created_at', '>=', $since)->selectRaw('api_client_id, COUNT(*) as total, SUM(CASE WHEN status >= 400 THEN 1 ELSE 0 END) as gagal')
            ->groupBy('api_client_id')->get()->keyBy('api_client_id');
        $failedHooks = ApiWebhookDelivery::where('status', ApiWebhookDelivery::FAILED)->where('updated_at', '>=', now()->subDays(7))
            ->selectRaw('api_client_id, COUNT(*) as total')->groupBy('api_client_id')->pluck('total', 'api_client_id');

        $clients = ApiClient::with('creator:id,name')->orderBy('name')->get()->map(fn (ApiClient $c) => $this->payload($c) + [
            'requests_24h' => (int) ($hits[$c->id]->total ?? 0),
            'errors_24h' => (int) ($hits[$c->id]->gagal ?? 0),
            'failed_webhooks_7d' => (int) ($failedHooks[$c->id] ?? 0),
        ]);

        return Inertia::render('Settings/ApiClients', [
            'clients' => $clients,
            'scopes' => collect(ApiClient::SCOPES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'pcs' => Pc::with('user:id,name')->orderBy('pc_name')->get()->map(fn ($pc) => [
                'id' => $pc->id, 'name' => $pc->pc_name, 'owner' => $pc->user?->name,
            ]),
            'gembok' => ['terbuka' => IntegrasiApiOtp::terbuka($request->user()), 'sisa_detik' => IntegrasiApiOtp::sisaDetik($request->user())],
            'baseUrl' => rtrim(url('/api/v1'), '/'),
            'admintelUrl' => Admintel::url(),
        ]);
    }

    // ---------------------------------------------------------------- gembok

    public function kirimOtp(Request $request): JsonResponse
    {
        $request->validate(['password' => 'required|current_password'], ['password.current_password' => 'Kata sandi tidak sesuai.']);
        $hasil = IntegrasiApiOtp::kirim($request->user());
        return response()->json($hasil, $hasil['ok'] ? 200 : 422);
    }

    public function verifikasiOtp(Request $request): JsonResponse
    {
        $request->validate(['kode' => 'required|digits:6']);
        $hasil = IntegrasiApiOtp::verifikasi($request->user(), $request->kode);
        return response()->json($hasil, $hasil['ok'] ? 200 : 422);
    }

    public function kunci(): JsonResponse
    {
        IntegrasiApiOtp::kunci();
        return response()->json(['ok' => true]);
    }

    // ---------------------------------------------------------------- alamat ADMINTEL

    /** Mengalihkan semua pemohon ke alamat ini, jadi wajib gembok dan diuji dulu. Kosong = kembali ke halaman lama. */
    public function admintel(Request $request): JsonResponse
    {
        if ($locked = $this->locked($request)) {
            return $locked;
        }
        $data = $request->validate(['url' => 'nullable|string|max:200', 'paksa' => 'boolean']);
        $url = rtrim(trim((string) ($data['url'] ?? '')), '/');
        if ($url !== '') {
            if ($masalah = Admintel::masalahAlamat($url, $request->getHost())) {
                return response()->json(['ok' => false, 'pesan' => $masalah], 422);
            }
            if (!($data['paksa'] ?? false) && ($masalah = Admintel::masalahSambungan($url))) {
                return response()->json(['ok' => false, 'bisa_paksa' => true, 'pesan' => $masalah], 422);
            }
        }
        $lama = Admintel::url();
        Admintel::simpan($url);
        AuditLog::create([
            'user_id' => $request->user()->id,
            'admin_name' => $request->user()->name,
            'action' => 'ADMINTEL_ALAMAT_UBAH',
            'target_personnel' => 'ADMINTEL',
            'description' => 'Mengubah alamat ADMINTEL. Sebelum: ' . ($lama ?: 'kosong') . '. Sesudah: ' . ($url ?: 'kosong'),
            'ip_address' => $request->ip(),
        ]);

        return response()->json(['ok' => true, 'pesan' => $url !== ''
            ? 'Alamat ADMINTEL disimpan. Pemohon sekarang diarahkan ke sana.'
            : 'ADMINTEL dimatikan. Halaman pemohon di SISINDEN dipakai lagi.']);
    }

    // ---------------------------------------------------------------- klien

    public function store(Request $request): JsonResponse
    {
        if ($locked = $this->locked($request)) {
            return $locked;
        }
        $data = $this->validated($request);

        $client = new ApiClient($data + ['is_active' => true, 'created_by' => $request->user()->id]);
        $key = $client->issueKey();
        $secret = $client->webhook_url ? $client->newWebhookSecret() : null;
        $client->save();

        $this->audit($request, 'API_KLIEN_BUAT', $client, 'Membuat klien API "' . $client->name . '" dengan hak: ' . $this->describe($client));

        return response()->json(['ok' => true, 'pesan' => 'Klien API dibuat. Salin kunci sekarang: kunci tidak akan ditampilkan lagi.',
            'key' => $key, 'webhook_secret' => $secret, 'client' => $this->payload($client->fresh('creator'))], 201);
    }

    public function update(Request $request, ApiClient $client): JsonResponse
    {
        if ($locked = $this->locked($request)) {
            return $locked;
        }
        $before = $this->describe($client);
        $client->fill($this->validated($request, $client));
        $secret = null;
        if ($client->webhook_url && !$client->webhook_secret) {
            $secret = $client->newWebhookSecret();
        }
        if (!$client->webhook_url) {
            $client->webhook_secret = null;
        }
        $client->save();

        $this->audit($request, 'API_KLIEN_UBAH', $client, 'Mengubah klien API "' . $client->name . '". Sebelum: ' . $before . '. Sesudah: ' . $this->describe($client));

        return response()->json(['ok' => true, 'pesan' => 'Klien API diperbarui.', 'webhook_secret' => $secret, 'client' => $this->payload($client->fresh('creator'))]);
    }

    public function rotateKey(Request $request, ApiClient $client): JsonResponse
    {
        if ($locked = $this->locked($request)) {
            return $locked;
        }
        $key = $client->issueKey();
        $client->save();
        $this->audit($request, 'API_KLIEN_KUNCI_BARU', $client, 'Membuat kunci baru untuk klien API "' . $client->name . '" (kunci lama tidak berlaku).');

        return response()->json(['ok' => true, 'pesan' => 'Kunci baru dibuat. Kunci lama langsung tidak berlaku.', 'key' => $key, 'client' => $this->payload($client->fresh('creator'))]);
    }

    public function rotateWebhookSecret(Request $request, ApiClient $client): JsonResponse
    {
        if ($locked = $this->locked($request)) {
            return $locked;
        }
        if (!$client->webhook_url) {
            return response()->json(['ok' => false, 'pesan' => 'Klien ini belum memakai webhook.'], 422);
        }
        $secret = $client->newWebhookSecret();
        $client->save();
        $this->audit($request, 'API_KLIEN_RAHASIA_WEBHOOK', $client, 'Membuat rahasia webhook baru untuk klien API "' . $client->name . '".');

        return response()->json(['ok' => true, 'pesan' => 'Rahasia webhook baru dibuat.', 'webhook_secret' => $secret]);
    }

    /** Menonaktifkan boleh tanpa gembok (darurat); mengaktifkan kembali wajib gembok. */
    public function toggle(Request $request, ApiClient $client): JsonResponse
    {
        $aktifkan = !$client->is_active;
        if ($aktifkan && ($locked = $this->locked($request))) {
            return $locked;
        }
        $client->forceFill(['is_active' => $aktifkan])->save();
        $this->audit($request, $aktifkan ? 'API_KLIEN_AKTIFKAN' : 'API_KLIEN_NONAKTIFKAN', $client,
            ($aktifkan ? 'Mengaktifkan' : 'Menonaktifkan') . ' klien API "' . $client->name . '".');

        return response()->json(['ok' => true, 'pesan' => $aktifkan ? 'Klien API diaktifkan.' : 'Klien API dinonaktifkan. Semua permintaannya langsung ditolak.',
            'client' => $this->payload($client->fresh('creator'))]);
    }

    public function destroy(Request $request, ApiClient $client): JsonResponse
    {
        if ($locked = $this->locked($request)) {
            return $locked;
        }
        $this->audit($request, 'API_KLIEN_HAPUS', $client, 'Menghapus klien API "' . $client->name . '".');
        ApiWebhookDelivery::where('api_client_id', $client->id)->delete();
        ApiRequestLog::where('api_client_id', $client->id)->delete();
        $client->delete();

        return response()->json(['ok' => true, 'pesan' => 'Klien API dihapus.']);
    }

    // ---------------------------------------------------------------- pemantauan

    public function activity(ApiClient $client): JsonResponse
    {
        return response()->json([
            'logs' => ApiRequestLog::where('api_client_id', $client->id)->latest('id')->limit(100)->get()
                ->map(fn ($l) => ['method' => $l->method, 'path' => $l->path, 'status' => $l->status, 'ip' => $l->ip,
                    'duration_ms' => $l->duration_ms, 'bytes' => (int) $l->bytes, 'at' => $l->created_at?->toIso8601String()]),
            'deliveries' => ApiWebhookDelivery::where('api_client_id', $client->id)->latest('id')->limit(50)->get()
                ->map(fn ($d) => ['id' => $d->id, 'event' => $d->event, 'modules' => $d->modules, 'status' => $d->status,
                    'attempts' => $d->attempts, 'response_status' => $d->response_status, 'last_error' => $d->last_error,
                    'next_attempt_at' => $d->next_attempt_at?->toIso8601String(), 'at' => $d->created_at?->toIso8601String()]),
        ]);
    }

    public function testWebhook(ApiClient $client): JsonResponse
    {
        if (!$client->webhook_url || !$client->webhook_secret) {
            return response()->json(['ok' => false, 'pesan' => 'Klien ini belum memakai webhook.'], 422);
        }
        $delivery = ApiWebhookDelivery::create([
            'api_client_id' => $client->id, 'event' => 'ping', 'modules' => [], 'payload' => '{}',
            'status' => ApiWebhookDelivery::PENDING, 'attempts' => 0, 'next_attempt_at' => null,
        ]);
        $delivery->payload = ApiWebhooks::payload($delivery->id, [], 'ping');
        $delivery->save();

        $ok = ApiWebhooks::send($delivery);
        $delivery->refresh();
        if (!$ok) {
            // Uji tidak dicoba ulang otomatis.
            $delivery->update(['status' => ApiWebhookDelivery::FAILED, 'next_attempt_at' => null]);
        }

        return response()->json([
            'ok' => $ok,
            'pesan' => $ok ? 'Webhook terjangkau (HTTP ' . $delivery->response_status . ').' : ('Webhook gagal: ' . $delivery->last_error),
        ], $ok ? 200 : 422);
    }

    // ---------------------------------------------------------------- bantuan

    private function locked(Request $request): ?JsonResponse
    {
        if (IntegrasiApiOtp::terbuka($request->user())) {
            return null;
        }
        return response()->json(['ok' => false, 'terkunci' => true,
            'pesan' => 'Gembok masih terkunci. Verifikasi kata sandi dan OTP WhatsApp terlebih dahulu.'], 423);
    }

    private function validated(Request $request, ?ApiClient $client = null): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:1000',
            'scopes' => 'required|array|min:1',
            'scopes.*' => ['string', Rule::in(array_keys(ApiClient::SCOPES))],
            'pc_ids' => 'nullable|array',
            'pc_ids.*' => 'integer|exists:pcs,id',
            'include_files' => 'boolean',
            'include_secret' => 'boolean',
            'allowed_ips' => 'nullable|array|max:50',
            'allowed_ips.*' => 'string|max:64',
            'webhook_url' => 'nullable|url:https,http|max:500',
            'expires_at' => 'nullable|date|after:now',
        ], [
            'scopes.required' => 'Pilih minimal satu hak akses.',
            'expires_at.after' => 'Tanggal kedaluwarsa harus di masa depan.',
        ]);

        $scopes = array_values(array_unique($data['scopes']));
        $usesStorage = (bool) array_intersect($scopes, ['storage.read', 'storage.write', 'storage.delete']);
        $pcIds = array_values(array_unique(array_map('intval', $data['pc_ids'] ?? [])));
        $errors = [];
        if ($usesStorage && $pcIds === []) {
            $errors['pc_ids'] = 'Pilih minimal satu penyimpanan PC untuk hak penyimpanan.';
        }
        if ((in_array('storage.write', $scopes, true) || in_array('storage.delete', $scopes, true)) && !in_array('storage.read', $scopes, true)) {
            $scopes[] = 'storage.read';
        }
        $ips = array_values(array_filter(array_map('trim', $data['allowed_ips'] ?? []), fn ($v) => $v !== ''));
        foreach ($ips as $ip) {
            if (!self::validIpOrCidr($ip)) {
                $errors['allowed_ips'] = "Alamat IP/CIDR tidak valid: {$ip}";
                break;
            }
        }
        $url = trim((string) ($data['webhook_url'] ?? '')) ?: null;
        if ($url && ($problem = ApiWebhooks::urlProblem($url))) {
            $errors['webhook_url'] = $problem;
        }
        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }

        return [
            'name' => trim($data['name']),
            'description' => $data['description'] ?? null,
            'scopes' => $scopes,
            'pc_ids' => $usesStorage ? $pcIds : [],
            'include_files' => (bool) ($data['include_files'] ?? false),
            'include_secret' => (bool) ($data['include_secret'] ?? false),
            'allowed_ips' => $ips,
            'webhook_url' => $url,
            'expires_at' => $data['expires_at'] ?? null,
        ];
    }

    public static function validIpOrCidr(string $value): bool
    {
        [$ip, $mask] = array_pad(explode('/', $value, 2), 2, null);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if ($mask === null) {
            return true;
        }
        $max = str_contains($ip, ':') ? 128 : 32;
        return ctype_digit($mask) && (int) $mask >= 0 && (int) $mask <= $max && IpUtils::checkIp($ip, $value);
    }

    private function payload(ApiClient $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'description' => $c->description,
            'key_hint' => 'snd_' . $c->key_prefix . '_' . str_repeat('•', 6),
            'scopes' => array_values($c->scopes ?? []),
            'pc_ids' => $c->pcIds(),
            'include_files' => (bool) $c->include_files,
            'include_secret' => (bool) $c->include_secret,
            'allowed_ips' => array_values($c->allowed_ips ?? []),
            'webhook_url' => $c->webhook_url,
            'has_webhook_secret' => filled($c->getAttributes()['webhook_secret'] ?? null),
            'expires_at' => $c->expires_at?->toIso8601String(),
            'is_expired' => $c->isExpired(),
            'is_active' => (bool) $c->is_active,
            'last_used_at' => $c->last_used_at?->toIso8601String(),
            'last_ip' => $c->last_ip,
            'created_at' => $c->created_at?->toIso8601String(),
            'created_by' => $c->creator?->name,
        ];
    }

    private function describe(ApiClient $c): string
    {
        $parts = [implode(', ', $c->scopes ?? [])];
        if ($c->pcIds()) {
            $parts[] = 'PC #' . implode(', #', $c->pcIds());
        }
        $parts[] = $c->include_files ? 'dengan berkas' : 'tanpa berkas';
        $parts[] = $c->include_secret ? 'termasuk RAHASIA' : 'tanpa RAHASIA';
        if ($c->allowed_ips) {
            $parts[] = 'IP ' . implode(', ', $c->allowed_ips);
        }
        return implode('; ', $parts);
    }

    private function audit(Request $request, string $action, ApiClient $client, string $description): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'admin_name' => $request->user()->name,
            'action' => $action,
            'target_personnel' => 'Klien API: ' . $client->name,
            'description' => mb_substr($description, 0, 2000),
            'ip_address' => $request->ip(),
        ]);
    }
}
