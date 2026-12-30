<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\ChatPemohon;
use App\Models\ScSubmission;
use App\Models\Skhpp;
use App\Models\SkhppPhotoRequest;
use App\Support\IdentitasPemohon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** API pemohon untuk ADMINTEL: satu kunci API tidak boleh membuka data siapa pun tanpa nomor + tanggal lahir yang cocok. */
class PemohonApiTest extends TestCase
{
    use SecuritySchema;

    private string $kunci;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        foreach ([
            '2026_08_05_130000_create_skhpps_and_skhpp_members_tables', '2026_11_16_100000_add_form_fields_to_skhpps_table',
            '2026_11_16_170000_add_manual_signature_to_skhpps_table', '2026_11_18_120000_add_lampiran_title_fields_to_skhpps_table',
            '2026_11_25_100000_add_mitra_pks_to_skhpps_table', '2026_12_03_100000_create_skhpp_photo_requests_table',
            '2026_12_04_100000_add_token_hash_lama_to_skhpp_photo_requests_table', '2026_12_04_110000_make_letter_details_nullable_on_skhpp_photo_requests_table',
            '2026_08_07_120000_create_app_notifications_table', '2026_12_10_100000_create_api_integration_tables',
            '2026_12_14_100000_add_is_reclassified_to_api_tombstones_table', '2026_12_15_100000_add_pemohon_identity_columns',
            '2026_12_15_140000_create_chat_pemohon_tables',
            '2026_12_30_140000_widen_skhpp_and_sp_jaga_columns',
        ] as $m) {
            (require database_path("migrations/{$m}.php"))->up();
        }
        ScSubmission::ensureSchema();
        \Illuminate\Support\Facades\Schema::create('categories', function ($t) {
            $t->id(); $t->string('name'); $t->string('code'); $t->timestamps();
        });
        \Illuminate\Support\Facades\Schema::create('sub_categories', function ($t) {
            $t->id(); $t->foreignId('category_id'); $t->string('name'); $t->timestamps();
        });
        // Laravel menyimpan daftar kolom model per proses; tes lain memakai tabel SC yang kolomnya lebih sedikit.
        (new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'))->setValue(null, []);
        $this->kunci = $this->klien(['pemohon.access']);
    }

    private function klien(array $scopes): string
    {
        $c = new ApiClient(['name' => 'ADMINTEL', 'scopes' => $scopes, 'pc_ids' => [], 'is_active' => true]);
        $k = $c->issueKey();
        $c->save();
        return $k;
    }

    private function api(?string $akses = null, array $header = [], ?string $kunci = null): static
    {
        return $this->flushHeaders()->withHeaders(array_filter([
            'Authorization' => 'Bearer ' . ($kunci ?? $this->kunci), 'X-Pemohon-Akses' => $akses, 'X-Pemohon-Ip' => '203.0.113.7',
        ] + $header));
    }

    private function masuk(string $nomor, string $lahir, string $ip = '203.0.113.7'): TestResponse
    {
        return $this->api(null, [])->withHeaders(['X-Pemohon-Ip' => $ip])->postJson('/api/v1/pemohon/masuk', ['nomor' => $nomor, 'tanggal_lahir' => $lahir]);
    }

    private function token(string $nomor = '22608', string $lahir = '1990-05-17'): string
    {
        return $this->masuk($nomor, $lahir)->assertOk()->json('data.token');
    }

    private function skhpp(array $over = []): Skhpp
    {
        return Skhpp::create(array_merge([
            'kategori_personel' => 'militer', 'is_pernikahan' => false, 'surat_pengantar' => 'Surat RAHASIA', 'nama' => 'Budi Uji',
            'pangkat_korps_nrp' => 'Kapten Laut (K/W) NRP 22608/P', 'jenis_identitas' => 'NRP', 'jabatan_pekerjaan' => 'Paur', 'tempat_lahir' => 'Surabaya',
            'tanggal_lahir' => '1990-05-17', 'jenis_kelamin' => 'Laki-laki', 'agama' => 'Hindu', 'alamat' => 'Jl. Uji 1', 'peruntukan' => 'Seleksi',
            'foto_1' => 'skhpp_photos/x.jpg', 'status' => 'pending', 'verification_code' => 'SKHPP-' . uniqid(), 'submitted_by' => $this->makeUser()->id,
            'submitted_at' => now(),
        ], $over));
    }

    private function sc(array $over = []): ScSubmission
    {
        return ScSubmission::create(array_merge([
            'tracking_code' => 'SC-' . uniqid(), 'nama' => 'Budi Uji', 'identifier_type' => 'nrp', 'identifier_number' => '22608/P', 'phone' => '0812-RAHASIA',
            'current_stage' => 6, 'status' => 'proses', 'tanggal_lahir' => '1990-05-17',
        ], $over));
    }

    private function foto(array $over = []): SkhppPhotoRequest
    {
        $r = SkhppPhotoRequest::create(array_merge([
            'nama' => 'Budi Uji', 'jenis_identitas' => 'NRP', 'nomor_identitas' => '22608/P', 'tanggal_lahir' => '1990-05-17',
            'pengantar_dari' => 'RAHASIA', 'is_pernikahan' => false, 'created_by' => 1, 'status' => 'menunggu_foto',
        ], $over));
        $r->issueLink();
        return $r->fresh();
    }

    private function gambar(): UploadedFile
    {
        return UploadedFile::fake()->image('foto.jpg', 30, 40);
    }

    // ---------------------------------------------------------------- identitas

    public function test_number_formats_match_and_hash_is_keyed(): void
    {
        $h = IdentitasPemohon::hash('22608/P', 'NRP');
        $this->assertContains($h, IdentitasPemohon::kandidat('22608'));
        $this->assertContains($h, IdentitasPemohon::kandidat(' 22608/p '));
        $this->assertContains(IdentitasPemohon::hash('197305121998031002', 'NIP'), IdentitasPemohon::kandidat('19730512 199803 1 002'));
        $this->assertContains(IdentitasPemohon::hash('A11.2020.12345', 'NIM'), IdentitasPemohon::kandidat('a11 2020 12345'));
        $this->assertNotSame(hash('sha256', '22608'), $h);
        $this->assertNull(IdentitasPemohon::hash('NRP-12', 'nrp'));
        $this->assertSame([], IdentitasPemohon::kandidat('12'));
    }

    public function test_photo_request_identity_is_encrypted_at_rest(): void
    {
        $r = $this->foto();
        $mentah = (array) DB::table('skhpp_photo_requests')->find($r->id);
        $this->assertStringNotContainsString('22608', json_encode($mentah));
        $this->assertStringNotContainsString('1990-05-17', json_encode($mentah));
        $this->assertSame('22608/P', $r->nomor_identitas);
    }

    public function test_backfill_fills_old_rows(): void
    {
        $s = $this->skhpp();
        DB::table('skhpps')->update(['identitas_hash' => null]);
        $this->artisan('pemohon:isi-identitas')->assertSuccessful();
        $this->assertNull($s->fresh()->identitas_hash);
        $this->artisan('pemohon:isi-identitas --simpan')->assertSuccessful();
        $this->token();
    }

    // ---------------------------------------------------------------- masuk

    public function test_login_needs_matching_number_and_birth_date(): void
    {
        $this->skhpp();
        $this->masuk('22608/P', '1990-05-17')->assertOk();
        $a = $this->masuk('22608', '1990-05-18')->assertNotFound();
        $b = $this->masuk('99999', '1990-05-17')->assertNotFound();
        $this->assertSame($a->json(), $b->json()); // tidak membocorkan nomor mana yang terdaftar
        $a->assertJsonPath('code', 'belum_terinput');
    }

    public function test_login_works_with_only_photo_request_or_only_sc(): void
    {
        $this->foto(['nomor_identitas' => '33333']);
        $this->token('33333');
        $this->sc(['identifier_number' => '44444']);
        $this->token('44444');
    }

    public function test_sc_without_birth_date_uses_linked_skhpp(): void
    {
        $s = $this->skhpp();
        $this->sc(['tanggal_lahir' => null, 'skhpp_id' => $s->id]);
        $this->sc(['tanggal_lahir' => null, 'nama' => 'Tanpa Lahir']);
        $this->assertCount(1, $this->api($this->token())->getJson('/api/v1/pemohon/sc')->assertOk()->json('data.pengajuan'));
    }

    public function test_number_is_locked_after_five_wrong_dates_across_formats_and_ips(): void
    {
        $this->skhpp();
        foreach (['22608', '22608/P', '22608-X', '22608', '22608'] as $i => $n) {
            $this->masuk($n, '1990-01-0' . ($i + 1), "198.51.100.{$i}")->assertNotFound();
        }
        $this->masuk('22608', '1990-05-17', '198.51.100.99')->assertStatus(429)->assertJsonPath('code', 'terkunci');
        $this->actingAs($this->makeUser())->postJson('/skhpp/pemohon/buka-kunci', ['nomor' => '22608/P'])->assertOk();
        $this->masuk('22608', '1990-05-17', '198.51.100.99')->assertOk();
    }

    public function test_successful_logins_do_not_count_as_attempts(): void
    {
        $this->skhpp();
        for ($i = 0; $i < 25; $i++) {
            $this->masuk('22608', '1990-05-17')->assertOk();
        }
    }

    public function test_daily_limit_survives_the_fifteen_minute_window(): void
    {
        $this->skhpp();
        foreach ([1, 2] as $putaran) {
            for ($i = 1; $i <= 5; $i++) {
                $this->masuk('22608', "1991-0{$putaran}-0{$i}", "198.51.100.{$putaran}{$i}")->assertNotFound();
            }
            $this->travel(16)->minutes();
        }
        $this->masuk('22608', '1990-05-17')->assertStatus(429);
    }

    public function test_ip_is_locked_after_twenty_wrong_numbers(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->masuk((string) (50000 + $i), '1990-05-17')->assertNotFound();
        }
        $this->skhpp();
        $this->masuk('22608', '1990-05-17')->assertStatus(429);
        $this->masuk('22608', '1990-05-17', '198.51.100.1')->assertOk();
    }

    // ---------------------------------------------------------------- batas kunci API & token

    public function test_admintel_key_cannot_use_bulk_endpoints(): void
    {
        $this->skhpp();
        foreach (['/skhpp', '/sc-submissions', '/letters', '/skhpp/1', '/storage/pcs'] as $u) {
            $this->api()->getJson('/api/v1' . $u)->assertForbidden();
        }
        $this->api(null, [], $this->klien(['skhpp.read', 'sc.read']))->postJson('/api/v1/pemohon/masuk', ['nomor' => '22608', 'tanggal_lahir' => '1990-05-17'])->assertForbidden();
        foreach (['ringkasan', 'sc', 'foto', 'skhpp'] as $u) {
            $this->api()->getJson("/api/v1/pemohon/{$u}")->assertUnauthorized()->assertJsonPath('code', 'akses_berakhir');
        }
    }

    public function test_token_expires_revokes_and_is_bound_to_its_client(): void
    {
        $this->skhpp();
        $t = $this->token();
        $this->api($t, [], $this->klien(['pemohon.access']))->getJson('/api/v1/pemohon/skhpp')->assertUnauthorized();
        $this->travel(10)->minutes();
        $this->api($t)->getJson('/api/v1/pemohon/skhpp')->assertOk();
        $this->travel(10)->minutes();
        $this->api($t)->getJson('/api/v1/pemohon/skhpp')->assertOk(); // diperpanjang saat dipakai
        $this->api($t)->postJson('/api/v1/pemohon/keluar')->assertOk();
        $this->api($t)->getJson('/api/v1/pemohon/skhpp')->assertUnauthorized();

        $t = $this->token();
        $this->travel(16)->minutes();
        $this->api($t)->getJson('/api/v1/pemohon/skhpp')->assertUnauthorized();
    }

    public function test_token_dies_two_hours_after_login_even_when_active(): void
    {
        $this->skhpp();
        $t = $this->token();
        for ($menit = 10; $menit < 120; $menit += 10) {
            $this->travel(10)->minutes();
            $this->api($t)->getJson('/api/v1/pemohon/ringkasan')->assertOk();
        }
        $this->travel(10)->minutes();
        $this->api($t)->getJson('/api/v1/pemohon/ringkasan')->assertUnauthorized();
    }

    public function test_other_peoples_data_is_404_and_never_listed(): void
    {
        $this->skhpp();
        $lain = $this->skhpp(['nama' => 'Orang Lain', 'pangkat_korps_nrp' => 'Serka NRP 77777']);
        $scLain = $this->sc(['identifier_number' => '77777', 'nama' => 'Orang Lain']);
        $t = $this->token();
        foreach (['ringkasan', 'sc', 'foto', 'skhpp'] as $u) {
            $this->assertStringNotContainsString('Orang Lain', $this->api($t)->getJson("/api/v1/pemohon/{$u}")->assertOk()->getContent());
        }
        $this->api($t)->getJson("/api/v1/pemohon/sc/{$scLain->id}/pratinjau")->assertNotFound();
        $this->api($t)->postJson("/api/v1/pemohon/skhpp/{$lain->id}/tinjauan", ['versi' => $lain->fresh()->versiTinjauan(), 'hasil' => 'benar'])->assertNotFound();
        $this->assertNull($lain->fresh()->tinjauan_status);
    }

    public function test_responses_hide_internal_fields(): void
    {
        $this->skhpp();
        $this->sc();
        $this->foto();
        $t = $this->token();
        $isi = '';
        foreach (['ringkasan', 'sc', 'foto', 'skhpp'] as $u) {
            $isi .= $this->api($t)->getJson("/api/v1/pemohon/{$u}")->assertOk()->getContent();
        }
        foreach (['RAHASIA', 'skhpp_photos', 'identitas_hash', '22608', 'verification_code'] as $x) {
            $this->assertStringNotContainsString($x, $isi);
        }
    }

    // ---------------------------------------------------------------- foto

    public function test_photo_upload_and_retry_after_lost_response(): void
    {
        $r = $this->foto();
        $izin = $this->api($this->token())->getJson('/api/v1/pemohon/foto')->assertOk()->json('data.0.izin');
        $kirim = fn () => $this->api(null, ['X-Pemohon-Izin' => $izin])->post("/api/v1/pemohon/foto/{$r->id}", ['foto_1' => $this->gambar()]);

        $kirim()->assertOk();
        $path = $r->fresh()->foto_1;
        Storage::disk('local')->assertExists($path);
        $this->assertSame('pemohon', $r->fresh()->uploaded_via);
        $kirim()->assertOk(); // jawaban pertama hilang di jaringan
        $this->assertSame($path, $r->fresh()->foto_1);
    }

    public function test_photo_permission_is_per_request_and_dies_with_new_link(): void
    {
        $r = $this->foto();
        $lain = $this->foto(['nomor_identitas' => '88888']);
        $izin = $this->api($this->token())->getJson('/api/v1/pemohon/foto')->json('data.0.izin');
        $h = ['X-Pemohon-Izin' => $izin];
        $this->api(null, $h)->post("/api/v1/pemohon/foto/{$lain->id}", ['foto_1' => $this->gambar()])->assertStatus(410);
        $this->api()->post("/api/v1/pemohon/foto/{$r->id}", ['foto_1' => $this->gambar()])->assertStatus(410);
        $this->api(null, $h)->post("/api/v1/pemohon/foto/{$r->id}", ['foto_1' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertStatus(422);
        $r->issueLink();
        $this->api(null, $h)->post("/api/v1/pemohon/foto/{$r->id}", ['foto_1' => $this->gambar()])->assertStatus(410);
        $this->assertNull($r->fresh()->foto_1);
    }

    public function test_photo_permission_expires_after_a_day(): void
    {
        $r = $this->foto();
        $izin = $this->api($this->token())->getJson('/api/v1/pemohon/foto')->json('data.0.izin');
        $this->travel(25)->hours();
        $this->api(null, ['X-Pemohon-Izin' => $izin])->post("/api/v1/pemohon/foto/{$r->id}", ['foto_1' => $this->gambar()])->assertStatus(410);
    }

    public function test_qr_access_opens_only_its_photo_request(): void
    {
        $this->skhpp();
        $this->sc();
        $r = $this->foto();
        $this->foto(['nama' => 'Permintaan Lain']);
        $t = $this->api()->postJson('/api/v1/pemohon/qr', ['token' => $r->token])->assertOk()->json('data.token');

        $this->assertSame([$r->id], array_column($this->api($t)->getJson('/api/v1/pemohon/foto')->assertOk()->json('data'), 'id'));
        $this->api($t)->getJson('/api/v1/pemohon/skhpp')->assertForbidden()->assertJsonPath('code', 'akses_terbatas');
        $this->api($t)->getJson('/api/v1/pemohon/sc')->assertForbidden();
        $this->api($t)->getJson('/api/v1/pemohon/ringkasan')->assertOk()->assertJsonPath('data.sc', null);

        $lama = $r->token;
        $r->issueLink();
        $this->api()->postJson('/api/v1/pemohon/qr', ['token' => $lama])->assertStatus(410)->assertJsonPath('code', 'link_tidak_berlaku');
    }

    public function test_photo_uploaded_by_officer_is_reported_as_such(): void
    {
        $r = $this->foto();
        $qr = $r->token;
        $sesiQr = $this->api()->postJson('/api/v1/pemohon/qr', ['token' => $qr])->assertOk()->json('data.token');
        $t = $this->token();
        $cek = function (string $oleh) use (&$t) {
            $this->api($t)->getJson('/api/v1/pemohon/ringkasan')->assertOk()->assertJsonPath('data.foto', ['menunggu' => 0, 'diterima' => 1, 'oleh' => $oleh]);
            $this->api($t)->getJson('/api/v1/pemohon/foto')->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.status', 'foto_diterima')->assertJsonPath('data.0.oleh', $oleh)->assertJsonPath('data.0.izin', null);
        };
        $this->api($t)->getJson('/api/v1/pemohon/foto')->assertJsonPath('data.0.oleh', null);

        $r->forceFill(['foto_1' => 'skhpp_photos/a.jpg', 'uploaded_via' => 'petugas', 'status' => 'foto_diterima'])->save();
        $r->consumeLink();
        $cek('petugas');
        $this->api()->postJson('/api/v1/pemohon/qr', ['token' => $qr])->assertStatus(410)->assertJsonPath('code', 'sudah_terkirim')->assertJsonPath('oleh', 'petugas');

        // Setelah SKHPP dibuat, foto tetap terlihat sudah ada; halaman QR yang masih terbuka juga.
        $s = $this->skhpp(['foto_1' => 'skhpp_photos/a.jpg']);
        $r->forceFill(['status' => 'selesai', 'skhpp_id' => $s->id])->save();
        $cek('petugas');
        $this->api($sesiQr)->getJson('/api/v1/pemohon/foto')->assertJsonPath('data.0.status', 'foto_diterima')->assertJsonPath('data.0.oleh', 'petugas');

        $r->forceFill(['uploaded_via' => 'pemohon'])->save();
        $cek('pemohon');
        $s->update(['foto_1' => 'skhpp_photos/ganti.jpg']); // diganti petugas
        $cek('petugas');
    }

    public function test_skhpp_made_without_photo_request_counts_as_officer_upload(): void
    {
        $this->skhpp();
        $t = $this->token();
        $this->api($t)->getJson('/api/v1/pemohon/ringkasan')->assertJsonPath('data.foto.oleh', 'petugas');
        $this->api($t)->getJson('/api/v1/pemohon/foto')->assertJsonPath('data.0.id', null)->assertJsonPath('data.0.oleh', 'petugas');
    }

    // ---------------------------------------------------------------- review

    public function test_review_ok_then_reset_when_staff_edits(): void
    {
        $s = $this->skhpp();
        $t = $this->token();
        $d = $this->api($t)->getJson('/api/v1/pemohon/skhpp')->assertOk()->json('data.0');
        $this->assertTrue($d['bisa_ditinjau']);
        $this->assertSame('NRP **608P', collect($d['baris'])->firstWhere('kunci', 'nomor')['isi']);

        $this->api($t)->postJson("/api/v1/pemohon/skhpp/{$s->id}/tinjauan", ['versi' => $d['versi'], 'hasil' => 'benar'])->assertOk();
        $this->assertSame('benar', $s->fresh()->tinjauan_status);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $s->submitted_by, 'link' => "/skhpp/{$s->id}"]);

        $s->fresh()->update(['nomor_skhpp' => 'R/1']); // bukan data yang diperiksa
        $this->assertSame('benar', $s->fresh()->tinjauan_status);
        $s->fresh()->update(['alamat' => 'Jl. Baru 2']);
        $this->assertNull($s->fresh()->tinjauan_status);

        $this->api($t)->postJson("/api/v1/pemohon/skhpp/{$s->id}/tinjauan", ['versi' => $d['versi'], 'hasil' => 'benar'])
            ->assertStatus(409)->assertJsonPath('code', 'data_berubah');
    }

    public function test_correction_is_saved_for_staff_and_needs_content(): void
    {
        $s = $this->skhpp();
        $t = $this->token();
        $versi = $s->fresh()->versiTinjauan();
        $url = "/api/v1/pemohon/skhpp/{$s->id}/tinjauan";
        $this->api($t)->postJson($url, ['versi' => $versi, 'hasil' => 'koreksi'])->assertStatus(422);
        $this->api($t)->postJson($url, ['versi' => $versi, 'hasil' => 'koreksi', 'koreksi' => [['kunci' => 'status', 'isi' => 'approved']]])->assertStatus(422);
        $this->api($t)->postJson($url, ['versi' => $versi, 'hasil' => 'koreksi', 'koreksi' => [['kunci' => 'alamat', 'isi' => 'Jl. Benar 9']]])->assertOk();
        $this->assertSame('koreksi', $s->fresh()->tinjauan_status);
        $this->assertSame('Alamat: Jl. Benar 9', $s->fresh()->tinjauan_catatan);
        $this->assertSame('Jl. Uji 1', $s->fresh()->alamat);

        // Petugas melihat isi koreksi di daftar SKHPP, dan hilang setelah data diperbaiki.
        $petugas = $this->makeUser();
        $this->actingAs($petugas)->get('/skhpp')->assertInertia(fn ($p) => $p->where('koreksiPemohon.0.tinjauan_catatan', 'Alamat: Jl. Benar 9')->etc());
        $s->fresh()->update(['alamat' => 'Jl. Benar 9']);
        $this->actingAs($petugas)->get('/skhpp')->assertInertia(fn ($p) => $p->has('koreksiPemohon', 0)->etc());
    }

    public function test_edit_form_receives_the_exact_birth_date(): void
    {
        $s = $this->skhpp();
        $this->actingAs($this->makeUser(['role' => 'admin']))->get("/skhpp/{$s->id}/edit")->assertInertia(fn ($p) => $p->where('skhpp.tanggal_lahir', '1990-05-17')->etc());
    }

    public function test_approved_skhpp_is_read_only(): void
    {
        $s = $this->skhpp(['status' => 'approved']);
        $this->api($this->token())->postJson("/api/v1/pemohon/skhpp/{$s->id}/tinjauan", ['versi' => $s->fresh()->versiTinjauan(), 'hasil' => 'benar'])
            ->assertStatus(409)->assertJsonPath('code', 'tidak_bisa_ditinjau');
    }

    // ---------------------------------------------------------------- berkas SC & halaman lama

    private function pdf(): string
    {
        $pdf = new \setasign\Fpdi\Fpdi();
        $pdf->AddPage();
        return $pdf->Output('', 'S');
    }

    public function test_sc_preview_is_private_watermarked_and_expires(): void
    {
        $sc = $this->sc();
        $this->actingAs($this->makeUser(['role' => 'admin']))->post("/sc-submissions/{$sc->id}/update-stage", [
            'stage' => 7, 'notes' => 'maju', 'file_sc_preview' => UploadedFile::fake()->createWithContent('sc.pdf', $this->pdf()),
        ])->assertSessionHasNoErrors();
        $path = $sc->fresh()->file_sc_preview;
        $this->assertStringStartsWith('wm_', basename($path));
        Storage::disk('local')->assertExists($path);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $t = $this->token();
        $this->api($t)->get("/api/v1/pemohon/sc/{$sc->id}/pratinjau")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/sc-submissions/{$sc->id}/berkas/pratinjau")->assertOk();
        $this->travel(49)->hours();
        $this->api($this->token())->get("/api/v1/pemohon/sc/{$sc->id}/pratinjau")->assertStatus(410);
        $this->assertNull($sc->fresh()->file_sc_preview);
    }

    public function test_sc_files_require_login(): void
    {
        $sc = $this->sc(['file_skhpp' => 'sc_documents/a.pdf']);
        Storage::disk('public')->put('sc_documents/a.pdf', $this->pdf());
        $this->get("/sc-submissions/{$sc->id}/berkas/skhpp")->assertRedirect();

        $this->artisan('sc:pindah-berkas --simpan')->assertSuccessful();
        Storage::disk('public')->assertMissing('sc_documents/a.pdf');
        $this->actingAs($this->makeUser())->get("/sc-submissions/{$sc->id}/berkas/skhpp")->assertOk();
    }

    // ---------------------------------------------------------------- live chat

    public function test_guest_chat_needs_its_token_and_officer_can_reply(): void
    {
        $url = '/api/v1/pemohon/chat';
        $this->api()->getJson($url)->assertOk()->assertJsonPath('data.chat', null);
        $this->api()->postJson($url, ['isi' => 'Halo'])->assertStatus(410)->assertJsonPath('code', 'chat_berakhir');
        $token = $this->api()->postJson($url, ['isi' => 'Data saya belum ada', 'nama' => 'Tamu Uji', 'no_wa' => '0812999'])->assertOk()->json('data.token');
        $this->api(null, ['X-Pemohon-Chat' => $token])->postJson($url, ['isi' => 'Mohon dibantu'])->assertOk()->assertJsonPath('data.token', null)->assertJsonCount(2, 'data.chat.pesan');
        $this->api(null, ['X-Pemohon-Chat' => 'cht_salah'])->getJson($url)->assertOk()->assertJsonPath('data.chat', null);

        // Isi, nomor WA, dan token tidak tersimpan polos; satu notifikasi untuk beberapa pesan beruntun.
        $mentah = json_encode([DB::table('chat_pemohon')->get(), DB::table('chat_pemohon_pesan')->get()]);
        foreach (['Mohon dibantu', '0812999', $token] as $x) {
            $this->assertStringNotContainsString($x, $mentah);
        }
        $this->assertSame(1, DB::table('app_notifications')->where('title', 'Chat pemohon')->count());

        $c = ChatPemohon::firstOrFail();
        $this->flushHeaders();
        $petugas = $this->makeUser(['role' => 'staf', 'name' => 'Nama Petugas']);
        $this->actingAs($petugas)->getJson('/chat-pemohon/data?id=' . $c->id)->assertOk()->assertJsonPath('chat.terverifikasi', false)->assertJsonPath('chat.no_wa', '0812999')->assertJsonCount(2, 'chat.pesan');
        $this->assertSame(0, $c->fresh()->belum_dibaca);
        $this->actingAs($petugas)->postJson("/chat-pemohon/{$c->id}/balas", ['isi' => 'Sedang kami input'])->assertOk();
        $this->actingAs($petugas)->postJson("/chat-pemohon/{$c->id}/status", ['status' => 'selesai'])->assertOk();

        $r = $this->api(null, ['X-Pemohon-Chat' => $token])->getJson($url)->assertOk()->assertJsonPath('data.chat.pesan.2.dari', 'petugas')->assertJsonPath('data.chat.pesan.2.isi', 'Sedang kami input');
        $this->assertStringNotContainsString('Nama Petugas', $r->getContent());
        // Menulis lagi membuka percakapan, dan yang dikabari petugas yang terakhir membalas.
        $this->api(null, ['X-Pemohon-Chat' => $token])->postJson($url, ['isi' => 'Terima kasih'])->assertOk()->assertJsonPath('data.chat.status', 'terbuka');
        $this->assertDatabaseHas('app_notifications', ['title' => 'Chat pemohon', 'user_id' => $petugas->id]);
    }

    public function test_latest_applicant_message_is_reported_for_sound(): void
    {
        $petugas = $this->makeUser(['role' => 'staf']);
        $this->actingAs($petugas)->getJson('/chat-pemohon/terbaru')->assertOk()->assertExactJson(['id' => 0, 'chat' => null, 'nama' => null]);

        $token = $this->api()->postJson('/api/v1/pemohon/chat', ['isi' => 'ISI PESAN', 'nama' => 'Tamu Uji'])->assertOk()->json('data.token');
        $c = ChatPemohon::firstOrFail();
        $this->flushHeaders();
        $r = $this->actingAs($petugas)->getJson('/chat-pemohon/terbaru')->assertOk()->assertJsonPath('chat', $c->id)->assertJsonPath('nama', 'Tamu Uji');
        $this->assertStringNotContainsString('ISI PESAN', $r->getContent());
        $pertama = $r->json('id');

        // Balasan petugas tidak berbunyi; tiap pesan pemohon berikutnya berbunyi lagi. Mengecek tidak menandai sudah dibaca.
        $this->postJson("/chat-pemohon/{$c->id}/balas", ['isi' => 'Baik'])->assertOk();
        $this->getJson('/chat-pemohon/terbaru')->assertJsonPath('id', $pertama);
        $this->api(null, ['X-Pemohon-Chat' => $token])->postJson('/api/v1/pemohon/chat', ['isi' => 'Lagi'])->assertOk();
        $this->flushHeaders();
        $this->assertGreaterThan($pertama, $this->getJson('/chat-pemohon/terbaru')->json('id'));
        $this->assertSame(1, $c->fresh()->belum_dibaca);

        $sintel = $this->makeUser();
        $sintel->forceFill(['role' => 'anggotasintel']);
        $this->actingAs($sintel)->getJson('/chat-pemohon/terbaru')->assertForbidden();
    }

    public function test_verified_chat_belongs_to_one_identity(): void
    {
        $url = '/api/v1/pemohon/chat';
        $s = $this->skhpp();
        $this->skhpp(['nama' => 'Orang Lain', 'pangkat_korps_nrp' => 'Serda NRP 33333', 'tanggal_lahir' => '1995-01-01']);
        $this->api($this->token('22608/P'))->postJson($url, ['isi' => 'Nama saya salah', 'nama' => 'Nama Palsu'])->assertOk()->assertJsonPath('data.chat.nama', 'Budi Uji')->assertJsonPath('data.token', null);
        $this->assertSame($s->id, ChatPemohon::firstOrFail()->skhpp_id);
        // Masuk lagi dengan penulisan nomor berbeda: percakapan yang sama. Orang lain: kosong.
        $this->api($this->token('22608'))->getJson($url)->assertJsonCount(1, 'data.chat.pesan');
        $this->api($this->token('33333', '1995-01-01'))->getJson($url)->assertJsonPath('data.chat', null);
        $this->api('pmh_salah')->getJson($url)->assertStatus(401)->assertJsonPath('code', 'akses_berakhir');
        $this->api($this->api()->postJson('/api/v1/pemohon/qr', ['token' => $this->foto()->token])->json('data.token'))->getJson($url)->assertStatus(403);
    }

    public function test_chat_officer_page_is_closed_to_others_and_polling_is_not_logged(): void
    {
        $this->getJson('/chat-pemohon/data')->assertUnauthorized();
        foreach ([['role' => 'anggotasintel'], ['role' => 'staf', 'jabatan' => 'Anggota Sintel']] as $x) {
            $u = $this->makeUser();
            $u->forceFill(['role' => $x['role']])->setAttribute('jabatan', $x['jabatan'] ?? null);
            $this->actingAs($u)->getJson('/chat-pemohon/data')->assertForbidden();
            $this->actingAs($u)->get('/chat-pemohon')->assertForbidden();
        }
        $this->actingAs($this->makeUser(['role' => 'staf']))->get('/chat-pemohon')->assertOk();

        DB::table('api_request_logs')->delete();
        $this->api()->getJson('/api/v1/pemohon/chat')->assertOk();
        $this->assertDatabaseCount('api_request_logs', 0);
        $this->api()->postJson('/api/v1/pemohon/chat', ['isi' => 'a', 'nama' => 'b'])->assertOk();
        $this->assertDatabaseCount('api_request_logs', 1);
    }

    public function test_old_public_pages_work_until_admintel_is_enabled(): void
    {
        $r = $this->foto();
        $this->get('/tracking-sc')->assertOk();
        $this->get("/foto-skhpp/{$r->token}")->assertOk();
        $this->assertStringContainsString('/foto-skhpp/', $r->link());

        config(['services.admintel.url' => 'https://admintel.test']);
        $this->assertSame("https://admintel.test/foto#{$r->token}", $r->link());
        $this->get('/tracking-sc?identifier=22608')->assertRedirect('https://admintel.test');
        $this->get("/foto-skhpp/{$r->token}")->assertRedirect("https://admintel.test/foto#{$r->token}");
        $this->post("/foto-skhpp/{$r->token}", ['foto_1' => $this->gambar()])->assertStatus(410);
        $this->postJson('/tracking-sc/token', ['tracking_code' => 'x'])->assertStatus(410);
        $this->get('/tracking-sc/SC-1/preview-pdf')->assertStatus(410);
    }
}
