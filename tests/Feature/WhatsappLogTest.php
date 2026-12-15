<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Services\WhatsappService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

class WhatsappLogTest extends TestCase
{
    use SecuritySchema;

    protected function setUp(): void
    {
        parent::setUp(); // setUpSecuritySchema() dijalankan otomatis oleh trait
        Schema::create('whatsapp_logs', function (Blueprint $t) {
            $t->id(); $t->string('phone', 32)->nullable(); $t->string('status', 16); $t->string('summary', 160)->nullable();
            $t->string('source', 120)->nullable(); $t->string('error', 255)->nullable(); $t->boolean('essential')->default(false);
            $t->foreignId('user_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
    }

    private function gateway(callable $respon): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(['127.0.0.1:3000/*' => $respon]);
    }

    public function test_pesan_terkirim_dicatat_tanpa_kode(): void
    {
        $hasil = WhatsappService::kirim('0812-3456-789', "*Kode OTP SINDEN: 482913*\nJangan bagikan kode ini.", null, true);

        $this->assertSame(WhatsappService::TERKIRIM, $hasil);
        $log = WhatsappLog::sole();
        $this->assertSame('628123456789', $log->phone);
        $this->assertSame('terkirim', $log->status);
        $this->assertSame('Kode OTP SINDEN: ••••', $log->summary);
        $this->assertStringNotContainsString('482913', json_encode($log->toArray()));
        $this->assertStringStartsWith('WhatsappLogTest:', $log->source);
        $this->assertTrue($log->essential);
    }

    public function test_gateway_mati_dicatat_gagal(): void
    {
        $this->gateway(fn () => throw new ConnectionException('cURL error 7: Failed to connect to 127.0.0.1 port 3000'));

        $this->assertFalse(WhatsappService::sendMessage('081200000009', 'Notifikasi surat'));
        $log = WhatsappLog::sole();
        $this->assertSame('gagal', $log->status);
        $this->assertStringContainsString('tidak berjalan', $log->error);
    }

    public function test_gateway_503_dicatat_gagal_dan_500_tidak_pasti(): void
    {
        $this->gateway(fn () => Http::response('Sesi tidak ada', 503));
        WhatsappService::kirim('081200000009', 'Halo');
        $this->gateway(fn () => Http::response('Error', 500));
        WhatsappService::kirim('081200000009', 'Halo');

        $this->assertSame(['gagal', 'tidak_pasti'], WhatsappLog::orderBy('id')->pluck('status')->all());
        $this->assertStringContainsString('HTTP 503', WhatsappLog::orderBy('id')->first()->error);
    }

    public function test_token_aktivasi_disamarkan_di_ringkasan(): void
    {
        $this->assertSame('Token: ••••', WhatsappLog::ringkas("*Token: AB12CD*\nlanjut"));
        $this->assertSame('AKTIVASI AKSES SI SINDEN', WhatsappLog::ringkas("*AKTIVASI AKSES SI SINDEN*\n\nMohon izin"));
    }

    public function test_halaman_log_khusus_admin(): void
    {
        WhatsappService::kirim('081200000001', 'Pesan uji');
        $this->gateway(fn () => Http::response('x', 503));
        WhatsappService::kirim('081200000002', 'Pesan uji 2');

        $this->actingAs($this->makeUser(['role' => 'staf']))->get('/whatsapp-logs')->assertStatus(403);

        $this->actingAs($this->makeUser(['role' => 'admin']))->get('/whatsapp-logs?status=gagal')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('WhatsappLogs/Index')
                ->where('counts.terkirim', 1)->where('counts.gagal', 1)
                ->has('logs.data', 1)->where('logs.data.0.phone', '6281200000002'));
    }
}
