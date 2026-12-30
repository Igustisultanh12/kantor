<?php

namespace Tests\Feature;

use App\Models\SkhppPhotoRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Petugas: buat permintaan foto, status, link baru, unggah foto sendiri, batalkan. */
class SkhppPhotoRequestPetugasTest extends TestCase
{
    use SecuritySchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        (require database_path('migrations/2026_08_05_130000_create_skhpps_and_skhpp_members_tables.php'))->up();
        (require database_path('migrations/2026_11_16_100000_add_form_fields_to_skhpps_table.php'))->up();
        (require database_path('migrations/2026_11_16_170000_add_manual_signature_to_skhpps_table.php'))->up();
        (require database_path('migrations/2026_11_18_120000_add_lampiran_title_fields_to_skhpps_table.php'))->up();
        (require database_path('migrations/2026_11_25_100000_add_mitra_pks_to_skhpps_table.php'))->up();
        (require database_path('migrations/2026_12_03_100000_create_skhpp_photo_requests_table.php'))->up();
        (require database_path('migrations/2026_12_04_100000_add_token_hash_lama_to_skhpp_photo_requests_table.php'))->up();
        (require database_path('migrations/2026_12_04_110000_make_letter_details_nullable_on_skhpp_photo_requests_table.php'))->up();
        (require database_path('migrations/2026_12_15_100000_add_pemohon_identity_columns.php'))->up();
        (require database_path('migrations/2026_12_30_140000_widen_skhpp_and_sp_jaga_columns.php'))->up();
        \Illuminate\Support\Facades\Schema::create('categories', function (\Illuminate\Database\Schema\Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('code'); $t->integer('start_number')->default(1); $t->boolean('is_telegram')->default(false); $t->timestamps();
        });
        \Illuminate\Support\Facades\Schema::create('sub_categories', function (\Illuminate\Database\Schema\Blueprint $t) {
            $t->id(); $t->foreignId('category_id'); $t->string('name'); $t->string('sub_code')->nullable(); $t->timestamps();
        });
        \Illuminate\Support\Facades\DB::table('categories')->insert([
            ['id' => 1, 'name' => 'SKHPP Dinas Militer & PNS', 'code' => 'SKHPP-D'],
            ['id' => 2, 'name' => 'SKHPP Mitra Kerja / Perusahaan', 'code' => 'SKHPP-P'],
        ]);
        \Illuminate\Support\Facades\DB::table('sub_categories')->insert([
            ['id' => 7, 'category_id' => 1, 'name' => 'PNS'],
            ['id' => 8, 'category_id' => 2, 'name' => 'Mitra PKS'],
        ]);
    }

    public function test_create_stores_format_and_letter_type(): void
    {
        $this->actingAs($this->makeUser())->postJson('/skhpp/permintaan-foto', $this->isian(['format' => 'perusahaan', 'letter_sub_category_id' => 8]))
            ->assertOk()->assertJsonPath('format', 'perusahaan')->assertJsonPath('letter_sub_category_id', 8);
    }

    public function test_letter_type_must_belong_to_chosen_format(): void
    {
        $this->actingAs($this->makeUser())->postJson('/skhpp/permintaan-foto', $this->isian(['format' => 'dinas', 'letter_sub_category_id' => 8]))
            ->assertStatus(422)->assertJsonValidationErrors(['letter_sub_category_id']);
    }

    public function test_index_provides_letter_types_for_the_qr_form(): void
    {
        $this->actingAs($this->makeUser())->get('/skhpp')->assertInertia(fn (Assert $p) => $p
            ->where('agendaSurat.dinas.jenis.0.id', 7)->where('agendaSurat.perusahaan.jenis.0.id', 8));
    }

    private function isian(array $over = []): array
    {
        return array_merge([
            'nama' => 'Ketut Uji', 'jenis_identitas' => 'NRP', 'nomor_identitas' => '22608/P', 'tanggal_lahir' => '1990-05-17', 'pengantar_dari' => 'Dandenma', 'pengantar_nomor' => 'B/12/XI/2026',
            'pengantar_tanggal' => '2026-11-30', 'kegiatan' => 'Seleksi Diktukpa', 'is_pernikahan' => false,
            'format' => 'dinas',
        ], $over);
    }

    private function buat(array $over = []): SkhppPhotoRequest
    {
        $id = $this->actingAs($this->makeUser())->postJson('/skhpp/permintaan-foto', $this->isian($over))->assertOk()->json('id');
        return SkhppPhotoRequest::findOrFail($id);
    }

    private function token(string $link): string
    {
        return substr($link, strrpos($link, '/') + 1);
    }

    public function test_staff_creates_request_and_gets_link(): void
    {
        $user = $this->makeUser();
        $res = $this->actingAs($user)->postJson('/skhpp/permintaan-foto', $this->isian())->assertOk();

        $res->assertJsonPath('status', 'menunggu_foto')->assertJsonPath('nama', 'Ketut Uji');
        $this->assertStringContainsString('/foto-skhpp/', $res->json('link'));
        $this->assertTrue(\App\Models\SkhppPhotoRequest::where('nama', 'Ketut Uji')->where('created_by', $user->id)->exists());
    }

    private function waTerkirim(): array
    {
        return collect(\Illuminate\Support\Facades\Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => str_contains($r->url(), ':3000/send'))->values()->all();
    }

    public function test_applicant_gets_whatsapp_instructions_when_link_is_made(): void
    {
        config(['services.admintel.url' => 'https://admintelv.my.id']);
        $r = $this->buat(['no_wa' => '0812-3456-7890']);
        [$wa] = $this->waTerkirim();
        $this->assertSame('6281234567890', $wa['number']);
        foreach (['https://admintelv.my.id', 'Ketut Uji', 'Isi NRP dan tanggal lahir', 'Upload foto SKHPP'] as $x) {
            $this->assertStringContainsString($x, $wa['msg']);
        }
        // Pesan bisa diteruskan orang: tidak boleh memuat data untuk masuk maupun token.
        foreach (['22608', '1990', $r->token] as $x) {
            $this->assertStringNotContainsString($x, $wa['msg']);
        }
        $this->assertSame('terkirim', $r->fresh()->wa_status);
        $mentah = (array) \Illuminate\Support\Facades\DB::table('skhpp_photo_requests')->find($r->id);
        $this->assertStringNotContainsString('3456', $mentah['no_wa']);

        $this->postJson("/skhpp/permintaan-foto/{$r->id}/foto-ulang")->assertOk();
        // Di tes satu proses melayani semua permintaan, jadi antrean afterResponse lama ikut terulang: lihat pesan terakhir.
        $akhir = $this->waTerkirim();
        $this->assertStringContainsString('perlu diganti', end($akhir)['msg']);
        $this->postJson("/skhpp/permintaan-foto/{$r->id}/link-baru")->assertOk();
        $akhir = $this->waTerkirim();
        $this->assertStringNotContainsString('perlu diganti', end($akhir)['msg']);
    }

    public function test_whatsapp_is_optional_and_can_be_sent_later(): void
    {
        $r = $this->buat();
        $this->assertCount(0, $this->waTerkirim());
        $this->postJson("/skhpp/permintaan-foto/{$r->id}/kirim-wa", ['no_wa' => '12345'])->assertStatus(422)->assertJsonValidationErrors('no_wa');
        $this->postJson("/skhpp/permintaan-foto/{$r->id}/kirim-wa", ['no_wa' => '+62 812 3456 7890'])->assertOk();
        [$wa] = $this->waTerkirim();
        $this->assertSame('6281234567890', $wa['number']);
        $this->assertStringContainsString($r->token, $wa['msg']); // ADMINTEL belum aktif: memakai link SINDEN
    }

    public function test_link_is_still_made_when_whatsapp_gateway_is_down(): void
    {
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response(['message' => 'tidak ada sesi'], 503));
        $r = $this->buat(['no_wa' => '081234567890']);
        $this->assertNotNull($r->link());
        $this->assertSame('gagal', $r->fresh()->wa_status);
    }

    public function test_create_requires_identity_name_format_and_wedding_flag(): void
    {
        $this->actingAs($this->makeUser())->postJson('/skhpp/permintaan-foto', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['nama', 'is_pernikahan', 'format', 'jenis_identitas', 'nomor_identitas', 'tanggal_lahir'])
            ->assertJsonMissingValidationErrors(['pengantar_dari', 'pengantar_nomor', 'pengantar_tanggal', 'kegiatan']);
    }

    public function test_letter_details_can_be_left_empty_for_staff_to_fill_later(): void
    {
        $this->actingAs($this->makeUser())->postJson('/skhpp/permintaan-foto', [
            'nama' => 'Regina Uji', 'jenis_identitas' => 'NIK', 'nomor_identitas' => '3515081205640009', 'tanggal_lahir' => '1990-05-17', 'is_pernikahan' => true, 'format' => 'dinas',
            'pengantar_dari' => '', 'pengantar_nomor' => '', 'pengantar_tanggal' => '', 'kegiatan' => '',
        ])->assertOk()
            ->assertJsonPath('pengantar_dari', null)->assertJsonPath('pengantar_tanggal', null)->assertJsonPath('kegiatan', null);
    }

    public function test_guest_cannot_create_request(): void
    {
        $this->post('/skhpp/permintaan-foto', $this->isian())->assertRedirect();
        $this->assertDatabaseCount('skhpp_photo_requests', 0);
    }

    public function test_show_returns_status(): void
    {
        $r = $this->buat();
        $this->getJson("/skhpp/permintaan-foto/{$r->id}")->assertOk()->assertJsonPath('id', $r->id)->assertJsonPath('status', 'menunggu_foto');
    }

    public function test_relink_invalidates_old_link(): void
    {
        $r = $this->buat();
        $lama = $this->token($r->link());

        $baru = $this->postJson("/skhpp/permintaan-foto/{$r->id}/link-baru")->assertOk()->json('link');

        $this->assertNull(SkhppPhotoRequest::findOpenByToken($lama));
        $this->assertSame($r->id, SkhppPhotoRequest::findOpenByToken($this->token($baru))?->id);
    }

    public function test_staff_upload_replaces_photos_and_closes_link(): void
    {
        $r = $this->buat();
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('a.jpg', 30, 40)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('status', 'foto_diterima')->assertJsonPath('uploaded_via', 'petugas')->assertJsonPath('link', null)
            ->assertJsonPath('foto_1_url', "/skhpp/permintaan-foto/{$r->id}/foto/1?v=" . basename($r->fresh()->foto_1)); // rute wajib login, bukan /storage
        $pertama = $r->fresh()->foto_1;
        Storage::disk('local')->assertExists($pertama);
        $this->assertStringStartsWith('skhpp_photos/', $pertama);

        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('b.jpg', 30, 40)], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertMissing($pertama);
        Storage::disk('local')->assertExists($r->fresh()->foto_1);
    }

    public function test_request_photo_is_private_and_needs_login(): void
    {
        $r = $this->buat();
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('a.jpg', 30, 40)], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->get("/skhpp/permintaan-foto/{$r->id}/foto/1")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get("/skhpp/permintaan-foto/{$r->id}/foto/2")->assertNotFound();
        $this->get("/skhpp/permintaan-foto/{$r->id}/foto/3")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get("/skhpp/permintaan-foto/{$r->id}/foto/1")->assertRedirect();
    }

    public function test_request_photo_again_deletes_old_photos_and_issues_new_link(): void
    {
        $r = $this->buat(['is_pernikahan' => true]);
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", [
            'foto_1' => UploadedFile::fake()->image('a.jpg', 30, 40), 'foto_2' => UploadedFile::fake()->image('b.jpg', 30, 40),
        ], ['Accept' => 'application/json'])->assertOk();
        [$f1, $f2] = [$r->fresh()->foto_1, $r->fresh()->foto_2];

        $res = $this->postJson("/skhpp/permintaan-foto/{$r->id}/foto-ulang")->assertOk()
            ->assertJsonPath('status', 'menunggu_foto')->assertJsonPath('foto_1_url', null)->assertJsonPath('foto_2_url', null);

        Storage::disk('local')->assertMissing($f1);
        Storage::disk('local')->assertMissing($f2);
        $this->assertSame($r->id, SkhppPhotoRequest::findOpenByToken($this->token($res->json('link')))?->id);
    }

    public function test_wedding_staff_upload_needs_both_photos(): void
    {
        $r = $this->buat(['is_pernikahan' => true]);
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('a.jpg', 30, 40)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors(['foto_2']);
    }

    public function test_cancel_deletes_photos(): void
    {
        $r = $this->buat();
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('a.jpg', 30, 40)], ['Accept' => 'application/json']);
        $foto = $r->fresh()->foto_1;

        $this->deleteJson("/skhpp/permintaan-foto/{$r->id}")->assertOk();
        $this->assertSame('batal', $r->fresh()->status);
        Storage::disk('local')->assertMissing($foto);

        $selesai = $this->buat();
        $selesai->update(['status' => 'selesai']);
        $this->deleteJson("/skhpp/permintaan-foto/{$selesai->id}")->assertStatus(422);
        $this->postJson("/skhpp/permintaan-foto/{$selesai->id}/link-baru")->assertStatus(422);
    }

    /**
     * Simulasikan aksi petugas lain yang menyelinap tepat setelah baris permintaan dibaca
     * (mis. "Lanjutkan ke SKHPP" selesai): status berubah sebelum aksi ini sempat mengunci baris.
     */
    private function selesaiSetelahDibaca(SkhppPhotoRequest $r): void
    {
        $sudah = false;
        \Illuminate\Support\Facades\DB::listen(function ($q) use ($r, &$sudah) {
            if (!$sudah && str_starts_with(strtolower(ltrim($q->sql)), 'select') && str_contains($q->sql, 'skhpp_photo_requests')) {
                $sudah = true;
                \Illuminate\Support\Facades\DB::table('skhpp_photo_requests')->where('id', $r->id)->update(['status' => 'selesai', 'skhpp_id' => 99]);
            }
        });
    }

    public function test_cancel_racing_with_finished_skhpp_keeps_photos(): void
    {
        $r = $this->buat();
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('a.jpg', 30, 40)], ['Accept' => 'application/json']);
        $foto = $r->fresh()->foto_1;

        $this->selesaiSetelahDibaca($r);
        $this->deleteJson("/skhpp/permintaan-foto/{$r->id}")->assertStatus(422);

        Storage::disk('local')->assertExists($foto);
        $this->assertSame('selesai', $r->fresh()->status);
    }

    public function test_photo_again_racing_with_finished_skhpp_keeps_photos(): void
    {
        $r = $this->buat();
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('a.jpg', 30, 40)], ['Accept' => 'application/json']);
        $foto = $r->fresh()->foto_1;

        $this->selesaiSetelahDibaca($r);
        $this->postJson("/skhpp/permintaan-foto/{$r->id}/foto-ulang")->assertStatus(422);

        Storage::disk('local')->assertExists($foto);
    }

    public function test_staff_reupload_racing_with_finished_skhpp_keeps_photos(): void
    {
        $r = $this->buat();
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('a.jpg', 30, 40)], ['Accept' => 'application/json']);
        $foto = $r->fresh()->foto_1;

        $this->selesaiSetelahDibaca($r);
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('b.jpg', 30, 40)], ['Accept' => 'application/json'])->assertStatus(422);

        Storage::disk('local')->assertExists($foto);
        $this->assertSame($foto, $r->fresh()->foto_1);
    }

    public function test_index_lists_open_requests(): void
    {
        $buka = $this->buat(['nama' => 'Terbuka']);
        $this->buat(['nama' => 'Dibatalkan'])->update(['status' => 'batal']);
        $this->buat(['nama' => 'Selesai'])->update(['status' => 'selesai']);

        $this->get('/skhpp')->assertInertia(fn (Assert $p) => $p
            ->has('permintaanFoto', 1)
            ->where('permintaanFoto.0.id', $buka->id));
    }
}
