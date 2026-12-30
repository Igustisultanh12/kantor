<?php

namespace Tests\Feature;

use App\Models\SkhppPhotoRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Halaman publik pemohon: unggah pas foto lewat link sekali pakai, tanpa membocorkan data lain. */
class SkhppFotoPemohonTest extends TestCase
{
    use SecuritySchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        (require database_path('migrations/2026_12_03_100000_create_skhpp_photo_requests_table.php'))->up();
        (require database_path('migrations/2026_12_04_100000_add_token_hash_lama_to_skhpp_photo_requests_table.php'))->up();
        (require database_path('migrations/2026_12_04_110000_make_letter_details_nullable_on_skhpp_photo_requests_table.php'))->up();
        (require database_path('migrations/2026_12_15_100000_add_pemohon_identity_columns.php'))->up();
        (require database_path('migrations/2026_12_30_140000_widen_skhpp_and_sp_jaga_columns.php'))->up();
    }

    /** @return array{0: SkhppPhotoRequest, 1: string} */
    private function permintaan(array $over = []): array
    {
        $r = SkhppPhotoRequest::create(array_merge([
            'nama' => 'Ketut Uji', 'pengantar_dari' => 'Dandenma RAHASIA', 'pengantar_nomor' => 'B/12/XI/2026',
            'pengantar_tanggal' => '2026-11-30', 'kegiatan' => 'Seleksi Diktukpa', 'is_pernikahan' => false, 'created_by' => 1,
        ], $over));
        $link = $r->issueLink();
        return [$r, substr($link, strrpos($link, '/') + 1)];
    }

    private function foto(string $nama = 'foto.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($nama, 30, 40);
    }

    public function test_open_link_shows_only_name_and_photo_labels(): void
    {
        [, $token] = $this->permintaan();

        $res = $this->get("/foto-skhpp/{$token}")->assertOk();
        $res->assertInertia(fn (Assert $p) => $p
            ->component('Skhpp/FotoPemohon')
            ->where('state', 'buka')
            ->where('nama', 'Ketut Uji')
            ->where('labelFoto.foto_1', 'Foto Utama Personel')
            ->missing('pengantar_dari')->missing('kegiatan')->missing('id'));
        $this->assertStringNotContainsString('RAHASIA', $res->getContent());
        $this->assertStringNotContainsString('Seleksi Diktukpa', $res->getContent());
    }

    public function test_expired_link_shows_message_without_data(): void
    {
        [$r, $token] = $this->permintaan();
        $r->update(['expires_at' => now()->subMinute()]);

        $this->get("/foto-skhpp/{$token}")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('state', 'tidak_berlaku')->missing('nama'));
        $this->post("/foto-skhpp/{$token}", ['foto_1' => $this->foto()]);
        $this->assertNull($r->fresh()->foto_1);
    }

    public function test_upload_stores_photo_and_consumes_link(): void
    {
        [$r, $token] = $this->permintaan();

        $this->post("/foto-skhpp/{$token}", ['foto_1' => $this->foto()])->assertRedirect("/foto-skhpp/{$token}?terkirim=1");

        $r->refresh();
        $this->assertSame('foto_diterima', $r->status);
        $this->assertSame('pemohon', $r->uploaded_via);
        $this->assertNull(SkhppPhotoRequest::findOpenByToken($token));
        Storage::disk('local')->assertExists($r->foto_1);
        $this->get("/foto-skhpp/{$token}?terkirim=1")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('state', 'terkirim')->missing('nama'));
        // Dibuka lagi kemudian (tanpa ?terkirim): tetap "Foto sudah diterima".
        $this->get("/foto-skhpp/{$token}")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('state', 'terkirim')->missing('nama'));
    }

    public function test_link_cannot_be_used_twice(): void
    {
        [$r, $token] = $this->permintaan();
        $this->post("/foto-skhpp/{$token}", ['foto_1' => $this->foto('pertama.jpg')]);
        $pertama = $r->fresh()->foto_1;

        $this->post("/foto-skhpp/{$token}", ['foto_1' => $this->foto('kedua.jpg')])->assertRedirect("/foto-skhpp/{$token}");

        $this->assertSame($pertama, $r->fresh()->foto_1);
        Storage::disk('local')->assertExists($pertama);
    }

    public function test_invalid_file_keeps_link_usable(): void
    {
        [$r, $token] = $this->permintaan();

        $this->post("/foto-skhpp/{$token}", ['foto_1' => UploadedFile::fake()->create('berkas.pdf', 100, 'application/pdf')])
            ->assertSessionHasErrors('foto_1');
        $this->post("/foto-skhpp/{$token}", ['foto_1' => UploadedFile::fake()->image('besar.jpg')->size(11000)])
            ->assertSessionHasErrors('foto_1');

        $this->assertSame($r->id, SkhppPhotoRequest::findOpenByToken($token)?->id);
        $this->assertNull($r->fresh()->foto_1);
    }

    public function test_wedding_requires_two_photos(): void
    {
        [$r, $token] = $this->permintaan(['is_pernikahan' => true]);

        $this->get("/foto-skhpp/{$token}")->assertInertia(fn (Assert $p) => $p
            ->where('labelFoto.foto_1', 'Foto Calon Suami')->where('labelFoto.foto_2', 'Foto Calon Istri'));
        $this->post("/foto-skhpp/{$token}", ['foto_1' => $this->foto()])->assertSessionHasErrors('foto_2');

        $this->assertNotNull(SkhppPhotoRequest::findOpenByToken($token));
        $this->post("/foto-skhpp/{$token}", ['foto_1' => $this->foto(), 'foto_2' => $this->foto('istri.jpg')])->assertRedirect();
        $this->assertNotNull($r->fresh()->foto_2);
    }

    public function test_link_after_staff_upload_says_not_valid_instead_of_received(): void
    {
        [$r, $token] = $this->permintaan();
        $r->forceFill(['foto_1' => 'skhpp_photos/x.jpg', 'uploaded_via' => 'petugas', 'status' => 'foto_diterima'])->save();
        $r->consumeLink();

        $this->get("/foto-skhpp/{$token}")->assertInertia(fn (Assert $p) => $p->where('state', 'tidak_berlaku'));
    }

    public function test_link_still_says_received_after_skhpp_created(): void
    {
        [$r, $token] = $this->permintaan();
        $this->post("/foto-skhpp/{$token}", ['foto_1' => $this->foto()]);
        $r->refresh()->forceFill(['status' => 'selesai'])->save();

        $this->get("/foto-skhpp/{$token}")->assertInertia(fn (Assert $p) => $p->where('state', 'terkirim')->missing('nama'));
    }

    public function test_replaced_link_says_not_valid_instead_of_404(): void
    {
        [$r, $lama] = $this->permintaan();
        $r->issueLink();

        $this->get("/foto-skhpp/{$lama}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('state', 'tidak_berlaku')->missing('nama'));
        $this->post("/foto-skhpp/{$lama}", ['foto_1' => $this->foto()])->assertRedirect("/foto-skhpp/{$lama}");
        $this->assertNull($r->fresh()->foto_1);
    }

    public function test_unknown_token_is_404(): void
    {
        $this->get('/foto-skhpp/' . str_repeat('x', 40))->assertNotFound();
        $this->post('/foto-skhpp/' . str_repeat('x', 40), ['foto_1' => $this->foto()])->assertNotFound();
    }
}
