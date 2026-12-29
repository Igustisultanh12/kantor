<?php

namespace Tests\Feature\Security;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** 403 untuk personel yang login tampil sebagai SweetAlert, tanpa mengubah status maupun respons non-halaman. */
class AksesDitolakTest extends TestCase
{
    use SecuritySchema;

    public function test_forbidden_page_is_shown_inside_the_app(): void
    {
        $this->actingAs($this->makeUser());
        $this->get('/users')->assertForbidden()->assertInertia(fn (Assert $p) => $p
            ->component('AksesDitolak')->where('pesan', 'Anda tidak memiliki otoritas untuk mengakses halaman ini.'));

        $this->get('/users', ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => (string) \Inertia\Inertia::getVersion()])->assertForbidden()
            ->assertHeaderMissing('X-Inertia')->assertJson(['message' => 'Anda tidak memiliki otoritas untuk mengakses halaman ini.']);
    }

    /** Semua menu yang dibatasi peran/izin, termasuk yang ditambahkan nanti. */
    public function test_every_restricted_menu_uses_the_same_dialog(): void
    {
        $this->actingAs($this->makeUser(['role' => 'personel']));
        $dicek = [];
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $rute) {
            $dibatasi = collect($rute->gatherMiddleware())->contains(fn ($m) => is_string($m) && preg_match('/^(role|perm):/', $m));
            if (!$dibatasi || !in_array('GET', $rute->methods(), true) || str_contains($rute->uri(), '{') || str_starts_with($rute->uri(), 'api/')) {
                continue;
            }
            $res = $this->get('/' . $rute->uri());
            if ($res->status() !== 403) {
                continue; // peran personel memang boleh
            }
            $res->assertInertia(fn (Assert $p) => $p->component('AksesDitolak'));
            $dicek[] = $rute->uri();
        }
        $this->assertGreaterThan(5, count($dicek), implode(', ', $dicek));
    }

    public function test_images_and_json_keep_plain_403(): void
    {
        $this->actingAs($this->makeUser());
        $this->assertStringNotContainsString('AksesDitolak', $this->get('/users', ['Accept' => 'image/avif,*/*;q=0.8'])->assertForbidden()->getContent());
        $this->getJson('/users')->assertForbidden()->assertJsonStructure(['message']);
    }
}
