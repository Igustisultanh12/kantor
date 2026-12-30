<?php

namespace Tests\Feature;

use App\Models\ScSubmission;
use App\Models\Skhpp;
use App\Models\SkhppPhotoRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Tracking SC mengikuti SKHPP: link foto = 2, foto masuk = 3, SKHPP jadi = 4, disahkan = 5; mulai tahap 6 diatur Sintel. */
class TrackingScOtomatisTest extends TestCase
{
    use SecuritySchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        foreach ([
            '2026_08_05_130000_create_skhpps_and_skhpp_members_tables', '2026_11_16_100000_add_form_fields_to_skhpps_table',
            '2026_11_16_170000_add_manual_signature_to_skhpps_table', '2026_11_18_120000_add_lampiran_title_fields_to_skhpps_table',
            '2026_11_25_100000_add_mitra_pks_to_skhpps_table', '2026_12_03_100000_create_skhpp_photo_requests_table',
            '2026_12_04_100000_add_token_hash_lama_to_skhpp_photo_requests_table', '2026_12_04_110000_make_letter_details_nullable_on_skhpp_photo_requests_table',
            '2026_08_07_120000_create_app_notifications_table', '2026_12_10_100000_create_api_integration_tables',
            '2026_12_14_100000_add_is_reclassified_to_api_tombstones_table', '2026_12_15_100000_add_pemohon_identity_columns',
            '2026_12_30_140000_widen_skhpp_and_sp_jaga_columns',
        ] as $m) {
            (require database_path("migrations/{$m}.php"))->up();
        }
        ScSubmission::ensureSchema();
        (require database_path('migrations/2026_12_17_100000_add_tracking_otomatis_to_sc_submissions_table.php'))->up();
        (new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'))->setValue(null, []);
        Schema::create('categories', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('code'); $t->integer('start_number')->default(1); $t->timestamps();
        });
        Schema::create('sub_categories', function (Blueprint $t) {
            $t->id(); $t->foreignId('category_id'); $t->string('name'); $t->timestamps();
        });
        Schema::create('letter_logs', function (Blueprint $t) {
            $t->id(); $t->string('full_number'); $t->string('sequence'); $t->string('priority')->nullable(); $t->foreignId('category_id');
            $t->foreignId('sub_category_id')->nullable(); $t->text('subject')->nullable(); $t->string('recipient')->nullable(); $t->date('date')->nullable();
            $t->boolean('is_archived')->default(false); $t->foreignId('user_id')->nullable(); $t->timestamps();
        });
    }

    private function mintaFoto(array $over = []): SkhppPhotoRequest
    {
        $id = $this->actingAs($this->makeUser())->postJson('/skhpp/permintaan-foto', array_merge([
            'nama' => 'Budi Uji', 'jenis_identitas' => 'NRP', 'nomor_identitas' => '22608/P', 'tanggal_lahir' => '1990-05-17',
            'no_wa' => '081234567890', 'kegiatan' => 'Seleksi Diktukpa', 'is_pernikahan' => false, 'format' => 'dinas',
        ], $over))->assertOk()->json('id');

        return SkhppPhotoRequest::findOrFail($id);
    }

    private function unggah(SkhppPhotoRequest $r): void
    {
        $this->post("/skhpp/permintaan-foto/{$r->id}/foto", ['foto_1' => UploadedFile::fake()->image('f.jpg', 30, 40)], ['Accept' => 'application/json'])->assertOk();
    }

    private function buatSkhpp(array $over = []): Skhpp
    {
        $this->actingAs($this->makeUser(['role' => 'admin']))->post('/skhpp', array_merge([
            'kategori_personel' => 'militer', 'is_pernikahan' => false, 'surat_pengantar' => 'Surat', 'nama' => 'Budi Uji', 'jenis_identitas' => 'NRP',
            'pangkat_korps_nrp' => 'Kapten Laut (K/W) NRP 22608/P', 'jabatan_pekerjaan' => 'Paur', 'tempat_lahir' => 'Surabaya', 'tanggal_lahir' => '1990-05-17',
            'jenis_kelamin' => 'Laki-laki', 'agama' => 'Hindu', 'alamat' => 'Jl. Uji', 'peruntukan' => 'Seleksi',
        ], $over))->assertSessionHasNoErrors();

        return Skhpp::latest('id')->firstOrFail();
    }

    private function tahap(): int
    {
        $this->assertSame(1, ScSubmission::count()); // selalu berkas yang sama, tidak dobel

        return (int) ScSubmission::firstOrFail()->current_stage;
    }

    public function test_tracking_follows_photo_link_until_commander_signs(): void
    {
        $r = $this->mintaFoto();
        $this->assertSame(2, $this->tahap());
        $sc = ScSubmission::firstOrFail();
        $this->assertSame(['22608', 'nrp', '081234567890', 'Seleksi Diktukpa', '1990-05-17'],
            [$sc->identifier_number, $sc->identifier_type, $sc->phone, $sc->keperluan, $sc->tanggal_lahir->format('Y-m-d')]);

        $this->unggah($r);
        $this->assertSame(3, $this->tahap());

        $skhpp = $this->buatSkhpp(['photo_request_id' => $r->id]);
        $this->assertSame(4, $this->tahap());
        $sc->refresh();
        $this->assertSame($skhpp->id, (int) $sc->skhpp_id);
        $this->assertNull($sc->nomor_skhpp); // nomor baru diperlihatkan setelah disahkan

        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/approve")->assertRedirect();
        $this->assertSame(5, $this->tahap());
        $this->assertSame($skhpp->fresh()->nomor_skhpp, $sc->fresh()->nomor_skhpp);
        $this->assertSame([1, 2, 3, 4, 5], DB::table('sc_submission_logs')->orderBy('id')->pluck('stage')->map(fn ($s) => (int) $s)->all());
    }

    public function test_photo_retake_and_commander_revision_move_tracking_back(): void
    {
        $r = $this->mintaFoto();
        $this->unggah($r);
        $this->postJson("/skhpp/permintaan-foto/{$r->id}/foto-ulang")->assertOk();
        $this->assertSame(2, $this->tahap());
        $this->unggah($r);

        $skhpp = $this->buatSkhpp(['photo_request_id' => $r->id]);
        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/reject", ['catatan_revisi' => 'RAHASIA internal']);
        $this->assertSame(3, $this->tahap());
        $this->assertStringNotContainsString('RAHASIA', json_encode([DB::table('sc_submissions')->get(), DB::table('sc_submission_logs')->get()]));
    }

    public function test_manual_signature_also_waits_for_commander(): void
    {
        $this->buatSkhpp(['ttd_mode' => 'manual', 'foto_1' => UploadedFile::fake()->image('f.jpg', 30, 40)]);
        $this->assertSame(4, $this->tahap());
    }

    public function test_sintel_stages_are_never_changed_by_skhpp(): void
    {
        $skhpp = $this->buatSkhpp(['foto_1' => UploadedFile::fake()->image('f.jpg', 30, 40)]);
        ScSubmission::firstOrFail()->update(['current_stage' => 8, 'catatan_petugas' => 'Dari Sintel']);

        $this->actingAs($this->makeUser(['role' => 'admin']))->post("/skhpp/{$skhpp->id}/resubmit-tte")->assertRedirect();
        $this->assertSame(8, $this->tahap());
        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/approve")->assertRedirect();
        $this->assertSame(8, $this->tahap());
        $this->assertSame('Dari Sintel', ScSubmission::firstOrFail()->catatan_petugas);
    }

    public function test_existing_manual_submission_is_continued_not_duplicated(): void
    {
        $manual = ScSubmission::create(['tracking_code' => 'SC-UJI', 'nama' => 'Budi', 'identifier_type' => 'nrp', 'identifier_number' => '22608/P', 'kesatuan' => 'Denma', 'current_stage' => 1, 'status' => 'proses']);
        $r = $this->mintaFoto();
        $this->assertSame(2, $this->tahap());
        $this->assertSame(['Budi', 'Denma'], [$manual->fresh()->nama, $manual->fresh()->kesatuan]); // isian petugas tidak ditimpa

        // Link dibatalkan: berkas yang didaftarkan petugas tetap ada.
        $this->deleteJson("/skhpp/permintaan-foto/{$r->id}")->assertOk();
        $this->assertNotNull($manual->fresh());
    }

    public function test_same_number_with_other_birth_date_is_another_person(): void
    {
        ScSubmission::create(['tracking_code' => 'SC-UJI', 'nama' => 'Orang Lain', 'identifier_type' => 'nrp', 'identifier_number' => '22608', 'tanggal_lahir' => '1970-01-01', 'current_stage' => 1, 'status' => 'proses']);
        $this->mintaFoto();
        $this->assertSame(2, ScSubmission::count());
    }

    public function test_cancelled_link_and_deleted_draft_remove_their_automatic_tracking(): void
    {
        $r = $this->mintaFoto();
        $this->deleteJson("/skhpp/permintaan-foto/{$r->id}")->assertOk();
        $this->assertSame(0, ScSubmission::count());

        $skhpp = $this->buatSkhpp(['foto_1' => UploadedFile::fake()->image('f.jpg', 30, 40)]);
        $this->assertSame(4, $this->tahap());
        $this->actingAs($this->makeUser(['role' => 'admin']))->delete("/skhpp/{$skhpp->id}")->assertRedirect();
        $this->assertSame(0, ScSubmission::count());
    }

    public function test_company_request_is_tracked_as_company(): void
    {
        $this->mintaFoto(['format' => 'perusahaan', 'jenis_identitas' => 'NIK', 'nomor_identitas' => '3515081205640009']);
        $this->assertSame(['perusahaan', 'nik'], [ScSubmission::firstOrFail()->kategori_sc, ScSubmission::firstOrFail()->identifier_type]);
    }

    /** Isi pesan WhatsApp yang dikirim ke satu nomor. */
    private function pesanKe(string $nomor): string
    {
        return \Illuminate\Support\Facades\Http::recorded(fn ($r) => str_contains($r->url(), ':3000/send') && $r['number'] === $nomor)
            ->map(fn ($p) => $p[0]['msg'])->implode("\n=====\n");
    }

    public function test_whatsapp_button_follows_photo_and_number_can_be_corrected(): void
    {
        // Tanpa nomor di awal: di tes, antrean afterResponse lama ikut terulang dan mengaburkan pesan berikutnya.
        $r = $this->mintaFoto(['no_wa' => null]);
        $url = "/skhpp/permintaan-foto/{$r->id}/kirim-wa";

        // Simpan nomor saja: tidak ada pesan, Tracking SC ikut memakai nomor baru.
        $this->postJson($url, ['no_wa' => '081200000001', 'kirim' => false])->assertOk()->assertJsonPath('no_wa', '081200000001');
        $this->assertSame('', $this->pesanKe('6281200000001'));
        $this->assertSame('081200000001', ScSubmission::firstOrFail()->phone);

        // Foto sudah ada: tracking.
        $this->unggah($r);
        $this->postJson($url, ['no_wa' => '081200000002'])->assertOk()->assertJsonPath('wa_hasil', 'terkirim');
        $pesan = $this->pesanKe('6281200000002');
        $this->assertStringContainsString('Tahap 3 dari 10', $pesan);
        foreach (['22608', '1990', 'PERMINTAAN PAS FOTO'] as $x) {
            $this->assertStringNotContainsString($x, $pesan);
        }

        // Foto belum ada: tombol yang sama mengirim petunjuk foto, dan link yang kedaluwarsa diperbarui.
        $this->postJson("/skhpp/permintaan-foto/{$r->id}/foto-ulang")->assertOk();
        $r->fresh()->forceFill(['expires_at' => now()->subHour()])->save();
        $this->postJson($url, ['no_wa' => '081200000003'])->assertOk()->assertJsonPath('link_kedaluwarsa', false)->assertJsonPath('wa_hasil', null);
        $pesan = $this->pesanKe('6281200000003');
        $this->assertStringContainsString('PERMINTAAN PAS FOTO', $pesan);
        $this->assertStringNotContainsString('Tahap', $pesan);
    }

    public function test_tracking_whatsapp_from_skhpp_list(): void
    {
        $r = $this->mintaFoto();
        $this->unggah($r);
        $skhpp = $this->buatSkhpp(['photo_request_id' => $r->id]);
        $this->getJson("/skhpp/{$skhpp->id}/wa")->assertOk()->assertJsonPath('no_wa', '081234567890');
        $this->postJson("/skhpp/{$skhpp->id}/wa", ['no_wa' => 'salah'])->assertStatus(422)->assertJsonValidationErrors('no_wa');
        $this->postJson("/skhpp/{$skhpp->id}/wa", ['no_wa' => '081200000004'])->assertOk()->assertJsonPath('wa_hasil', 'terkirim');
        $this->assertStringContainsString('Tahap 4 dari 10', $this->pesanKe('6281200000004'));

        // Nomor yang diperbaiki tidak kembali ke nomor lama saat tahap maju.
        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/approve")->assertRedirect();
        $this->assertSame('081200000004', ScSubmission::firstOrFail()->phone);
        $this->assertSame('081200000004', $r->fresh()->no_wa);
    }

    public function test_old_skhpp_without_tracking_is_registered_when_whatsapp_is_sent(): void
    {
        $skhpp = $this->buatSkhpp(['foto_1' => UploadedFile::fake()->image('f.jpg', 30, 40)]);
        ScSubmission::query()->delete();
        $this->getJson("/skhpp/{$skhpp->id}/wa")->assertOk()->assertJsonPath('no_wa', null);
        $this->postJson("/skhpp/{$skhpp->id}/wa", ['no_wa' => '081200000005', 'kirim' => false])->assertOk()->assertJsonPath('wa_hasil', null);
        $this->assertSame(4, $this->tahap());
        $this->assertSame('081200000005', ScSubmission::firstOrFail()->phone);
        $this->assertSame('', $this->pesanKe('6281200000005'));

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->getJson("/skhpp/{$skhpp->id}/wa")->assertUnauthorized();
    }

    public function test_sync_button_adds_running_files_once(): void
    {
        $r = $this->mintaFoto();
        $this->unggah($r);
        $this->buatSkhpp(['nama' => 'Orang Kedua', 'pangkat_korps_nrp' => 'Serda NRP 33333', 'foto_1' => UploadedFile::fake()->image('f.jpg', 30, 40)]);
        ScSubmission::query()->delete(); // berkas yang sudah berjalan sebelum pembaruan ini

        foreach ([1, 2] as $_) {
            $this->post('/sc-submissions/sync-skhpp')->assertRedirect();
        }
        $this->assertSame([3, 4], ScSubmission::orderBy('current_stage')->pluck('current_stage')->all());
    }
}