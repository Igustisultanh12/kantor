<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

class KirimUlangAktivasiTest extends TestCase
{
    use SecuritySchema;

    public function test_kirim_ulang_token_ke_wa_personel_belum_aktivasi(): void
    {
        $baru = $this->makeUser(['is_active' => false, 'activation_token' => 'SINDEN-AB12CD', 'phone' => '081211112222']);

        $this->actingAs($this->makeUser(['role' => 'admin']))
            ->postJson("/users/{$baru->id}/kirim-ulang-aktivasi")
            ->assertOk()->assertJson(['success' => true, 'status' => 'terkirim']);

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '127.0.0.1:3000/send')
            && $r['number'] === '6281211112222' && str_contains($r['msg'], 'SINDEN-AB12CD'));
        $this->assertSame('SINDEN-AB12CD', $baru->fresh()->activation_token); // token tidak diganti
    }

    public function test_ditolak_untuk_akun_aktif_dan_non_admin(): void
    {
        $aktif = $this->makeUser(['is_active' => true, 'phone' => '081233334444']);
        $baru = $this->makeUser(['is_active' => false, 'activation_token' => 'SINDEN-ZZ99YY', 'phone' => '081255556666']);

        $this->actingAs($this->makeUser(['role' => 'admin']))->postJson("/users/{$aktif->id}/kirim-ulang-aktivasi")->assertStatus(422);
        $this->actingAs($this->makeUser(['role' => 'staf']))->postJson("/users/{$baru->id}/kirim-ulang-aktivasi")->assertStatus(403);
        Http::assertNothingSent();
    }

    public function test_daftar_pengguna_memberi_penanda_tanpa_membocorkan_token(): void
    {
        $baru = $this->makeUser(['is_active' => false, 'activation_token' => 'SINDEN-QQ11WW']);
        $suspend = $this->makeUser(['is_active' => false]);

        $this->actingAs($this->makeUser(['role' => 'admin']))->get('/users')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Users/Index')
                ->where('users.data', fn ($rows) => collect($rows)->firstWhere('id', $baru->id)['belum_aktivasi'] === true
                    && collect($rows)->firstWhere('id', $suspend->id)['belum_aktivasi'] === false
                    && !str_contains(json_encode($rows), 'SINDEN-QQ11WW')));
    }
}
