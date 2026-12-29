<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\AuditLog;
use App\Models\Pc;
use App\Support\Admintel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Pengaturan -> Integrasi API: hanya Admin, aksi pemberi akses wajib gembok (kata sandi + OTP WhatsApp). */
class ApiClientSettingsTest extends TestCase
{
    use SecuritySchema;

    private array $form = ['name' => 'Server Arsip', 'scopes' => ['letters.read'], 'include_files' => false, 'include_secret' => false];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('pcs', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id'); $t->string('pc_name'); $t->string('hardware_id')->nullable();
            $t->unsignedBigInteger('current_usage')->default(0); $t->unsignedBigInteger('max_quota')->default(0); $t->timestamps();
        });
        (require database_path('migrations/2026_12_10_100000_create_api_integration_tables.php'))->up();
        (require database_path('migrations/2026_12_14_100000_add_is_reclassified_to_api_tombstones_table.php'))->up();
    }

    private function admin()
    {
        return $this->makeUser(['role' => 'admin', 'phone' => '081200000001']);
    }

    private function kodeOtpTerakhir(): string
    {
        $pesan = collect(Http::recorded())->map(fn ($r) => $r[0]->data()['msg'] ?? '')
            ->filter(fn ($m) => str_contains($m, 'INTEGRASI API'))->last();
        $this->assertNotNull($pesan, 'Pesan OTP tidak terkirim.');
        preg_match('/\*(\d{6})\*/', $pesan, $m);
        return $m[1];
    }

    private function bukaGembok($admin): void
    {
        $this->actingAs($admin)->postJson('/settings/integrasi-api/otp', ['password' => 'rahasia-123'])->assertOk();
        $this->actingAs($admin)->postJson('/settings/integrasi-api/otp/verifikasi', ['kode' => $this->kodeOtpTerakhir()])->assertOk();
    }

    public function test_only_admin_can_open_page(): void
    {
        $this->actingAs($this->makeUser(['role' => 'staf']))->get('/settings/integrasi-api')->assertStatus(403);
        $this->actingAs($this->admin())->get('/settings/integrasi-api')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Settings/ApiClients')->where('gembok.terbuka', false));
    }

    public function test_create_requires_lock_and_returns_key_once(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/settings/integrasi-api', $this->form)->assertStatus(423);
        $this->assertSame(0, ApiClient::count());

        $this->bukaGembok($admin);
        $res = $this->actingAs($admin)->postJson('/settings/integrasi-api', $this->form + ['webhook_url' => 'https://arsip.example.test/hook'])->assertStatus(201);
        $key = $res->json('key');
        $client = ApiClient::firstOrFail();
        $this->assertSame($client->id, ApiClient::findByKey($key)?->id);
        $this->assertStringStartsWith('whsec_', $res->json('webhook_secret'));
        $this->assertSame(1, AuditLog::where('action', 'API_KLIEN_BUAT')->count());

        // Kunci & rahasia tidak pernah muncul lagi di halaman.
        $this->actingAs($admin)->get('/settings/integrasi-api')->assertDontSee($key)->assertDontSee($res->json('webhook_secret'));
        $this->assertStringNotContainsString($key, json_encode(AuditLog::all()));
    }

    public function test_validation_rules(): void
    {
        $admin = $this->admin();
        $this->bukaGembok($admin);
        $url = '/settings/integrasi-api';

        $this->actingAs($admin)->postJson($url, ['name' => 'X', 'scopes' => ['storage.read']])->assertStatus(422)->assertJsonValidationErrors('pc_ids');
        $this->actingAs($admin)->postJson($url, $this->form + ['allowed_ips' => ['999.1.1.1']])->assertStatus(422)->assertJsonValidationErrors('allowed_ips');
        $this->actingAs($admin)->postJson($url, $this->form + ['webhook_url' => 'https://127.0.0.1:3000/send-message'])->assertStatus(422)->assertJsonValidationErrors('webhook_url');
        $this->actingAs($admin)->postJson($url, ['name' => 'X', 'scopes' => ['hapus.semua']])->assertStatus(422)->assertJsonValidationErrors('scopes.0');

        $pc = Pc::create(['user_id' => $admin->id, 'pc_name' => 'PC A', 'max_quota' => 1]);
        $this->actingAs($admin)->postJson($url, ['name' => 'Tulis', 'scopes' => ['storage.write'], 'pc_ids' => [$pc->id], 'allowed_ips' => ['10.0.0.0/24']])->assertStatus(201);
        $c = ApiClient::where('name', 'Tulis')->firstOrFail();
        $this->assertEqualsCanonicalizing(['storage.write', 'storage.read'], $c->scopes);
        $this->assertSame([$pc->id], $c->pcIds());
    }

    public function test_deactivate_without_lock_but_reactivate_needs_lock(): void
    {
        $admin = $this->admin();
        $client = new ApiClient(['name' => 'A', 'scopes' => ['letters.read'], 'is_active' => true]);
        $key = $client->issueKey();
        $client->save();

        $this->actingAs($admin)->postJson("/settings/integrasi-api/{$client->id}/aktif")->assertOk();
        $this->assertFalse($client->fresh()->is_active);
        $this->flushSession();
        $this->actingAs($admin)->postJson("/settings/integrasi-api/{$client->id}/aktif")->assertStatus(423);
        $this->assertFalse($client->fresh()->is_active);

        $this->bukaGembok($admin);
        $this->actingAs($admin)->postJson("/settings/integrasi-api/{$client->id}/aktif")->assertOk();
        $this->assertTrue($client->fresh()->is_active);

        $baru = $this->actingAs($admin)->postJson("/settings/integrasi-api/{$client->id}/kunci-baru")->assertOk()->json('key');
        $this->assertNull(ApiClient::findByKey($key));
        $this->assertSame($client->id, ApiClient::findByKey($baru)?->id);

        $this->actingAs($admin)->deleteJson("/settings/integrasi-api/{$client->id}")->assertOk();
        $this->assertSame(0, ApiClient::count());
    }

    public function test_otp_stays_usable_when_gateway_is_slow_or_errors_after_sending(): void
    {
        $lambat = fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds');
        foreach ([$lambat, fn () => Http::response(['ok' => false, 'message' => 'Timed Out'], 500)] as $balasan) {
            $this->flushSession();
            $kode = null;
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(function ($request) use (&$kode, $balasan) {
                preg_match('/\*(\d{6})\*/', $request->data()['msg'] ?? '', $m);
                $kode = $m[1] ?? $kode;
                return $balasan();
            });
            $admin = $this->admin();
            $res = $this->actingAs($admin)->postJson('/settings/integrasi-api/otp', ['password' => 'rahasia-123'])->assertOk();
            $this->assertStringContainsString('lambat', $res->json('pesan'));
            $this->actingAs($admin)->postJson('/settings/integrasi-api/otp/verifikasi', ['kode' => $kode])->assertOk();
        }
    }

    public function test_otp_fails_clearly_when_gateway_is_down(): void
    {
        $mati = fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect to 127.0.0.1 port 3000');
        foreach ([$mati, fn () => Http::response(['ok' => false, 'status' => 'not_ready'], 503)] as $balasan) {
            $this->flushSession();
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake($balasan);
            $this->actingAs($this->admin())->postJson('/settings/integrasi-api/otp', ['password' => 'rahasia-123'])->assertStatus(422)->assertJsonPath('ok', false);
        }
    }

    public function test_admintel_address_is_set_from_the_menu(): void
    {
        config(['services.admintel.url' => 'https://dari-env.test']);
        $admin = $this->admin();
        $url = '/settings/integrasi-api/admintel';
        $this->assertSame('https://dari-env.test', Admintel::url());
        $this->actingAs($this->makeUser(['role' => 'staf']))->putJson($url, ['url' => 'https://admintel.test'])->assertForbidden();
        $this->actingAs($admin)->putJson($url, ['url' => 'https://admintel.test'])->assertStatus(423);

        $this->bukaGembok($admin);
        $sinden = 'https://' . parse_url((string) config('app.url'), PHP_URL_HOST);
        foreach (['http://admintel.test', 'https://admintel.test/masuk', 'https://a:b@admintel.test', 'admintel.test', 'javascript:alert(1)', $sinden] as $salah) {
            $this->actingAs($admin)->putJson($url, ['url' => $salah, 'paksa' => true])->assertStatus(422)->assertJsonMissing(['bisa_paksa' => true]);
        }

        // Belum online: ditolak dulu, boleh dipaksa.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['admintel.test/up' => Http::sequence()->push('', 502)->push('', 200)]);
        $this->actingAs($admin)->putJson($url, ['url' => 'https://admintel.test'])->assertStatus(422)->assertJsonPath('bisa_paksa', true);
        $this->assertSame('https://dari-env.test', Admintel::url());

        $this->actingAs($admin)->putJson($url, ['url' => 'https://admintel.test/'])->assertOk();
        $this->assertSame('https://admintel.test', Admintel::url());
        $this->actingAs($admin)->get('/settings/integrasi-api')->assertInertia(fn (Assert $p) => $p->where('admintelUrl', 'https://admintel.test'));
        $this->get('/tracking-sc')->assertRedirect('https://admintel.test');
        // Dari tautan Inertia (halaman login): browser diminta pindah, bukan XHR lintas domain yang diblokir CORS.
        $this->get('/tracking-sc', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) \Inertia\Inertia::getVersion()])->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://admintel.test');
        $this->actingAs($admin)->putJson($url, ['url' => 'https://lain.test', 'paksa' => true])->assertOk();
        $this->assertSame('https://lain.test', Admintel::url());

        // Dikosongkan: benar-benar mati, tidak kembali ke .env.
        $this->actingAs($admin)->putJson($url, ['url' => ''])->assertOk();
        $this->assertSame('', Admintel::url());
        $this->assertSame(3, AuditLog::where('action', 'ADMINTEL_ALAMAT_UBAH')->count());
    }

    public function test_lock_relocks_on_request(): void
    {
        $admin = $this->admin();
        $this->bukaGembok($admin);
        $this->actingAs($admin)->postJson('/settings/integrasi-api/kunci')->assertOk();
        $this->actingAs($admin)->postJson('/settings/integrasi-api', $this->form)->assertStatus(423);
    }
}
