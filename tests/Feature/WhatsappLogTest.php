<?php

namespace Tests\Feature;

use App\Models\WhatsappLog;
use App\Services\WhatsappService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

class WhatsappLogTest extends TestCase
{
    use SecuritySchema;

    protected function setUp(): void
    {
        parent::setUp(); // setUpSecuritySchema() dijalankan otomatis oleh trait
        Schema::create('whatsapp_logs', function (Blueprint $t) {
            $t->id(); $t->string('phone', 32)->nullable(); $t->string('status', 16); $t->string('summary', 160)->nullable(); $t->text('body')->nullable();
            $t->string('source', 120)->nullable(); $t->string('error', 255)->nullable(); $t->boolean('essential')->default(false);
            $t->foreignId('user_id')->nullable(); $t->timestamp('created_at')->nullable();
        });
    }

    private function gateway(callable $respon): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(['127.0.0.1:3000/*' => $respon]);
    }

    public function test_pesan_terkirim_dicatat_tanpa_kode(): void
    {
        $hasil = WhatsappService::kirim('0812-3456-789', "*Kode OTP SINDEN: 482913*\nJangan bagikan kode ini.", null, true);

        $this->assertSame(WhatsappService::TERKIRIM, $hasil);
        $log = WhatsappLog::sole();
        $this->assertSame('628123456789', $log->phone);
        $this->assertSame('terkirim', $log->status);
        $this->assertSame('Kode OTP SINDEN: ••••', $log->summary);
        $this->assertStringNotContainsString('482913', json_encode($log->toArray()));
        $this->assertStringStartsWith('WhatsappLogTest:', $log->source);
        $this->assertTrue($log->essential);
    }

    public function test_gateway_mati_dicatat_gagal(): void
    {
        $this->gateway(fn () => throw new ConnectionException('cURL error 7: Failed to connect to 127.0.0.1 port 3000'));

        $this->assertFalse(WhatsappService::sendMessage('081200000009', 'Notifikasi surat'));
        $log = WhatsappLog::sole();
        $this->assertSame('gagal', $log->status);
        $this->assertStringContainsString('tidak berjalan', $log->error);
    }

    public function test_gateway_503_dicatat_gagal_dan_500_tidak_pasti(): void
    {
        $this->gateway(fn () => Http::response('Sesi tidak ada', 503));
        WhatsappService::kirim('081200000009', 'Halo');
        $this->gateway(fn () => Http::response('Error', 500));
        WhatsappService::kirim('081200000009', 'Halo');

        $this->assertSame(['gagal', 'tidak_pasti'], WhatsappLog::orderBy('id')->pluck('status')->all());
        $this->assertStringContainsString('HTTP 503', WhatsappLog::orderBy('id')->first()->error);
    }

    public function test_isi_pesan_di_alamat_error_tidak_tersimpan(): void
    {
        $this->gateway(fn () => throw new ConnectionException('cURL error 35: SSL glitch (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for http://127.0.0.1:3000/send?number=628&msg=%2AKODE%20OTP%3A%20482913'));
        WhatsappService::kirim('081200000009', 'Kode OTP: 482913');
        $this->gateway(fn () => Http::response(['status' => 'error', 'ok' => false, 'message' => 'Nomor 62812 tidak terdaftar di WhatsApp.'], 404));
        WhatsappService::kirim('081200000009', 'Halo');

        [$a, $b] = WhatsappLog::orderBy('id')->get();
        $this->assertSame('cURL error 35: SSL glitch', $a->error);
        $this->assertSame('gagal', $b->status);
        $this->assertSame('Gateway HTTP 404: Nomor 62812 tidak terdaftar di WhatsApp.', $b->error);
        $this->assertSame('x msg=[disembunyikan]', WhatsappLog::bersihkanError('x msg=%2A482913'));
    }

    public function test_token_aktivasi_disamarkan_di_ringkasan(): void
    {
        $this->assertSame('Token: ••••', WhatsappLog::ringkas("*Token: AB12CD*\nlanjut"));
        $this->assertSame('AKTIVASI AKSES SI SINDEN', WhatsappLog::ringkas("*AKTIVASI AKSES SI SINDEN*\n\nMohon izin"));
    }

    public function test_kode_rahasia_di_isi_pesan_disamarkan(): void
    {
        $kasus = [
            "Kode OTP verifikasi masuk Anda adalah:\n*482913*\n\nKode ini berlaku selama 5 menit." => '482913',
            "Kode OTP Anda: *482913*\n\nBerlaku 5 menit" => '482913',
            "Pengajuan akses disetujui.\n\nKODE AKSES: *482913*\nBerlaku: 30 Menit." => '482913',
            "SINDEN - Kode Verifikasi\n\nKode untuk meminta akses ke penyimpanan *PC-1*:\n\n*482913*" => '482913',
            "- NRP: *12345/P*\n- Token: *ABCDEF*\n\nSilakan" => 'ABCDEF',
            "Tautan Akses :\nhttps://x.test/s/aBcDeFgHiJkLmNoPqRsTuVwXyZaBcDeF\n\nTerima" => 'aBcDeFgH',
            "Buka https://zoom.test/j/1?pwd=RaHaSia1 ya" => 'RaHaSia1',
        ];
        foreach ($kasus as $pesan => $rahasia) {
            $isi = WhatsappLog::samarkanIsi($pesan);
            $this->assertStringNotContainsString($rahasia, $isi);
            $this->assertStringContainsString('••••', $isi);
        }

        $biasa = "*PERMINTAAN PAS FOTO SKHPP*\n\nYth. *Budi*\nhttps://sisinden.my.id/signature-requests\nPetugas tidak pernah meminta kata sandi atau kode OTP.";
        $this->assertSame($biasa, WhatsappLog::samarkanIsi($biasa));
    }

    public function test_rincian_menampilkan_nama_dan_isi_khusus_admin(): void
    {
        $admin = $this->makeUser(['role' => 'admin']);
        $this->makeUser(['name' => 'Budi Santoso', 'pangkat' => 'Serka', 'phone' => '+62 812-0000-0001']);
        WhatsappService::kirim('081200000001', "*Halo*\nKode OTP Anda: *482913*");
        $log = WhatsappLog::sole();

        $this->assertStringNotContainsString('Halo', $log->getRawOriginal('body')); // terenkripsi di database
        $this->actingAs($this->makeUser(['role' => 'staf']))->get('/whatsapp-logs/nomor?phone=6281200000001')->assertStatus(403);
        $this->actingAs($admin)->getJson('/whatsapp-logs/nomor?phone=6281200000001')->assertOk()
            ->assertJsonPath('pesan.0.isi', "*Halo*\nKode OTP Anda: *••••*")
            ->assertJsonPath('penerima', [['nama' => 'Serka Budi Santoso', 'sebagai' => 'Pengguna SINDEN']]);
    }

    public function test_log_tetap_tercatat_sebelum_migrasi_kolom_isi(): void
    {
        Schema::table('whatsapp_logs', fn (Blueprint $t) => $t->dropColumn('body'));
        WhatsappService::kirim('081200000001', 'Halo');

        $this->actingAs($this->makeUser(['role' => 'admin']))->getJson('/whatsapp-logs/nomor?phone=6281200000001')->assertOk()
            ->assertJsonPath('pesan.0.summary', 'Halo')->assertJsonPath('pesan.0.isi', null);
    }

    public function test_daftar_dikelompokkan_per_nomor(): void
    {
        WhatsappService::kirim('081200000001', 'Pertama');
        WhatsappService::kirim('081200000002', 'Nomor lain');
        WhatsappService::kirim('+62 812-0000-0001', 'Kedua');
        WhatsappService::kirim('', 'Tanpa tujuan');
        $this->gateway(fn () => Http::response('x', 503));
        WhatsappService::kirim('081200000001', 'Ketiga');

        $this->actingAs($this->makeUser(['role' => 'staf']))->getJson('/whatsapp-logs/nomor?phone=6281200000001')->assertStatus(403);
        $this->actingAs($this->makeUser(['role' => 'admin']))->get('/whatsapp-logs')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('logs.total', 3)
                ->where('logs.data.0.phone', '6281200000001')->where('logs.data.0.jumlah', 3)->where('logs.data.0.gagal', 1)
                ->where('logs.data.0.terakhir.summary', 'Ketiga')
                ->where('logs.data.1.phone', null)->where('logs.data.2.jumlah', 1));

        $this->getJson('/whatsapp-logs/nomor?phone=6281200000001')->assertOk()->assertJsonCount(3, 'pesan')->assertJsonPath('pesan.0.summary', 'Ketiga');
        $this->getJson('/whatsapp-logs/nomor?phone=6281200000001&status=gagal')->assertOk()->assertJsonCount(1, 'pesan');
        $this->getJson('/whatsapp-logs/nomor?phone=')->assertOk()->assertJsonCount(1, 'pesan')->assertJsonPath('pesan.0.summary', 'Tanpa tujuan');
    }

    public function test_cari_lewat_nama_penerima(): void
    {
        $admin = $this->makeUser(['role' => 'admin']);
        $this->makeUser(['name' => 'Budi Santoso', 'pangkat' => 'Serka', 'phone' => '0812-0000-0001']);
        $this->makeUser(['name' => 'Budi Lain', 'pangkat' => 'Kopda', 'phone' => '081200000002']);
        Schema::create('skhpp_photo_requests', function (Blueprint $t) {
            $t->id(); $t->string('nama'); $t->text('no_wa')->nullable(); $t->timestamps();
        });
        \Illuminate\Support\Facades\DB::table('skhpp_photo_requests')->insert(['nama' => 'Siti Pemohon', 'no_wa' => encrypt('081200000003', false)]);
        foreach (['081200000001', '081200000002', '081200000003', '081200000004'] as $n) {
            WhatsappService::kirim($n, 'Pesan uji');
        }

        $this->actingAs($admin);
        foreach (['santoso' => ['6281200000001'], 'Serka Budi' => ['6281200000001'], 'budi' => ['6281200000002', '6281200000001'], 'siti' => ['6281200000003'], 'tidak ada' => []] as $cari => $nomor) {
            $this->get('/whatsapp-logs?search=' . urlencode($cari))->assertOk()
                ->assertInertia(fn (Assert $p) => $p->where('logs.data', fn ($d) => collect($d)->pluck('phone')->all() === $nomor)
                    ->where('counts.terkirim', count($nomor)));
        }
        $this->getJson('/whatsapp-logs/nomor?phone=6281200000001&search=santoso')->assertOk()->assertJsonCount(1, 'pesan');
    }

    public function test_asal_dari_closure_tidak_berisi_kode(): void
    {
        $f = unserialize(serialize(new \Laravel\SerializableClosure\SerializableClosure(static function () {
            // komentar/di dalam closure
            \App\Services\WhatsappService::kirim('081200000001', 'Halo');
        })))->getClosure();
        $f();

        $this->assertSame('WhatsappLogTest', WhatsappLog::sole()->source);
        $this->assertSame('Proses latar belakang', (new WhatsappLog(['source' => 'Hanya kolom WA: pemohon \\App\\Models']))->asal());
        $this->assertSame('GembokOtp:48', (new WhatsappLog(['source' => 'GembokOtp:48']))->asal());
    }

    public function test_impor_dari_laravel_log_aman_diulang(): void
    {
        $dir = storage_path('framework/testing/wa-log-' . uniqid());
        @mkdir($dir, 0777, true);
        $this->app->useStoragePath($dir);
        @mkdir($dir . '/logs', 0777, true);
        $kemarin = now()->subDay()->format('Y-m-d H:i:s');
        $lama = now()->subDays(200)->format('Y-m-d H:i:s');
        file_put_contents($dir . '/logs/laravel.log', implode("\n", [
            "[{$kemarin}] production.INFO: WA Terkirim ke: 6281234567890",
            "[{$kemarin}] production.ERROR: Koneksi ke Server WA Gagal: cURL error 7: Failed to connect",
            "[{$kemarin}] production.ERROR: Koneksi ke Server WA Gagal: cURL error 28: Operation timed out",
            "[{$kemarin}] production.ERROR: Server WA Port 3000 merespon gagal: {\"error\":\"no session\"}",
            "[{$kemarin}] production.INFO: Pesan lain yang tidak terkait",
            "[{$lama}] production.INFO: WA Terkirim ke: 6280000000000",
        ]));

        $this->artisan('wa-log:impor')->assertSuccessful();
        $this->assertSame(0, WhatsappLog::count()); // tanpa --simpan hanya pratinjau

        $this->artisan('wa-log:impor --simpan')->assertSuccessful();
        $this->artisan('wa-log:impor --simpan')->assertSuccessful();

        $this->assertSame(['terkirim', 'gagal', 'tidak_pasti', 'gagal'], WhatsappLog::orderBy('id')->pluck('status')->all());
        $this->assertSame('6281234567890', WhatsappLog::orderBy('id')->first()->phone);

        array_map('unlink', glob($dir . '/logs/*'));
        @rmdir($dir . '/logs');
        @rmdir($dir);
    }

    public function test_halaman_log_khusus_admin(): void
    {
        WhatsappService::kirim('081200000001', 'Pesan uji');
        $this->gateway(fn () => Http::response('x', 503));
        WhatsappService::kirim('081200000002', 'Pesan uji 2');

        $this->actingAs($this->makeUser(['role' => 'staf']))->get('/whatsapp-logs')->assertStatus(403);

        $this->actingAs($this->makeUser(['role' => 'admin']))->get('/whatsapp-logs?status=gagal')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('WhatsappLogs/Index')
                ->where('counts.terkirim', 1)->where('counts.gagal', 1)
                ->has('logs.data', 1)->where('logs.data.0.phone', '6281200000002'));
    }
}
