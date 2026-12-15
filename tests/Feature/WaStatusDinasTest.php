<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

class WaStatusDinasTest extends TestCase
{
    use SecuritySchema;

    public function test_qr_dinas_tampil_walau_sesi_lain_terhubung(): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake([
            '127.0.0.1:3000/status' => Http::response(['ok' => true, 'status' => 'ONLINE', 'qr' => null, 'sessions' => [
                ['sessionId' => 'pribadi', 'status' => 'CONNECTED', 'phone' => '62811'],
                ['sessionId' => 'dinas', 'status' => 'QR_READY', 'phone' => null],
            ]]),
            '127.0.0.1:3000/sessions/dinas/qr' => Http::response(['ok' => true, 'qr' => 'data:image/png;base64,QRDINAS']),
        ]);

        $this->actingAs($this->makeUser(['role' => 'admin']))->getJson('/admin/setting/wa-status')
            ->assertOk()->assertJson(['status' => 'WAITING_SCAN', 'qr' => 'data:image/png;base64,QRDINAS', 'session_status' => 'QR_READY']);
    }

    public function test_sesi_dinas_tersangkut_dibuat_ulang_saat_hubungkan(): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake([
            '127.0.0.1:3000/status' => Http::response(['ok' => true, 'sessions' => [['sessionId' => 'dinas', 'status' => 'CONNECTING']]]),
            '127.0.0.1:3000/sessions' => Http::response(['ok' => true, 'status' => 'CONNECTING']),
        ]);

        $this->actingAs($this->makeUser(['role' => 'admin']))->postJson('/admin/setting/wa-connect')->assertOk();

        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/sessions') && $r['sessionId'] === 'dinas');
    }
}
