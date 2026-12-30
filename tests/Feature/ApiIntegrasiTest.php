<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\ApiWebhookDelivery;
use App\Models\Backup;
use App\Models\Letter;
use App\Models\Pc;
use App\Models\ScSubmission;
use App\Models\Skhpp;
use App\Services\FileSecurityService;
use App\Support\ApiTombstones;
use App\Support\ApiWebhooks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** API Integrasi (/api/v1): kunci klien, sinkron data baca saja, penyimpanan baca/tulis, dan webhook. */
class ApiIntegrasiTest extends TestCase
{
    use SecuritySchema;

    private string $storageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageDir = sys_get_temp_dir() . '/sisinden_api_' . uniqid();
        @mkdir($this->storageDir . '/app/public', 0777, true);
        $this->app->useStoragePath($this->storageDir);
        Storage::fake('local');
        Storage::fake('public');
        ApiTombstones::reset();
        ApiWebhooks::reset();

        Schema::create('categories', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('code'); $t->timestamps();
        });
        Schema::create('sub_categories', function (Blueprint $t) {
            $t->id(); $t->foreignId('category_id'); $t->string('name'); $t->timestamps();
        });
        Schema::create('letters', function (Blueprint $t) {
            $t->id(); $t->string('type'); $t->foreignId('category_id')->nullable(); $t->foreignId('sub_category_id')->nullable(); $t->string('security_level')->nullable();
            $t->string('letter_number'); $t->string('subject'); $t->date('date')->nullable(); $t->string('issuer')->nullable(); $t->string('file_path')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_11_21_100000_add_incoming_agenda_and_dispositions.php'))->up();
        Schema::create('letter_logs', function (Blueprint $t) {
            $t->id(); $t->string('full_number'); $t->string('sequence'); $t->string('priority')->nullable(); $t->foreignId('category_id');
            $t->foreignId('sub_category_id')->nullable(); $t->text('subject')->nullable(); $t->string('recipient')->nullable(); $t->date('date')->nullable();
            $t->boolean('is_archived')->default(false); $t->string('number')->nullable(); $t->foreignId('user_id')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_08_05_130000_create_skhpps_and_skhpp_members_tables.php'))->up();
        (require database_path('migrations/2026_11_16_100000_add_form_fields_to_skhpps_table.php'))->up();
        (require database_path('migrations/2026_11_16_170000_add_manual_signature_to_skhpps_table.php'))->up();
        (require database_path('migrations/2026_11_18_120000_add_lampiran_title_fields_to_skhpps_table.php'))->up();
        (require database_path('migrations/2026_11_25_100000_add_mitra_pks_to_skhpps_table.php'))->up();
        Schema::create('sc_submissions', function (Blueprint $t) {
            $t->id(); $t->string('kategori_sc')->default('dinas'); $t->string('tracking_code')->nullable(); $t->string('nomor_resi')->nullable();
            $t->string('nama')->nullable(); $t->string('phone')->nullable(); $t->unsignedTinyInteger('current_stage')->default(1);
            $t->string('status')->default('proses'); $t->unsignedBigInteger('skhpp_id')->nullable(); $t->string('nomor_skhpp')->nullable(); $t->timestamps();
        });
        Schema::create('sc_submission_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('sc_submission_id'); $t->unsignedTinyInteger('stage'); $t->string('stage_title');
            $t->text('notes')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('user_name')->nullable(); $t->timestamps();
        });
        Schema::create('pcs', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id'); $t->string('pc_name'); $t->string('hardware_id')->nullable();
            $t->unsignedBigInteger('current_usage')->default(0); $t->unsignedBigInteger('max_quota')->default(0); $t->timestamps();
        });
        Schema::create('backups', function (Blueprint $t) {
            $t->id(); $t->foreignId('pc_id'); $t->unsignedBigInteger('parent_id')->nullable(); $t->string('file_name'); $t->string('file_path')->nullable();
            $t->unsignedBigInteger('file_size')->default(0); $t->string('file_type')->nullable(); $t->boolean('is_folder')->default(false); $t->timestamps();
        });
        (require database_path('migrations/2026_12_10_100000_create_api_integration_tables.php'))->up();
        (require database_path('migrations/2026_12_14_100000_add_is_reclassified_to_api_tombstones_table.php'))->up();
        (require database_path('migrations/2026_12_15_100000_add_pemohon_identity_columns.php'))->up();
        (require database_path('migrations/2026_12_30_140000_widen_skhpp_and_sp_jaga_columns.php'))->up();
        DB::table('categories')->insert(['id' => 1, 'name' => 'Surat Biasa', 'code' => 'B']);
    }

    protected function tearDown(): void
    {
        $this->hapusFolder($this->storageDir);
        parent::tearDown();
    }

    private function hapusFolder(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $f) {
            is_dir("$dir/$f") ? $this->hapusFolder("$dir/$f") : @unlink("$dir/$f");
        }
        @rmdir($dir);
    }

    /** @return array{0: ApiClient, 1: string} */
    private function klien(array $attrs = []): array
    {
        $client = new ApiClient(array_merge([
            'name' => 'Server Arsip', 'scopes' => array_keys(ApiClient::SCOPES), 'pc_ids' => [], 'is_active' => true,
        ], $attrs));
        $key = $client->issueKey();
        $client->save();
        return [$client->fresh(), $key];
    }

    private function api(string $key): static
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer ' . $key]);
    }

    private function surat(array $over = []): Letter
    {
        return Letter::create(array_merge([
            'type' => 'keluar', 'category_id' => 1, 'security_level' => 'biasa', 'letter_number' => 'B/' . uniqid(),
            'subject' => 'Uji', 'date' => '2026-12-01', 'issuer' => 'Denintel', 'file_path' => null,
        ], $over));
    }

    private function pc(int $quota = 10_000_000): Pc
    {
        $owner = $this->makeUser();
        return Pc::create(['user_id' => $owner->id, 'pc_name' => 'PC Uji', 'current_usage' => 0, 'max_quota' => $quota]);
    }

    // ------------------------------------------------------------------ autentikasi

    public function test_key_is_stored_hashed_and_only_valid_key_is_accepted(): void
    {
        [$client, $key] = $this->klien();
        $this->assertStringStartsWith('snd_' . $client->key_prefix . '_', $key);
        $this->assertSame(hash('sha256', $key), $client->key_hash);
        $this->assertDatabaseMissing('api_clients', ['key_hash' => $key]);

        $this->getJson('/api/v1/ping')->assertStatus(401)->assertJsonPath('code', 'invalid_key');
        $this->api($key . 'x')->getJson('/api/v1/ping')->assertStatus(401);
        $this->api(substr($key, 0, -1) . (str_ends_with($key, 'A') ? 'B' : 'A'))->getJson('/api/v1/ping')->assertStatus(401);
        $this->flushHeaders()->withHeaders(['X-Api-Key' => $key])->getJson('/api/v1/ping')->assertOk()->assertJsonPath('client.name', 'Server Arsip');
        $this->flushHeaders()->get('/api/v1/ping?api_key=' . $key)->assertStatus(401);
        $this->assertDatabaseHas('api_request_logs', ['api_client_id' => $client->id, 'path' => '/api/v1/ping', 'status' => 200]);
    }

    public function test_rotated_expired_inactive_and_ip_restricted_keys_are_refused(): void
    {
        [$client, $key] = $this->klien();
        $baru = $client->issueKey();
        $client->save();
        $this->api($key)->getJson('/api/v1/ping')->assertStatus(401);
        $this->api($baru)->getJson('/api/v1/ping')->assertOk();

        $client->update(['expires_at' => now()->subMinute()]);
        $this->api($baru)->getJson('/api/v1/ping')->assertStatus(401)->assertJsonPath('code', 'key_expired');

        $client->update(['expires_at' => null, 'is_active' => false]);
        $this->api($baru)->getJson('/api/v1/ping')->assertStatus(403)->assertJsonPath('code', 'client_inactive');

        $client->update(['is_active' => true, 'allowed_ips' => ['10.0.0.0/8']]);
        $this->api($baru)->getJson('/api/v1/ping')->assertStatus(403)->assertJsonPath('code', 'ip_not_allowed');
        $client->update(['allowed_ips' => ['127.0.0.1']]);
        $this->api($baru)->getJson('/api/v1/ping')->assertOk();
    }

    public function test_missing_scope_is_forbidden(): void
    {
        [, $key] = $this->klien(['scopes' => ['skhpp.read']]);
        $this->api($key)->getJson('/api/v1/letters')->assertStatus(403)->assertJsonPath('required_scope', 'letters.read');
        $this->api($key)->getJson('/api/v1/storage/pcs')->assertStatus(403);
        $this->api($key)->getJson('/api/v1/skhpp')->assertOk();
    }

    // ------------------------------------------------------------------ data & sinkron

    public function test_secret_letters_never_leave_unless_allowed(): void
    {
        $biasa = $this->surat();
        $rahasia = $this->surat(['security_level' => 'rahasia']);
        $kosong = $this->surat(['security_level' => null]);
        [, $key] = $this->klien();

        $ids = collect($this->api($key)->getJson('/api/v1/letters')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$biasa->id], $ids);
        $this->api($key)->getJson('/api/v1/letters/ids')->assertJsonPath('ids', [$biasa->id]);
        $this->api($key)->getJson("/api/v1/letters/{$rahasia->id}")->assertStatus(404);

        $rahasia->delete();
        $this->api($key)->getJson('/api/v1/deleted?resource=letters')->assertJsonCount(0, 'data');

        [, $key2] = $this->klien(['include_secret' => true]);
        $this->api($key2)->getJson('/api/v1/letters/ids')->assertJsonPath('ids', [$biasa->id, $kosong->id]);
        $this->api($key2)->getJson('/api/v1/deleted?resource=letters')->assertJsonPath('data.0.id', $rahasia->id);
    }

    public function test_cursor_pagination_returns_every_row_once_even_with_equal_timestamps(): void
    {
        $this->travelTo('2026-12-10 08:00:00');
        $semua = collect(range(1, 7))->map(fn () => $this->surat()->id);
        [, $key] = $this->klien();

        $dapat = [];
        $cursor = null;
        do {
            $res = $this->api($key)->getJson('/api/v1/letters?limit=3' . ($cursor ? '&cursor=' . $cursor : ''))->assertOk();
            $dapat = array_merge($dapat, array_column($res->json('data'), 'id'));
            $cursor = $res->json('next_cursor');
        } while ($cursor);
        $this->assertSame($semua->all(), $dapat);

        $this->travelTo('2026-12-10 09:00:00');
        Letter::find($semua[2])->update(['subject' => 'Diubah']);
        $res = $this->api($key)->getJson('/api/v1/letters?updated_since=' . urlencode('2026-12-10T08:30:00+07:00'))->assertOk();
        $this->assertSame([$semua[2]], array_column($res->json('data'), 'id'));
        $this->assertSame('Diubah', $res->json('data.0.subject'));

        $this->api($key)->getJson('/api/v1/letters?cursor=rusak')->assertStatus(422);
        $this->api($key)->getJson('/api/v1/letters?updated_since=kemarin-sore-x')->assertStatus(422);
    }

    public function test_child_changes_touch_parent_and_deletes_are_reported(): void
    {
        $this->travelTo('2026-12-10 08:00:00');
        $skhpp = Skhpp::create(['kategori_personel' => 'militer', 'nama' => 'Uji', 'status' => 'pending', 'surat_pengantar' => 'Uji',
            'jabatan_pekerjaan' => 'Staf', 'tempat_lahir' => 'Denpasar', 'tanggal_lahir' => '1990-01-01', 'agama' => 'Hindu',
            'alamat' => 'Jl. Uji', 'peruntukan' => 'uji', 'verification_code' => 'V' . uniqid()]);
        $sc = ScSubmission::create(['nama' => 'Pemohon', 'phone' => '0812999', 'current_stage' => 1]);
        [, $key] = $this->klien();

        $this->travelTo('2026-12-10 09:00:00');
        $skhpp->members()->create(['no_urut' => 1, 'nama' => 'Pengikut', 'pangkat_nrp_nik' => '-', 'jabatan' => '-']);
        $sc->logs()->create(['stage' => 2, 'stage_title' => 'Cek', 'user_name' => 'Petugas']);

        $since = urlencode('2026-12-10T08:30:00+07:00');
        $this->api($key)->getJson("/api/v1/skhpp?updated_since={$since}")->assertJsonPath('data.0.members.0.nama', 'Pengikut');
        $res = $this->api($key)->getJson("/api/v1/sc-submissions?updated_since={$since}")->assertJsonPath('data.0.logs.0.stage_title', 'Cek');
        $this->assertArrayNotHasKey('phone', $res->json('data.0'));
        $this->api($key)->getJson("/api/v1/changes?since={$since}")
            ->assertJsonPath('changed.skhpp', true)->assertJsonPath('changed.sc', true)->assertJsonPath('changed.letters', false);

        $sc->delete();
        $this->api($key)->getJson("/api/v1/deleted?since={$since}")->assertJsonPath('data.0.resource', 'sc-submissions')->assertJsonPath('data.0.id', $sc->id);
    }

    public function test_letter_file_respects_files_flag_and_awaiting_disposition(): void
    {
        Storage::disk('local')->put('arsip/a.pdf', '%PDF-1.4 uji');
        $keluar = $this->surat(['file_path' => 'arsip/a.pdf']);
        $masuk = $this->surat(['type' => 'masuk', 'file_path' => 'arsip/a.pdf', 'disposition_status' => Letter::DISPOSISI_MENUNGGU]);

        [, $tanpaBerkas] = $this->klien();
        $this->api($tanpaBerkas)->get("/api/v1/letters/{$keluar->id}/file")->assertStatus(403)->assertJsonPath('code', 'files_disabled');

        [, $key] = $this->klien(['include_files' => true]);
        $this->assertSame('%PDF-1.4 uji', $this->api($key)->get("/api/v1/letters/{$keluar->id}/file")->assertOk()->streamedContent());
        $this->api($key)->get("/api/v1/letters/{$masuk->id}/file")->assertStatus(403)->assertJsonPath('code', 'awaiting_disposition');
    }

    public function test_sc_tracking_code_needs_files_permission(): void
    {
        $sc = ScSubmission::create(['nama' => 'Pemohon', 'tracking_code' => 'TRK-UJI', 'nomor_resi' => 'RESI-UJI', 'current_stage' => 1]);

        [, $tanpaBerkas] = $this->klien(['scopes' => ['sc.read']]);
        foreach (['/api/v1/sc-submissions', "/api/v1/sc-submissions/{$sc->id}"] as $url) {
            $isi = $this->api($tanpaBerkas)->getJson($url)->assertOk()->assertSee('Pemohon')->getContent();
            $this->assertStringNotContainsString('TRK-UJI', $isi);
            $this->assertStringNotContainsString('RESI-UJI', $isi);
        }

        [, $key] = $this->klien(['scopes' => ['sc.read'], 'include_files' => true]);
        $this->api($key)->getJson("/api/v1/sc-submissions/{$sc->id}")->assertJsonPath('data.tracking_code', 'TRK-UJI')->assertJsonPath('data.nomor_resi', 'RESI-UJI');
    }

    public function test_letter_turned_secret_is_reported_deleted_only_to_clients_without_secret(): void
    {
        $surat = $this->surat();
        [, $biasa] = $this->klien();
        [, $rahasia] = $this->klien(['include_secret' => true]);
        $url = '/api/v1/deleted?resource=letters';

        $surat->update(['subject' => 'Ubah biasa']);
        $this->api($biasa)->getJson($url)->assertJsonCount(0, 'data');

        $surat->update(['security_level' => 'rahasia']);
        $this->api($biasa)->getJson($url)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $surat->id);
        $this->api($rahasia)->getJson($url)->assertJsonCount(0, 'data');

        // Kembali biasa: catatan ditarik agar surat tidak terhapus lagi di klien.
        $surat->update(['security_level' => 'biasa']);
        $this->api($biasa)->getJson($url)->assertJsonCount(0, 'data');

        $nomor = \App\Models\LetterLog::create(['full_number' => 'B/1', 'sequence' => '1', 'priority' => 'B', 'category_id' => 1]);
        $nomor->update(['priority' => 'R']);
        $this->api($biasa)->getJson('/api/v1/deleted?resource=letter-numbers')->assertJsonPath('data.0.id', $nomor->id);
    }

    public function test_denied_requests_are_logged_with_a_cap(): void
    {
        [$client, $key] = $this->klien(['scopes' => ['skhpp.read']]);
        $this->api($key)->getJson('/api/v1/letters')->assertStatus(403);
        $this->assertDatabaseHas('api_request_logs', ['api_client_id' => $client->id, 'path' => '/api/v1/letters', 'status' => 403]);
        $this->assertNull($client->fresh()->last_used_at);

        for ($i = 0; $i < 40; $i++) {
            $this->api($key)->getJson('/api/v1/letters')->assertStatus(403);
        }
        $this->assertSame(\App\Http\Middleware\ApiClientAuth::DENIED_LOGS_PER_MINUTE, DB::table('api_request_logs')->count());
    }

    public function test_skhpp_photo_is_served_from_private_storage(): void
    {
        $skhpp = Skhpp::create(['kategori_personel' => 'militer', 'nama' => 'Uji', 'status' => 'pending', 'surat_pengantar' => 'Uji',
            'jabatan_pekerjaan' => 'Staf', 'tempat_lahir' => 'Denpasar', 'tanggal_lahir' => '1990-01-01', 'agama' => 'Hindu',
            'alamat' => 'Jl. Uji', 'peruntukan' => 'uji', 'verification_code' => 'V' . uniqid(), 'foto_1' => 'skhpp_photos/a.jpg']);
        Storage::disk('local')->put('skhpp_photos/a.jpg', 'isi-foto');

        [, $tanpaBerkas] = $this->klien();
        $this->api($tanpaBerkas)->get("/api/v1/skhpp/{$skhpp->id}/photos/1")->assertStatus(403);
        [, $key] = $this->klien(['include_files' => true]);
        $this->assertSame('isi-foto', $this->api($key)->get("/api/v1/skhpp/{$skhpp->id}/photos/1")->assertOk()->streamedContent());
        $this->api($key)->get("/api/v1/skhpp/{$skhpp->id}/photos/2")->assertStatus(404);
    }

    // ------------------------------------------------------------------ penyimpanan

    public function test_chunks_cannot_exceed_declared_size_or_quota(): void
    {
        $pc = $this->pc(1000);
        [$client, $key] = $this->klien(['pc_ids' => [$pc->id]]);
        $kirim = fn (string $id, int $i, int $bytes, int $size) => $this->api($key)->post("/api/v1/storage/pcs/{$pc->id}/uploads", [
            'upload_id' => $id, 'chunk_index' => $i, 'total_chunks' => 5, 'file_name' => 'x.bin', 'file_size' => $size,
            'chunk' => UploadedFile::fake()->createWithContent('c', str_repeat('a', $bytes)),
        ]);

        $kirim('a', 0, 500, 1)->assertStatus(422)->assertJsonPath('code', 'chunk_too_large');
        $kirim('a', 0, 600, 900)->assertOk();
        $kirim('a', 0, 600, 900)->assertOk(); // kirim ulang potongan yang sama tidak dihitung dua kali
        $kirim('a', 1, 400, 900)->assertStatus(422)->assertJsonPath('code', 'chunk_too_large');
        $kirim('b', 0, 500, 500)->assertStatus(422)->assertJsonPath('code', 'chunk_too_large');

        $this->api($key)->deleteJson('/api/v1/storage/uploads/a')->assertOk();
        $kirim('b', 0, 500, 500)->assertOk();

        $dir = storage_path('app/chunks/api-' . $client->id . '/b');
        \App\Services\BackupStorageService::cleanupAllStaleChunks();
        $this->assertDirectoryExists($dir);
        touch($dir, time() - 90000);
        clearstatcache();
        \App\Services\BackupStorageService::cleanupAllStaleChunks();
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_storage_only_exposes_selected_pcs(): void
    {
        $boleh = $this->pc();
        $lain = $this->pc();
        $berkasLain = Backup::create(['pc_id' => $lain->id, 'file_name' => 'x.txt', 'file_path' => 'backups/x', 'file_size' => 1, 'is_folder' => false]);
        [, $key] = $this->klien(['pc_ids' => [$boleh->id]]);

        $this->api($key)->getJson('/api/v1/storage/pcs')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $boleh->id);
        $this->api($key)->getJson("/api/v1/storage/pcs/{$lain->id}/items")->assertStatus(404);
        $this->api($key)->getJson("/api/v1/storage/items/{$berkasLain->id}")->assertStatus(404);
        $this->api($key)->get("/api/v1/storage/items/{$berkasLain->id}/download")->assertStatus(404);
        $this->api($key)->deleteJson("/api/v1/storage/items/{$berkasLain->id}")->assertStatus(404);
        $this->assertNotNull(Backup::find($berkasLain->id));

        $berkasLain->delete();
        $this->api($key)->getJson('/api/v1/deleted?resource=storage-items')->assertJsonCount(0, 'data');
    }

    public function test_direct_upload_is_encrypted_counted_and_downloadable_with_range(): void
    {
        $pc = $this->pc();
        [, $key] = $this->klien(['pc_ids' => [$pc->id]]);
        $isi = str_repeat("Laporan bulanan SISINDEN.\n", 400);
        $folder = $this->api($key)->postJson("/api/v1/storage/pcs/{$pc->id}/folders", ['name' => 'laporan'])->assertStatus(201)->json('data');
        $this->api($key)->postJson("/api/v1/storage/pcs/{$pc->id}/folders", ['name' => 'Laporan'])->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.id', $folder['id']);

        $res = $this->api($key)->post("/api/v1/storage/pcs/{$pc->id}/files", [
            'file' => UploadedFile::fake()->createWithContent('laporan.txt', $isi),
            'parent_id' => $folder['id'],
            'sha256' => hash('sha256', $isi),
        ])->assertStatus(201);
        $item = Backup::findOrFail($res->json('data.id'));
        $this->assertSame($folder['id'], $item->parent_id);
        $this->assertSame(strlen($isi), (int) $pc->fresh()->current_usage);
        $this->assertTrue(FileSecurityService::isEncrypted(storage_path('app/public/' . $item->file_path)));

        $this->assertSame($isi, $this->api($key)->get("/api/v1/storage/items/{$item->id}/download")->assertOk()->streamedContent());
        // Rentang terbuka = sisa berkas sampai akhir (melanjutkan unduhan), bukan sepotong.
        $this->api($key)->withHeaders(['Range' => 'bytes=100-'])->get("/api/v1/storage/items/{$item->id}/download")
            ->assertStatus(206)->assertHeader('Content-Range', 'bytes 100-' . (strlen($isi) - 1) . '/' . strlen($isi))
            ->assertHeader('Content-Length', (string) (strlen($isi) - 100));
    }

    public function test_upload_rules_quota_extension_checksum_and_parent(): void
    {
        $pc = $this->pc(100);
        $lain = $this->pc();
        $folderLain = Backup::create(['pc_id' => $lain->id, 'file_name' => 'LAIN', 'file_path' => 'folder', 'is_folder' => true]);
        [, $key] = $this->klien(['pc_ids' => [$pc->id, $lain->id]]);
        $url = "/api/v1/storage/pcs/{$pc->id}/files";

        $this->api($key)->post($url, ['file' => UploadedFile::fake()->createWithContent('besar.txt', str_repeat('a', 200))])->assertStatus(422)->assertJsonPath('code', 'rejected');
        $this->api($key)->post($url, ['file' => UploadedFile::fake()->createWithContent('jahat.php', '<?php echo 1;')])->assertStatus(422)->assertJsonPath('code', 'blocked_extension');
        $this->api($key)->post($url, ['file' => UploadedFile::fake()->createWithContent('a.txt', 'isi'), 'sha256' => str_repeat('0', 64)])->assertStatus(422)->assertJsonPath('code', 'checksum_mismatch');
        $this->api($key)->post($url, ['file' => UploadedFile::fake()->createWithContent('a.txt', 'isi'), 'parent_id' => $folderLain->id])->assertStatus(422);
        $this->assertSame(0, Backup::where('pc_id', $pc->id)->count());
        $this->assertSame(0, (int) $pc->fresh()->current_usage);
    }

    public function test_chunked_upload_assembles_and_rejects_bad_checksum(): void
    {
        $pc = $this->pc();
        [$client, $key] = $this->klien(['pc_ids' => [$pc->id]]);
        $isi = random_bytes(5000);
        $potong = str_split($isi, 2000);
        $kirim = fn (string $uploadId, int $i, ?string $sha = null) => $this->api($key)->post("/api/v1/storage/pcs/{$pc->id}/uploads", array_filter([
            'upload_id' => $uploadId, 'chunk_index' => $i, 'total_chunks' => count($potong), 'file_name' => 'data.bin',
            'file_size' => strlen($isi), 'sha256' => $sha, 'chunk' => UploadedFile::fake()->createWithContent('c', $potong[$i]),
        ], fn ($v) => $v !== null));

        $kirim('u1', 0)->assertOk()->assertJsonPath('status', 'chunk_saved');
        // Potongan ke-1 belum terkirim: potongan terakhir ditolak, potongan lain disimpan.
        $kirim('u1', 2, hash('sha256', $isi))->assertStatus(422)->assertJsonPath('code', 'missing_chunk');
        $kirim('u1', 1)->assertOk();
        $res = $kirim('u1', 2, hash('sha256', $isi))->assertStatus(201);
        $this->assertSame($isi, $this->api($key)->get('/api/v1/storage/items/' . $res->json('data.id') . '/download')->streamedContent());
        $this->assertDirectoryDoesNotExist(storage_path('app/chunks/api-' . $client->id . '/u1'));

        foreach ([0, 1] as $i) {
            $kirim('u2', $i)->assertOk();
        }
        $kirim('u2', 2, str_repeat('f', 64))->assertStatus(422)->assertJsonPath('code', 'checksum_mismatch');
        $this->assertSame(1, Backup::where('pc_id', $pc->id)->count());
    }

    public function test_move_rename_and_recursive_delete(): void
    {
        $pc = $this->pc();
        [, $key] = $this->klien(['pc_ids' => [$pc->id]]);
        $a = $this->api($key)->postJson("/api/v1/storage/pcs/{$pc->id}/folders", ['name' => 'A'])->json('data.id');
        $b = $this->api($key)->postJson("/api/v1/storage/pcs/{$pc->id}/folders", ['name' => 'B', 'parent_id' => $a])->json('data.id');
        $f = $this->api($key)->post("/api/v1/storage/pcs/{$pc->id}/files", ['file' => UploadedFile::fake()->createWithContent('c.txt', 'isi berkas'), 'parent_id' => $b])->json('data.id');

        $this->api($key)->patchJson("/api/v1/storage/items/{$a}", ['parent_id' => $b])->assertStatus(422);
        $this->api($key)->patchJson("/api/v1/storage/items/{$a}", ['parent_id' => $a])->assertStatus(422);
        $this->api($key)->patchJson("/api/v1/storage/items/{$f}", ['name' => 'd.txt', 'parent_id' => null])
            ->assertOk()->assertJsonPath('data.name', 'd.txt')->assertJsonPath('data.parent_id', null);
        $this->api($key)->patchJson("/api/v1/storage/items/{$f}", ['parent_id' => $b])->assertOk();

        [, $tanpaHapus] = $this->klien(['pc_ids' => [$pc->id], 'scopes' => ['storage.read', 'storage.write']]);
        $this->api($tanpaHapus)->deleteJson("/api/v1/storage/items/{$a}")->assertStatus(403);

        $this->api($key)->deleteJson("/api/v1/storage/items/{$a}")->assertOk()->assertJsonPath('deleted', 3);
        $this->assertSame(0, Backup::where('pc_id', $pc->id)->count());
        $this->assertSame(0, (int) $pc->fresh()->current_usage);
        $this->assertEqualsCanonicalizing([$a, $b, $f], array_column($this->api($key)->getJson('/api/v1/deleted?resource=storage-items')->json('data'), 'id'));
    }

    // ------------------------------------------------------------------ regresi web (BackupStorageService bersama)

    public function test_web_upload_and_chunk_upload_still_work_through_shared_service(): void
    {
        $pc = $this->pc(10_000);
        $owner = $pc->user;

        $this->actingAs($owner)->postJson('/pc-backup/store', [
            'pc_id' => $pc->id, 'file' => UploadedFile::fake()->createWithContent('Catatan.TXT', 'isi catatan'),
        ])->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('pc.current_usage', 11);
        $this->assertSame('TXT', Backup::where('file_name', 'Catatan.TXT')->value('file_type'));

        $this->actingAs($owner)->postJson('/pc-backup/store', [
            'pc_id' => $pc->id, 'file' => UploadedFile::fake()->createWithContent('penuh.txt', str_repeat('x', 20_000)),
        ])->assertStatus(422)->assertJsonPath('message', 'Penyimpanan Penuh! Kapasitas 9.77 KB terlampaui.');

        $isi = 'potongan-satu|potongan-dua';
        foreach (explode('|', $isi, 2) as $i => $bagian) {
            $res = $this->actingAs($owner)->postJson('/pc-backup/upload-chunk', [
                'upload_id' => 'web1', 'chunk_index' => $i, 'total_chunks' => 2, 'file_name' => 'gabung.txt',
                'file_size' => strlen($isi) - 1, 'pc_id' => $pc->id,
                'chunk_file' => UploadedFile::fake()->createWithContent('c', $i === 0 ? 'potongan-satu' : 'potongan-dua'),
            ])->assertOk();
        }
        $res->assertJsonPath('status', 'success')->assertJsonPath('item.file_name', 'gabung.txt');
        $this->assertSame(11 + strlen($isi) - 1, (int) $pc->fresh()->current_usage);

        $this->actingAs($owner)->postJson('/pc-backup/upload-chunk', [
            'upload_id' => 'web2', 'chunk_index' => 0, 'total_chunks' => 1, 'file_name' => 'x.php',
            'file_size' => 5, 'pc_id' => $pc->id, 'chunk_file' => UploadedFile::fake()->createWithContent('c', '<?php'),
        ])->assertStatus(422)->assertJsonPath('message', 'Ekstensi berkas .php dilarang keras demi alasan keamanan.');
    }

    // ------------------------------------------------------------------ webhook

    public function test_webhook_is_signed_coalesced_and_retried(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['https://lain.example.test/*' => Http::response('ok'), 'https://arsip.example.test/*' => Http::sequence()->push('gagal', 500)->push('ok', 200)]);
        [$client] = $this->klien(['scopes' => ['letters.read'], 'webhook_url' => 'https://arsip.example.test/hook']);
        $client->newWebhookSecret();
        $client->save();
        [$lain] = $this->klien(['scopes' => ['skhpp.read'], 'webhook_url' => 'https://lain.example.test/hook', 'webhook_secret' => 'whsec_x']);

        $this->surat();
        $this->assertContains('letters', ApiWebhooks::pending());
        ApiWebhooks::flush();

        $d = ApiWebhookDelivery::where('api_client_id', $client->id)->firstOrFail();
        $this->assertSame(ApiWebhookDelivery::PENDING, $d->status);
        $this->assertSame(1, $d->attempts);
        $this->assertSame(500, $d->response_status);
        $this->assertSame(0, ApiWebhookDelivery::where('api_client_id', $lain->id)->count());

        $this->travel(2)->minutes();
        $this->assertSame(1, ApiWebhooks::retryDue());
        $this->assertSame(ApiWebhookDelivery::SENT, $d->fresh()->status);

        $req = collect(Http::recorded())->last()[0];
        $body = $req->body();
        $this->assertSame(['letters'], json_decode($body, true)['modules']);
        $this->assertSame(
            ApiWebhooks::signature($client->fresh()->webhook_secret, $req->header('X-Sisinden-Timestamp')[0], $body),
            $req->header('X-Sisinden-Signature')[0]
        );

        // Perubahan berikutnya dalam 30 detik digabung dan ditunda, tidak dikirim langsung.
        $this->surat();
        ApiWebhooks::flush();
        $this->surat();
        ApiWebhooks::flush();
        $this->assertSame(1, ApiWebhookDelivery::where('api_client_id', $client->id)->where('status', 'pending')->count());
    }

    public function test_webhook_url_must_not_target_this_server(): void
    {
        $this->assertNotNull(ApiWebhooks::urlProblem('https://127.0.0.1:3000/send-message'));
        $this->assertNotNull(ApiWebhooks::urlProblem('https://localhost/x'));
        $this->assertNotNull(ApiWebhooks::urlProblem('ftp://arsip.example.test'));
        $this->assertNull(ApiWebhooks::urlProblem('https://arsip.example.test/hook'));
        foreach (['https://localhost./x', 'https://[::1]/x', 'https://[::ffff:127.0.0.1]/x', 'https://192.168.1.3:5555/x', 'https://10.0.0.5/x', 'https://[fd00::1]/x'] as $url) {
            $this->assertNotNull(ApiWebhooks::urlProblem($url), $url);
        }
        $this->assertNull(ApiWebhooks::urlProblem('https://8.8.8.8/x'));

        // LAN boleh hanya bila didaftarkan; server sendiri tetap ditolak.
        config(['services.api_webhook.lan_hosts' => ['192.168.1.3', '127.0.0.1']]);
        $this->assertNull(ApiWebhooks::urlProblem('https://192.168.1.3/x'));
        $this->assertNotNull(ApiWebhooks::urlProblem('https://192.168.1.4/x'));
        $this->assertNotNull(ApiWebhooks::urlProblem('https://127.0.0.1/x'));
    }
}
