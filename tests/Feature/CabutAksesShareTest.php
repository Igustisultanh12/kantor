<?php

namespace Tests\Feature;

use App\Models\BackupShare;
use App\Models\BackupShareAccessLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Admin mencabut akses folder berbagi: sesi langsung putus, tidak bisa masuk lagi, alasan dikirim ke WhatsApp. */
class CabutAksesShareTest extends TestCase
{
    use SecuritySchema;

    private BackupShare $share;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('pcs', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id'); $t->string('pc_name'); $t->string('hardware_id')->nullable();
            $t->unsignedBigInteger('current_usage')->default(0); $t->unsignedBigInteger('max_quota')->default(0); $t->timestamps();
        });
        Schema::create('backups', function (Blueprint $t) {
            $t->id(); $t->foreignId('pc_id'); $t->unsignedBigInteger('parent_id')->nullable(); $t->string('file_name'); $t->string('file_path')->nullable();
            $t->unsignedBigInteger('file_size')->default(0); $t->string('file_type')->nullable(); $t->boolean('is_folder')->default(false); $t->timestamps();
        });
        BackupShare::ensureSchema();
        BackupShareAccessLog::ensureSchema();
        (require database_path('migrations/2026_09_15_000002_add_whatsapp_and_duration_to_backup_shares.php'))->up();
        (require database_path('migrations/2026_09_15_000003_add_guest_expires_at_to_backup_shares.php'))->up();
        (require database_path('migrations/2026_12_30_110000_add_revocation_to_backup_share_access_logs_table.php'))->up();

        $pemilik = $this->makeUser();
        $pc = DB::table('pcs')->insertGetId(['user_id' => $pemilik->id, 'pc_name' => 'PC-UJI']);
        DB::table('backups')->insert(['id' => 5, 'pc_id' => $pc, 'file_name' => 'a.pdf', 'file_path' => 'tidak-ada.pdf']);
        $this->share = BackupShare::create(['pc_id' => $pc, 'share_token' => 'tokenuji', 'pin' => '1234', 'is_active' => true,
            'allow_guest' => true, 'guest_duration_hours' => 24, 'created_by' => $pemilik->id, 'share_name' => 'Folder Uji']);
    }

    private function masukTamu(array $ganti = [])
    {
        return $this->postJson('/shared-folder/tokenuji/verify-guest', $ganti + ['pin' => '1234', 'nama' => 'Tamu Satu', 'satuan' => 'Satuan A', 'whatsapp' => '081200000001', 'nrp' => '555']);
    }

    private function pesanCabut(): array
    {
        return Http::recorded(fn ($r) => str_contains(urldecode($r->url()), 'PENCABUTAN'))->map(fn ($p) => $p[0]->data())->values()->all();
    }

    public function test_tamu_dicabut_langsung_putus_dan_diberi_tahu_lewat_wa(): void
    {
        $this->masukTamu()->assertOk();
        $this->get('/shared-folder/tokenuji/download/5')->assertStatus(404); // sesi sah, berkas uji memang tidak ada di disk
        $log = BackupShareAccessLog::sole();
        $admin = $this->makeUser(['role' => 'admin']);

        $this->actingAs($admin)->postJson("/pc-backup/share/access-logs/{$log->id}/revoke", ['alasan' => ''])->assertStatus(422);
        $this->postJson("/pc-backup/share/access-logs/{$log->id}/revoke", ['alasan' => 'Penugasan sudah selesai'])->assertOk()->assertJson(['wa' => 'terkirim']);
        $this->postJson("/pc-backup/share/access-logs/{$log->id}/revoke", ['alasan' => 'Klik kedua kali'])->assertStatus(409);
        $this->getJson('/pc-backup/share/access-logs')->assertOk()->assertJsonPath('logs.0.dicabut', true)->assertJsonPath('logs.0.alasan_cabut', 'Penugasan sudah selesai');

        $pesan = $this->pesanCabut();
        $this->assertCount(1, $pesan);
        $this->assertSame('6281200000001', $pesan[0]['number']);
        $this->assertStringContainsString('Penugasan sudah selesai', $pesan[0]['msg']);
        $this->assertStringContainsString('Folder Uji', $pesan[0]['msg']);

        // Sesi tamu yang sama (tanpa akun) langsung ditolak, termasuk bila mengisi ulang formulir dengan nomor lain.
        $this->app['auth']->guard()->logoutCurrentDevice();
        $this->app['auth']->forgetGuards();
        $sesi = ['verified_backup_share_1' => true, 'guest_backup_share_1' => ['whatsapp' => '6281200000001', 'nrp' => '555'], 'guest_backup_share_expires_at_1' => now()->addDay()->timestamp];
        $this->withSession($sesi)->get('/shared-folder/tokenuji/download/5')->assertStatus(403);
        $this->withSession($sesi)->get('/shared-folder/tamu/tokenuji')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('needsPin', true)->where('expiredMessage', fn ($m) => str_contains($m, 'Penugasan sudah selesai')));
        $this->masukTamu(['whatsapp' => '081299999999', 'nrp' => '777'])->assertStatus(403);

        // Dari perangkat lain: nomor atau NRP yang sama ditolak, orang lain tetap bisa.
        $this->flushSession();
        $this->masukTamu(['nrp' => ''])->assertStatus(403);
        $this->masukTamu(['whatsapp' => '081299999999'])->assertStatus(403);
        $this->masukTamu(['whatsapp' => '081288888888', 'nrp' => '-'])->assertOk();
    }

    public function test_personel_dicabut_lalu_dipulihkan(): void
    {
        $personel = $this->makeUser(['phone' => '081200000077']);
        $admin = $this->makeUser(['role' => 'admin']);
        $this->actingAs($personel)->postJson('/shared-folder/tokenuji/verify-pin', ['pin' => '1234'])->assertOk();
        $log = BackupShareAccessLog::sole();

        $this->actingAs($personel)->postJson("/pc-backup/share/access-logs/{$log->id}/revoke", ['alasan' => 'Coba sendiri'])->assertStatus(403);
        $this->actingAs($admin)->postJson("/pc-backup/share/access-logs/{$log->id}/revoke", ['alasan' => 'Pindah satuan'])->assertOk();
        $this->assertSame('6281200000077', $this->pesanCabut()[0]['number']);

        $this->actingAs($personel)->postJson('/shared-folder/tokenuji/verify-pin', ['pin' => '1234'])->assertStatus(403);
        $this->actingAs($personel)->postJson("/pc-backup/share/access-logs/{$log->id}/restore")->assertStatus(403);
        $this->actingAs($admin)->postJson("/pc-backup/share/access-logs/{$log->id}/restore")->assertOk();
        $this->actingAs($personel)->postJson('/shared-folder/tokenuji/verify-pin', ['pin' => '1234'])->assertOk();
    }

    public function test_sebelum_migrasi_folder_berbagi_tetap_jalan(): void
    {
        (require database_path('migrations/2026_12_30_110000_add_revocation_to_backup_share_access_logs_table.php'))->down();
        $this->masukTamu()->assertOk();
        $log = BackupShareAccessLog::sole();
        $this->actingAs($this->makeUser(['role' => 'admin']))->getJson('/pc-backup/share/access-logs')->assertOk()->assertJsonPath('logs.0.dicabut', false);
        $this->postJson("/pc-backup/share/access-logs/{$log->id}/revoke", ['alasan' => 'Penugasan selesai'])->assertStatus(503);
    }
}
