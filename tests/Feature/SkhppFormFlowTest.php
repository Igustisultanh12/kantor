<?php

namespace Tests\Feature;

use App\Models\Skhpp;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Form SKHPP → pengesahan: jenis identitas, pengikut, nomor manual, dan sinkron Jenis Surat ke Agenda Surat. */
class SkhppFormFlowTest extends TestCase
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
        Schema::create('categories', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('code'); $t->integer('start_number')->default(1); $t->boolean('is_telegram')->default(false); $t->timestamps();
        });
        Schema::create('sub_categories', function (Blueprint $t) {
            $t->id(); $t->foreignId('category_id'); $t->string('name'); $t->string('sub_code')->nullable(); $t->timestamps();
        });
        Schema::create('letter_logs', function (Blueprint $t) {
            $t->id(); $t->string('full_number'); $t->string('sequence'); $t->string('priority')->nullable(); $t->foreignId('category_id');
            $t->foreignId('sub_category_id')->nullable(); $t->text('subject')->nullable(); $t->string('recipient')->nullable(); $t->date('date')->nullable();
            $t->boolean('is_archived')->default(false); $t->string('number')->nullable(); $t->foreignId('user_id')->nullable(); $t->timestamps();
        });
        Schema::create('letters', function (Blueprint $t) {
            $t->id(); $t->string('type'); $t->foreignId('category_id')->nullable(); $t->foreignId('sub_category_id')->nullable(); $t->string('security_level')->nullable();
            $t->string('letter_number'); $t->string('subject'); $t->date('date')->nullable(); $t->string('issuer')->nullable(); $t->string('file_path'); $t->timestamps();
        });
        DB::table('categories')->insert(['id' => 1, 'name' => 'SKHPP Dinas Militer & PNS', 'code' => 'SKHPP-D']);
        DB::table('sub_categories')->insert(['id' => 7, 'category_id' => 1, 'name' => 'PNS']);
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'kategori_personel' => 'sipil_dinas', 'is_pernikahan' => false, 'surat_pengantar' => 'Surat uji',
            'nama' => 'Ketut Uji', 'jenis_identitas' => 'NIP', 'pangkat_korps_nrp' => 'Penata III/c NIP 197305121998031002',
            'jabatan_pekerjaan' => 'Staf', 'tempat_lahir' => 'Denpasar', 'tanggal_lahir' => '1973-05-12',
            'jenis_kelamin' => 'Laki-laki', 'agama' => 'Hindu', 'alamat' => 'Jl. Uji', 'peruntukan' => 'uji',
            'foto_1' => UploadedFile::fake()->image('foto.jpg', 30, 40),
        ], $over);
    }

    private function permintaanFoto(array $over = []): \App\Models\SkhppPhotoRequest
    {
        return \App\Models\SkhppPhotoRequest::create(array_merge([
            'nama' => 'Ketut Uji', 'pengantar_dari' => 'Dandenma', 'pengantar_nomor' => 'B/12/XI/2026',
            'pengantar_tanggal' => '2026-11-30', 'kegiatan' => 'Seleksi Diktukpa', 'is_pernikahan' => false,
            'status' => 'foto_diterima', 'foto_1' => 'skhpp_photos/a.jpg', 'created_by' => 1,
        ], $over));
    }

    public function test_store_uses_photo_from_request_and_closes_it(): void
    {
        $r = $this->permintaanFoto();
        $payload = $this->payload(['photo_request_id' => $r->id]);
        unset($payload['foto_1']);

        $this->actingAs($this->makeUser())->post('/skhpp', $payload)->assertSessionHasNoErrors()->assertRedirect();

        $skhpp = Skhpp::firstOrFail();
        $this->assertSame('skhpp_photos/a.jpg', $skhpp->foto_1);
        $r->refresh();
        $this->assertSame('selesai', $r->status);
        $this->assertSame($skhpp->id, (int) $r->skhpp_id);
    }

    public function test_store_uses_photo_from_locked_row_not_stale_read(): void
    {
        $r = $this->permintaanFoto(['foto_1' => 'skhpp_photos/lama.jpg']);
        // Pemohon mengirim foto baru tepat setelah store() membaca permintaan (sebelum dikunci).
        $sudah = false;
        DB::listen(function ($q) use ($r, &$sudah) {
            if (!$sudah && str_starts_with(strtolower(ltrim($q->sql)), 'select') && str_contains($q->sql, 'skhpp_photo_requests')) {
                $sudah = true;
                DB::table('skhpp_photo_requests')->where('id', $r->id)->update(['foto_1' => 'skhpp_photos/baru.jpg']);
            }
        });
        $payload = $this->payload(['photo_request_id' => $r->id]);
        unset($payload['foto_1']);

        $this->actingAs($this->makeUser())->post('/skhpp', $payload)->assertSessionHasNoErrors();

        $this->assertSame('skhpp_photos/baru.jpg', Skhpp::firstOrFail()->foto_1);
    }

    public function test_unused_request_photos_are_deleted_after_skhpp_saved(): void
    {
        Storage::disk('local')->put('skhpp_photos/pemohon1.jpg', 'x');
        Storage::disk('local')->put('skhpp_photos/pemohon2.jpg', 'x');
        // Permintaan pernikahan, tapi petugas mengganti foto_1 di form dan menyimpan sebagai non-pernikahan.
        $r = $this->permintaanFoto(['is_pernikahan' => true, 'foto_1' => 'skhpp_photos/pemohon1.jpg', 'foto_2' => 'skhpp_photos/pemohon2.jpg']);

        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload(['photo_request_id' => $r->id]))->assertSessionHasNoErrors();

        Storage::disk('local')->assertMissing('skhpp_photos/pemohon1.jpg');
        Storage::disk('local')->assertMissing('skhpp_photos/pemohon2.jpg');
        Storage::disk('local')->assertExists(Skhpp::firstOrFail()->foto_1);
    }

    public function test_photos_are_private_shown_to_staff_and_hidden_from_public_verification(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload())->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        $this->assertSame([], Storage::disk('public')->allFiles('skhpp_photos'));
        Storage::disk('local')->assertExists($skhpp->foto_1);

        $this->get("/skhpp/{$skhpp->id}/foto/1")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get("/skhpp/{$skhpp->id}/foto/2")->assertNotFound();
        $this->assertNotNull(\App\Support\SkhppPdf::bahan($skhpp)['foto1']); // naskah PDF & DOCX tetap berfoto

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get("/skhpp/{$skhpp->id}/foto/1")->assertRedirect();

        // Halaman verifikasi memeriksa kode berkas dinas lebih dulu.
        Schema::create('signature_requests', function (Blueprint $t) {
            $t->id(); $t->string('verification_code')->nullable();
        });
        $skhpp->update(['status' => 'approved', 'approved_at' => now()]);
        $this->get('/verify-skhpp/' . $skhpp->verification_code)->assertOk()
            ->assertInertia(fn ($p) => $p->where('skhpp.nama', 'Ketut Uji')->missing('skhpp.foto_1')->missing('skhpp.foto_2'));
    }

    public function test_old_public_photos_still_open_and_can_be_moved(): void
    {
        Storage::disk('public')->put('skhpp_photos/lama.jpg', 'isi-foto-lama');
        $user = $this->makeUser();
        $this->actingAs($user)->post('/skhpp', $this->payload())->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        $skhpp->update(['foto_1' => 'skhpp_photos/lama.jpg']);
        $this->get("/skhpp/{$skhpp->id}/foto/1")->assertOk(); // sebelum dipindah

        $this->artisan('skhpp:pindah-foto')->assertSuccessful();
        Storage::disk('public')->assertExists('skhpp_photos/lama.jpg'); // pratinjau tidak mengubah

        $this->artisan('skhpp:pindah-foto', ['--simpan' => true])->assertSuccessful();
        Storage::disk('public')->assertMissing('skhpp_photos/lama.jpg');
        $this->assertSame('isi-foto-lama', Storage::disk('local')->get('skhpp_photos/lama.jpg'));
        $this->get("/skhpp/{$skhpp->id}/foto/1")->assertOk();

        // Nama sama tetapi isi berbeda: tidak ada yang dihapus atau ditimpa.
        Storage::disk('public')->put('skhpp_photos/lama.jpg', 'isi-lain');
        $this->artisan('skhpp:pindah-foto', ['--simpan' => true])->assertFailed();
        Storage::disk('public')->assertExists('skhpp_photos/lama.jpg');
        $this->assertSame('isi-foto-lama', Storage::disk('local')->get('skhpp_photos/lama.jpg'));
    }

    public function test_request_reopens_when_skhpp_creation_fails(): void
    {
        $r = $this->permintaanFoto();
        Skhpp::creating(fn () => throw new \RuntimeException('gagal simpan'));
        $payload = $this->payload(['photo_request_id' => $r->id]);
        unset($payload['foto_1']);

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->makeUser())->post('/skhpp', $payload);
            $this->fail('Harusnya melempar exception.');
        } catch (\RuntimeException $e) {
            $this->assertSame('gagal simpan', $e->getMessage());
        }

        $this->assertSame('foto_diterima', $r->fresh()->status);
        $this->assertSame('skhpp_photos/a.jpg', $r->fresh()->foto_1);
    }

    public function test_create_with_closed_request_flags_it(): void
    {
        $r = $this->permintaanFoto(['status' => 'selesai']);
        $this->actingAs($this->makeUser())->get("/skhpp/create?permintaan={$r->id}")
            ->assertInertia(fn ($p) => $p->where('permintaanFoto', null)->where('permintaanTidakBerlaku', true));
        $this->get('/skhpp/create')->assertInertia(fn ($p) => $p->where('permintaanTidakBerlaku', false));
    }

    public function test_request_cannot_become_two_skhpps(): void
    {
        $r = $this->permintaanFoto();
        $payload = $this->payload(['photo_request_id' => $r->id]);
        unset($payload['foto_1']);
        $user = $this->makeUser();

        $this->actingAs($user)->post('/skhpp', $payload)->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/skhpp', $payload)->assertSessionHasErrors('photo_request_id');

        $this->assertSame(1, Skhpp::count());
    }

    public function test_store_without_photo_and_without_request_photo_still_fails(): void
    {
        $r = $this->permintaanFoto(['status' => 'menunggu_foto', 'foto_1' => null]);
        $payload = $this->payload(['photo_request_id' => $r->id]);
        unset($payload['foto_1']);

        $this->actingAs($this->makeUser())->post('/skhpp', $payload)->assertSessionHasErrors('foto_1');
        $this->assertSame(0, Skhpp::count());
    }

    public function test_wedding_request_photos_fill_both_slots(): void
    {
        $r = $this->permintaanFoto(['is_pernikahan' => true, 'foto_2' => 'skhpp_photos/b.jpg']);
        $payload = $this->payload(['photo_request_id' => $r->id, 'is_pernikahan' => true]);
        unset($payload['foto_1']);

        $this->actingAs($this->makeUser())->post('/skhpp', $payload)->assertSessionHasNoErrors();
        $this->assertSame('skhpp_photos/b.jpg', Skhpp::firstOrFail()->foto_2);
    }

    public function test_create_prefills_from_request(): void
    {
        $r = $this->permintaanFoto();
        $this->actingAs($this->makeUser())->get("/skhpp/create?permintaan={$r->id}")
            ->assertInertia(fn ($p) => $p->where('permintaanFoto.nama', 'Ketut Uji')->where('permintaanFoto.id', $r->id));

        $r->update(['status' => 'selesai']);
        $this->get("/skhpp/create?permintaan={$r->id}")->assertInertia(fn ($p) => $p->where('permintaanFoto', null));
    }

    public function test_manual_number_followers_and_letter_type_flow_through_approval(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload([
            'letter_sub_category_id' => 7,
            'nomor_manual' => '171a',
            'has_pengikut' => true,
            'satuan' => 'Denma Kodaeral V',
            'members' => [
                ['nama' => 'Ani', 'pangkat_nrp_nik' => '3515', 'jabatan' => 'Anggota'],
                ['nama' => 'Made', 'pangkat_nrp_nik' => '3516', 'jabatan' => 'Anggota'],
            ],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $roman = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][date('n') - 1];
        $nomor = 'R / 171a / SKHPP / ' . $roman . ' / ' . date('Y');
        $skhpp = Skhpp::with('members')->firstOrFail();
        $this->assertSame('NIP', $skhpp->jenis_identitas);
        $this->assertSame($nomor, $skhpp->nomor_skhpp);
        $this->assertCount(2, $skhpp->members);

        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/approve")->assertRedirect();

        $skhpp->refresh();
        $this->assertSame('approved', $skhpp->status);
        $this->assertSame($nomor, $skhpp->nomor_skhpp);
        $this->assertSame(171, (int) $skhpp->nomor_urut);
        $this->assertDatabaseHas('letter_logs', [
            'full_number' => $nomor, 'sequence' => '171a', 'category_id' => 1, 'sub_category_id' => 7,
        ]);
    }

    public function test_mitra_pks_stores_usaha_per_follower_and_shows_usaha_column_in_lampiran(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload([
            'kategori_personel' => 'perusahaan', 'jenis_identitas' => 'NIK', 'pangkat_korps_nrp' => '', 'nik' => '3515081205640009',
            'is_mitra_pks' => true, 'has_pengikut' => true, // tanpa Satuan: tidak wajib untuk SKHPP-P
            'kegiatan' => 'Mitra Perjanjian Kerja Sama (PKS) Sewa Lahan Primkopal Mako Kodaeral V',
            'members' => [
                ['nama' => 'Ani', 'pangkat_nrp_nik' => '3515', 'jabatan' => 'Pemilik', 'usaha' => 'Bengkel', 'lokasi_usaha' => 'Jl. Perak Barat 10'],
                ['nama' => 'Made', 'pangkat_nrp_nik' => '3516', 'jabatan' => 'Pemilik', 'usaha' => 'Laundry', 'lokasi_usaha' => 'Kantin Mako'],
            ],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $skhpp = Skhpp::with('members')->firstOrFail();
        $this->assertTrue($skhpp->is_mitra_pks);
        $this->assertTrue($skhpp->lampiranBerusaha());
        $this->assertSame(['Bengkel', 'Laundry'], $skhpp->members->pluck('usaha')->all());
        $this->assertSame(['Jl. Perak Barat 10', 'Kantin Mako'], $skhpp->members->pluck('lokasi_usaha')->all());
        $this->assertSame('DAFTAR NAMA YANG MELAKSANAKAN SC MITRA PERJANJIAN KERJA SAMA (PKS) SEWA LAHAN PRIMKOPAL MAKO KODAERAL V', $skhpp->judulLampiran());

        $html = view('pdf.skhpp', [
            'skhpp' => $skhpp, 'foto1_base64' => null, 'foto2_base64' => null, 'qr_base64' => null,
            'tanggal_lahir_indo' => '12 Mei 1973', 'tanggal_skhpp_indo' => '25 November 2026', 'bulan_tahun_indo' => 'November 2026',
            'komandan' => ['nama' => 'Hari Bagio Wijayanto, M.Tr.Opsla.', 'pangkat_nrp' => 'Kolonel Laut (E) NRP 16085/P'],
        ])->render();
        $this->assertStringContainsString('<th>USAHA</th>', $html);
        $this->assertStringContainsString('<th>LOKASI USAHA</th>', $html);
        $this->assertStringContainsString('Kantin Mako', $html);

        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($tmp, (new \App\Services\SkhppDocx())->build($skhpp, [
            'foto1' => null, 'foto2' => null, 'qr' => null,
            'tanggal_lahir_indo' => '12 Mei 1973', 'tanggal_skhpp_indo' => '25 November 2026', 'bulan_tahun_indo' => 'November 2026',
            'komandan' => ['nama' => 'Hari Bagio Wijayanto, M.Tr.Opsla.', 'pangkat_nrp' => 'Kolonel Laut (E) NRP 16085/P'],
        ]));
        $zip = new \ZipArchive();
        $zip->open($tmp);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($tmp);
        $this->assertStringContainsString('LOKASI USAHA', $xml);
        $this->assertStringContainsString('Jl. Perak Barat 10', $xml);
    }

    public function test_mitra_pks_is_ignored_for_dinas_format(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload([
            'is_mitra_pks' => true, 'has_pengikut' => true, 'satuan' => 'Denma Kodaeral V',
            'members' => [['nama' => 'Ani', 'pangkat_nrp_nik' => '1', 'jabatan' => 'Anggota', 'usaha' => 'Bengkel', 'lokasi_usaha' => 'Jl. Uji']],
        ]))->assertSessionHasNoErrors();

        $skhpp = Skhpp::with('members')->firstOrFail();
        $this->assertFalse($skhpp->is_mitra_pks);
        $this->assertNull($skhpp->members->first()->usaha);
        $this->assertNull($skhpp->members->first()->lokasi_usaha);
    }

    public function test_verification_page_shows_real_tte_time_not_midnight(): void
    {
        // Halaman verifikasi memeriksa kode TTD dokumen lebih dulu.
        Schema::create('signature_requests', function (Blueprint $t) {
            $t->id(); $t->string('verification_code')->nullable(); $t->timestamps();
        });
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload())->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        $this->travelTo(now()->setTime(14, 37));
        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/approve");

        $this->get('/verify-skhpp/' . $skhpp->fresh()->verification_code)->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $p) => $p->where('skhpp.waktu_tte', fn ($t) => str_ends_with($t, 'pukul 14.37 WIB')));
    }

    public function test_without_manual_number_the_next_automatic_number_is_used(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload())->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        // Nomor otomatis langsung dibooking saat diajukan (tercatat di Agenda Surat, belum ber-PDF).
        $this->assertStringStartsWith('R / 1 / SKHPP / ', $skhpp->nomor_skhpp);
        $this->assertDatabaseHas('letter_logs', ['full_number' => $skhpp->nomor_skhpp, 'is_archived' => false]);

        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/approve")->assertRedirect();

        $skhpp->refresh();
        $this->assertSame(1, (int) $skhpp->nomor_urut);
        $this->assertStringStartsWith('R / 1 / SKHPP / ', $skhpp->nomor_skhpp);
        $this->assertDatabaseHas('letter_logs', ['full_number' => $skhpp->nomor_skhpp, 'sub_category_id' => null]);
    }

    public function test_manual_signature_flow_books_number_then_publishes_on_upload(): void
    {
        $operator = $this->makeUser();
        $this->actingAs($operator)->post('/skhpp', $this->payload(['nomor_manual' => '55b']))->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();

        // Orang lain (bukan pengaju/Admin) tidak boleh mengajukan TTD manual.
        $this->actingAs($this->makeUser())->post("/skhpp/{$skhpp->id}/ttd-manual")->assertForbidden();
        // Belum diajukan manual → unggah ditolak.
        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/ttd-manual/unggah", [
            'berkas_ttd' => UploadedFile::fake()->create('ttd.pdf', 50, 'application/pdf'), 'tanggal_ttd' => now()->toDateString(),
        ])->assertStatus(422);

        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/ttd-manual")->assertRedirect();
        $skhpp->refresh();
        $this->assertSame('manual', $skhpp->ttd_mode);
        $this->assertSame('pending', $skhpp->status);
        $nomor = $skhpp->nomor_skhpp;
        $this->assertStringStartsWith('R / 55b / SKHPP / ', $nomor);
        // Sudah masuk Agenda Surat, menunggu PDF.
        $this->assertDatabaseHas('letter_logs', ['full_number' => $nomor, 'sequence' => '55b', 'is_archived' => false]);
        $this->assertDatabaseCount('letters', 0);

        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/ttd-manual/unggah", [
            'berkas_ttd' => UploadedFile::fake()->create('ttd.pdf', 50, 'application/pdf'),
            'tanggal_ttd' => now()->subDay()->toDateString(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $skhpp->refresh();
        $this->assertSame('approved', $skhpp->status);
        $this->assertSame($nomor, $skhpp->nomor_skhpp);
        $this->assertSame(now()->subDay()->toDateString(), $skhpp->tanggal_skhpp->toDateString());
        $this->assertNull($skhpp->approved_by);
        $this->assertSame($operator->id, (int) $skhpp->signed_uploaded_by);
        Storage::disk('local')->assertExists($skhpp->signed_file);
        // Agenda Surat ikut terisi: entri yang sama kini ber-PDF dan arsipnya tersimpan.
        $this->assertDatabaseCount('letter_logs', 1);
        $this->assertDatabaseHas('letter_logs', ['full_number' => $nomor, 'sequence' => '55b', 'is_archived' => true]);
        $arsip = DB::table('letters')->where('letter_number', $nomor)->first();
        $this->assertNotNull($arsip);
        Storage::disk('local')->assertExists($arsip->file_path);
        $this->assertArrayNotHasKey('signed_file', $skhpp->toArray());
        $this->assertTrue($skhpp->toArray()['has_signed_file']);

        $this->actingAs($operator)->get("/skhpp/{$skhpp->id}/ttd-manual/berkas")->assertOk();
    }

    public function test_choosing_manual_signature_in_the_form_books_the_number_on_save(): void
    {
        $operator = $this->makeUser();
        $this->actingAs($operator)->post('/skhpp', $this->payload(['ttd_mode' => 'manual']))->assertSessionHasNoErrors()->assertRedirect();

        $skhpp = Skhpp::firstOrFail();
        $this->assertSame('manual', $skhpp->ttd_mode);
        $this->assertSame('pending', $skhpp->status);
        $this->assertStringStartsWith('R / 1 / SKHPP / ', $skhpp->nomor_skhpp);

        // Revisi dengan pilihan TTE mengembalikannya ke jalur TTE; tanpa pilihan tidak mengubah apa pun.
        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/update", $this->payload())->assertSessionHasNoErrors();
        $this->assertSame('manual', $skhpp->fresh()->ttd_mode);
        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/update", $this->payload(['ttd_mode' => 'tte']))->assertSessionHasNoErrors();
        $this->assertNull($skhpp->fresh()->ttd_mode);
    }

    public function test_choosing_tte_in_the_form_keeps_the_normal_flow(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload(['ttd_mode' => 'tte']))->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        $this->assertNull($skhpp->ttd_mode);
        $this->assertStringStartsWith('R / 1 / SKHPP / ', $skhpp->nomor_skhpp);
    }

    public function test_pending_tte_is_in_the_agenda_and_is_archived_automatically_when_signed(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload(['nomor_manual' => '40']))->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        $this->assertDatabaseCount('letter_logs', 1);
        $this->assertDatabaseHas('letter_logs', ['full_number' => $skhpp->nomor_skhpp, 'sequence' => '40', 'is_archived' => false]);

        // Komandan mengganti nomor saat TTE: entri yang sama diperbarui, lalu langsung ber-PDF.
        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/approve", ['custom_nomor_urut' => 41])->assertRedirect();

        $skhpp->refresh();
        $this->assertStringStartsWith('R / 41 / SKHPP / ', $skhpp->nomor_skhpp);
        $this->assertDatabaseCount('letter_logs', 1);
        $this->assertDatabaseHas('letter_logs', ['full_number' => $skhpp->nomor_skhpp, 'is_archived' => true]);
        $arsip = DB::table('letters')->where('letter_number', $skhpp->nomor_skhpp)->first();
        $this->assertNotNull($arsip);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($arsip->file_path));
    }

    public function test_missing_skhpp_archive_file_is_rebuilt_when_opened(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload())->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/approve")->assertRedirect();
        $arsip = DB::table('letters')->first();
        Storage::disk('local')->delete($arsip->file_path); // mis. dulu gagal ditulis karena izin folder

        $res = $this->actingAs($this->makeUser(['role' => 'admin']))->get("/letters/{$arsip->id}/file")->assertOk();
        $this->assertStringStartsWith('%PDF', $res->getContent());
        Storage::disk('local')->assertExists($arsip->file_path);

        // Arsip non-SKHPP tanpa berkas: pesan jelas, bukan halaman 404 bawaan.
        $lain = DB::table('letters')->insertGetId(['type' => 'keluar', 'letter_number' => 'B/1/X/2026', 'subject' => 'Uji', 'file_path' => 'archives/hilang.pdf', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->makeUser(['role' => 'admin']))->get("/letters/{$lain}/file")
            ->assertNotFound()->assertSee('Berkas PDF tidak ditemukan');
    }

    public function test_sync_command_books_waiting_and_archives_signed_legacy_skhpp(): void
    {
        $operator = $this->makeUser();
        $this->actingAs($operator)->post('/skhpp', $this->payload(['nama' => 'Lama Menunggu']))->assertSessionHasNoErrors();
        $this->actingAs($operator)->post('/skhpp', $this->payload(['nama' => 'Lama Terbit']))->assertSessionHasNoErrors();
        // Keadaan data lama: belum ada di Agenda Surat; yang menunggu belum bernomor, yang terbit bernomor.
        DB::table('letter_logs')->delete();
        Skhpp::where('nama', 'Lama Menunggu')->update(['nomor_skhpp' => null, 'nomor_urut' => null]);
        Skhpp::where('nama', 'Lama Terbit')->update(['status' => 'approved', 'nomor_skhpp' => 'R / 250 / SKHPP / VIII / 2026', 'nomor_urut' => 250, 'tanggal_skhpp' => '2026-08-20']);

        $this->artisan('skhpp:sinkron-agenda')->assertSuccessful();
        $this->assertDatabaseCount('letter_logs', 0); // pratinjau tidak mengubah apa pun

        $this->artisan('skhpp:sinkron-agenda --simpan')->assertSuccessful();
        $menunggu = Skhpp::where('nama', 'Lama Menunggu')->first();
        $this->assertNotNull($menunggu->nomor_skhpp);
        $this->assertDatabaseHas('letter_logs', ['full_number' => $menunggu->nomor_skhpp, 'is_archived' => false]);
        $this->assertDatabaseHas('letter_logs', ['full_number' => 'R / 250 / SKHPP / VIII / 2026', 'is_archived' => true]);
        $this->assertDatabaseCount('letters', 1);

        $this->artisan('skhpp:sinkron-agenda --simpan')->assertSuccessful();
        $this->assertDatabaseCount('letter_logs', 2); // aman dijalankan ulang
        $this->assertDatabaseCount('letters', 1);
    }

    public function test_backfill_adds_waiting_manual_skhpp_to_the_agenda_once(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload(['ttd_mode' => 'manual']))->assertSessionHasNoErrors();
        $nomor = Skhpp::firstOrFail()->nomor_skhpp;
        DB::table('letter_logs')->delete(); // keadaan sebelum sinkronisasi ada

        $migrasi = require database_path('migrations/2026_11_16_180000_backfill_manual_skhpp_into_letter_logs.php');
        $migrasi->up();
        $migrasi->up();

        $this->assertDatabaseCount('letter_logs', 1);
        $this->assertDatabaseHas('letter_logs', ['full_number' => $nomor, 'category_id' => 1, 'is_archived' => false]);
    }

    public function test_revising_manual_skhpp_number_updates_the_same_agenda_entry(): void
    {
        $operator = $this->makeUser();
        $this->actingAs($operator)->post('/skhpp', $this->payload(['ttd_mode' => 'manual', 'nomor_manual' => '70']))->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        $this->assertDatabaseHas('letter_logs', ['full_number' => $skhpp->nomor_skhpp, 'sequence' => '70']);

        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/update", $this->payload(['ttd_mode' => 'manual', 'nomor_manual' => '71']))->assertSessionHasNoErrors();

        $skhpp->refresh();
        $this->assertStringStartsWith('R / 71 / SKHPP / ', $skhpp->nomor_skhpp);
        $this->assertDatabaseCount('letter_logs', 1);
        $this->assertDatabaseHas('letter_logs', ['full_number' => $skhpp->nomor_skhpp, 'sequence' => '71', 'is_archived' => false]);
    }

    public function test_handwritten_number_is_left_blank_and_skips_the_agenda_on_tte(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload(['nomor_tulis_tangan' => true, 'nomor_manual' => '99']))->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        $this->assertTrue($skhpp->nomor_tulis_tangan);
        $this->assertNull($skhpp->nomor_skhpp);
        $this->assertNull($skhpp->nomor_manual);

        $this->actingAs($this->makeUser(['role' => 'komandan']))->post("/skhpp/{$skhpp->id}/approve", ['custom_nomor_urut' => 5])->assertRedirect();

        $skhpp->refresh();
        $this->assertSame('approved', $skhpp->status);
        $this->assertNull($skhpp->nomor_skhpp);
        $this->assertNull($skhpp->nomor_urut);
        $this->assertSame((int) date('Y'), (int) $skhpp->tahun);
        $this->assertDatabaseCount('letter_logs', 0);
    }

    public function test_handwritten_number_with_manual_signature_releases_booked_number(): void
    {
        $operator = $this->makeUser();
        $this->actingAs($operator)->post('/skhpp', $this->payload(['ttd_mode' => 'manual', 'nomor_manual' => '70']))->assertSessionHasNoErrors();
        $skhpp = Skhpp::firstOrFail();
        $this->assertDatabaseCount('letter_logs', 1);

        // Diubah menjadi nomor tulis tangan: nomor yang sempat dibooking dilepas dari Agenda Surat.
        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/update", $this->payload(['ttd_mode' => 'manual', 'nomor_tulis_tangan' => true]))->assertSessionHasNoErrors();
        $skhpp->refresh();
        $this->assertNull($skhpp->nomor_skhpp);
        $this->assertSame('manual', $skhpp->ttd_mode);
        $this->assertDatabaseCount('letter_logs', 0);

        // Unggah tanpa nomor yang ditulis tangan ditolak.
        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/ttd-manual/unggah", [
            'berkas_ttd' => UploadedFile::fake()->create('ttd.pdf', 50, 'application/pdf'), 'tanggal_ttd' => now()->toDateString(),
        ])->assertSessionHasErrors('nomor_urut_tulis');
        $this->assertSame('pending', $skhpp->fresh()->status);

        // Nomor & tanggal yang ditulis tangan diisikan saat unggah → tercatat di Agenda Surat dan terarsip.
        $tanggal = now()->subDay()->toDateString();
        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/ttd-manual/unggah", [
            'berkas_ttd' => UploadedFile::fake()->create('ttd.pdf', 50, 'application/pdf'), 'tanggal_ttd' => $tanggal, 'nomor_urut_tulis' => '88a',
        ])->assertSessionHasNoErrors();
        $skhpp->refresh();
        $nomor = "R / 88a / SKHPP / {$skhpp->bulan_romawi} / {$skhpp->tahun}";
        $this->assertSame('approved', $skhpp->status);
        $this->assertSame($nomor, $skhpp->nomor_skhpp);
        $this->assertSame(88, (int) $skhpp->nomor_urut);
        $this->assertDatabaseHas('letter_logs', ['full_number' => $nomor, 'sequence' => '88a', 'is_archived' => true]);
        $this->assertSame($tanggal, \App\Models\LetterLog::firstOrFail()->date->toDateString());
        $this->assertDatabaseHas('letters', ['letter_number' => $nomor, 'type' => 'keluar']);

        // Revisi lama tanpa field nomor_tulis_tangan tidak mematikan pilihan ini.
        $this->assertTrue($skhpp->nomor_tulis_tangan);
    }

    public function test_handwritten_number_already_used_is_rejected_on_upload(): void
    {
        $operator = $this->makeUser();
        $this->actingAs($operator)->post('/skhpp', $this->payload(['ttd_mode' => 'manual', 'nomor_manual' => '50']))->assertSessionHasNoErrors();
        $this->actingAs($operator)->post('/skhpp', $this->payload(['ttd_mode' => 'manual', 'nomor_tulis_tangan' => true]))->assertSessionHasNoErrors();
        $skhpp = Skhpp::where('nomor_tulis_tangan', true)->firstOrFail();

        $this->actingAs($operator)->post("/skhpp/{$skhpp->id}/ttd-manual/unggah", [
            'berkas_ttd' => UploadedFile::fake()->create('ttd.pdf', 50, 'application/pdf'), 'tanggal_ttd' => now()->toDateString(), 'nomor_urut_tulis' => '50',
        ])->assertSessionHasErrors('nomor_urut_tulis');
        $skhpp->refresh();
        $this->assertSame('pending', $skhpp->status);
        $this->assertNull($skhpp->nomor_skhpp);
    }

    public function test_unit_and_short_purpose_build_the_attachment_title(): void
    {
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload([
            'satuan' => 'Pomal Kodaeral V',
            'kegiatan' => 'Seleksi Diktukpa LVI/56 TA. 2026',
            'peruntukan' => 'dalam rangka melengkapi administrasi seleksi Diktukpa LVI/56 TA. 2026',
            'has_pengikut' => true,
            'members' => [['nama' => 'Ani', 'pangkat_nrp_nik' => 'Serda NRP 1', 'jabatan' => 'Anggota']],
        ]))->assertSessionHasNoErrors();

        $skhpp = Skhpp::firstOrFail();
        $this->assertSame('DAFTAR NAMA PERSONEL POMAL KODAERAL V YANG MELAKSANAKAN SC SELEKSI DIKTUKPA LVI/56 TA. 2026', $skhpp->judulLampiran());

        // Satuan wajib bila ada pengikut.
        $this->actingAs($this->makeUser())->post('/skhpp', $this->payload([
            'has_pengikut' => true, 'members' => [['nama' => 'Ani', 'pangkat_nrp_nik' => '1', 'jabatan' => 'A']],
        ]))->assertSessionHasErrors('satuan');
    }

    public function test_legacy_rows_derive_attachment_title_from_purpose(): void
    {
        $lama = new Skhpp(['satuan' => 'Denma Kodaeral V', 'peruntukan' => 'dalam rangka melengkapi administrasi seleksi Dikmaba TA. 2026.']);
        $this->assertSame('DAFTAR NAMA PERSONEL DENMA KODAERAL V YANG MELAKSANAKAN SC SELEKSI DIKMABA TA. 2026', $lama->judulLampiran());
        $this->assertSame('DAFTAR NAMA-NAMA ANGGOTA PENGIKUT', (new Skhpp(['peruntukan' => 'uji']))->judulLampiran());
        // SKHPP-P lama (tanpa kolom kegiatan) juga tanpa "PERSONEL <satuan>".
        $this->assertSame('DAFTAR NAMA YANG MELAKSANAKAN SC SEWA LAHAN', (new Skhpp([
            'kategori_personel' => 'perusahaan', 'satuan' => 'Primkopal', 'peruntukan' => 'dalam rangka melengkapi administrasi Sewa Lahan.',
        ]))->judulLampiran());
    }
}
