<?php

namespace Tests\Feature\Security;

use App\Casts\Rahasia;
use App\Models\BackupShare;
use App\Models\Skhpp;
use App\Models\SoldierViolation;
use App\Models\User;
use App\Services\FileSecurityService;
use App\Support\BerkasRahasia;
use App\Support\PemilikNomorWa;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Berkas sensitif & data pribadi tersimpan terenkripsi, tanpa mengubah cara kerjanya. */
class EnkripsiTest extends TestCase
{
    use SecuritySchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        Schema::create('soldier_violations', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('nrp')->index(); $t->string('rank')->nullable(); $t->string('position')->nullable();
            $t->string('unit')->nullable(); $t->text('case_description'); $t->date('incident_date')->nullable();
            $t->text('case_development')->nullable(); $t->string('status')->nullable(); $t->text('lampiran_berkas')->nullable();
            $t->text('dokumen_putusan')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('personnels', function (Blueprint $t) {
            $t->id(); $t->string('pangkat')->nullable(); $t->string('name'); $t->string('phone')->index(); $t->date('birth_date'); $t->timestamps();
        });
        Schema::create('signature_requests', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id'); $t->string('subject')->nullable(); $t->string('file_path')->nullable(); $t->string('status')->nullable(); $t->timestamps();
        });
    }

    private function mentah(string $tabel, string $kolom, int $id): mixed
    {
        return DB::table($tabel)->where('id', $id)->value($kolom);
    }

    // ------------------------------------------------------------------ berkas

    public function test_berkas_baru_terenkripsi_dan_terbaca_utuh(): void
    {
        $isi = "%PDF-1.4\n" . random_bytes(200000);
        $path = BerkasRahasia::simpan(UploadedFile::fake()->createWithContent('a.pdf', $isi), 'pelanggaran/putusan', 'a.pdf');

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([$path], Storage::disk('local')->allFiles(), 'tidak ada sisa berkas sementara');
        $this->assertTrue(FileSecurityService::isEncrypted(Storage::disk('local')->path($path)));
        $this->assertStringNotContainsString('%PDF', Storage::disk('local')->get($path));
        $this->assertSame($isi, BerkasRahasia::isi($path));
        $this->assertSame($isi, $this->actingAs($this->makeUser())->get(BerkasRahasia::url($path))->assertOk()->streamedContent());
    }

    public function test_hak_akses_per_jenis_berkas(): void
    {
        $berkas = ['receipts/a.jpg', 'receipts_technical_unit/a.jpg', 'ibu_beti_receipts/a.jpg', 'submissions/1/sc/a.pdf', 'generated_rh/a.pdf',
            'stamped/a.pdf', 'settings/a.png', 'signatures/komandan_ttd.png', 'signature_reqs/a.pdf'];
        foreach ($berkas as $p) {
            Storage::disk('public')->put($p, 'rahasia');
        }
        $staf = $this->makeUser();
        $admin = $this->makeUser(['role' => 'admin']);
        foreach ($berkas as $p) {
            auth()->logout();
            $this->get('/berkas?p=' . urlencode($p))->assertRedirect(); // tamu
            $this->actingAs($staf)->get('/berkas?p=' . urlencode($p))->assertForbidden();
            $this->actingAs($admin)->get('/berkas?p=' . urlencode($p))->assertOk();
        }

        // Pengaju melihat dokumennya sendiri; pemegang akses kas melihat kuitansi.
        DB::table('signature_requests')->insert(['user_id' => $staf->id, 'file_path' => 'signature_reqs/a.pdf']);
        $this->actingAs($staf)->get('/berkas?p=signature_reqs/a.pdf')->assertOk();
        $this->actingAs($this->makeUser(['can_access_cash' => true]))->get('/berkas?p=receipts/a.jpg')->assertOk();
    }

    public function test_rute_berkas_tidak_bisa_keluar_folder(): void
    {
        Storage::disk('local')->put('archives/surat.pdf', 'x');
        Storage::disk('public')->put('avatars/a.png', 'x');
        $this->actingAs($this->makeUser(['role' => 'admin']));
        foreach (['archives/surat.pdf', 'avatars/a.png', 'receipts/../archives/surat.pdf', '/receipts/a.jpg', 'receipts\\..\\archives\\surat.pdf', 'receipts', ''] as $p) {
            $this->get('/berkas?p=' . urlencode($p))->assertForbidden();
        }
    }

    public function test_tautan_android_tanpa_login_tetapi_bertanda_tangan(): void
    {
        $path = BerkasRahasia::simpan(UploadedFile::fake()->image('s.jpg'), 'receipts');
        $url = BerkasRahasia::urlTertanda($path);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get(str_replace('receipts', 'signatures', $url))->assertForbidden();
        $this->get('/api/mobile/berkas?p=' . urlencode($path))->assertForbidden();
        $this->travel(4)->hours();
        $this->get($url)->assertForbidden();
    }

    public function test_perintah_berkas_pratinjau_lalu_simpan_dan_aman_diulang(): void
    {
        $isi = random_bytes(150000);
        Storage::disk('public')->put('receipts/lama.jpg', $isi);
        Storage::disk('public')->put('signatures/komandan_ttd.png', 'ttd');
        Storage::disk('public')->put('avatars/foto.png', 'avatar');

        $this->artisan('berkas:enkripsi')->assertSuccessful();
        Storage::disk('public')->assertExists('receipts/lama.jpg');
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->artisan('berkas:enkripsi --simpan')->assertSuccessful();
        $this->assertSame(['avatars/foto.png'], Storage::disk('public')->allFiles());
        $this->assertSame($isi, BerkasRahasia::isi('receipts/lama.jpg'));
        $this->artisan('berkas:enkripsi --simpan')->assertSuccessful();

        // Isi berbeda di kedua tempat: jangan pilih sendiri, jangan hapus.
        Storage::disk('public')->put('receipts/lama.jpg', 'versi lain');
        $this->artisan('berkas:enkripsi --simpan')->assertFailed();
        $this->assertSame('versi lain', Storage::disk('public')->get('receipts/lama.jpg'));
        $this->assertSame($isi, BerkasRahasia::isi('receipts/lama.jpg'));
    }

    public function test_stempel_dan_tte_tidak_meninggalkan_berkas_polos(): void
    {
        Schema::create('stamp_logs', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id'); $t->string('subject'); $t->string('file_path'); $t->float('x'); $t->float('y'); $t->integer('page'); $t->boolean('is_manual'); $t->timestamps();
        });
        if (!Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $t) { $t->id(); $t->string('key'); $t->text('value')->nullable(); $t->timestamps(); });
        }
        DB::table('settings')->insert(['key' => 'commander_stamp', 'value' => BerkasRahasia::simpan(UploadedFile::fake()->image('stempel.png', 20, 20), 'settings')]);
        $pdf = new \setasign\Fpdi\Fpdi();
        $pdf->AddPage();
        $isiPdf = $pdf->Output('S');
        $sebelum = glob(storage_path('app/temp_dec/*')) ?: [];

        $this->actingAs($this->makeUser(['role' => 'komandan']))->patch('/otoritas-stempel/eksekusi', [
            'subject' => 'Uji', 'x' => 0.1, 'y' => 0.1, 'width' => 0.2, 'target_page' => 1,
            'pdf_file' => UploadedFile::fake()->createWithContent('a.pdf', $isiPdf),
        ])->assertSessionHas('success');

        $hasil = DB::table('stamp_logs')->value('file_path');
        $this->assertStringStartsWith('%PDF', BerkasRahasia::isi($hasil));
        $this->assertStringContainsString('/Image', BerkasRahasia::isi($hasil), 'gambar stempel tertempel');
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame($sebelum, glob(storage_path('app/temp_dec/*')) ?: []);
    }

    public function test_nama_berkas_sepanjang_batas_server(): void
    {
        $path = 'signature_reqs/' . str_repeat('signed_1770785391_', 13) . 'signed_1770783204.pdf';
        $this->assertSame(255, strlen(basename($path)));
        Storage::disk('public')->put($path, 'isi dokumen');
        $this->artisan('berkas:enkripsi --simpan')->assertSuccessful();
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame('isi dokumen', BerkasRahasia::polos($path, fn ($p) => file_get_contents($p)));
    }

    public function test_hapus_membersihkan_kedua_tempat(): void
    {
        Storage::disk('public')->put('receipts/a.jpg', 'x');
        Storage::disk('public')->put('avatars/a.jpg', 'x');
        $baru = BerkasRahasia::simpan(UploadedFile::fake()->image('b.jpg'), 'receipts');
        BerkasRahasia::hapus(['receipts/a.jpg', $baru, null, '', 'avatars/a.jpg']);
        $this->assertSame(['avatars/a.jpg'], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    // ------------------------------------------------------------------ data

    public function test_data_pengguna_terenkripsi_di_database_tetapi_terbaca_biasa(): void
    {
        $u = $this->makeUser(['phone' => '081234567890', 'birth_date' => '1990-05-07', 'activation_token' => 'SINDEN-ABC123', 'reset_token' => 'XYZ123']);
        foreach (['phone', 'birth_date', 'activation_token', 'reset_token'] as $k) {
            $this->assertTrue(Rahasia::terkunci($this->mentah('users', $k, $u->id)), $k);
        }
        $u = $u->fresh();
        $this->assertSame('081234567890', $u->phone);
        $this->assertSame('1990-05-07', $u->toArray()['birth_date']);

        // Menyimpan nilai yang sama tidak dianggap perubahan; "0812" dan "812" berbeda.
        $u->fill(['phone' => '081234567890', 'birth_date' => '1990-05-07']);
        $this->assertFalse($u->isDirty());
        $this->assertTrue($u->fill(['phone' => '81234567890'])->isDirty('phone'));
        $u->update(['phone' => null]);
        $this->assertNull($this->mentah('users', 'phone', $u->id));
    }

    public function test_identitas_pengguna_terenkripsi_dan_semua_pencarian_tetap_jalan(): void
    {
        $budi = $this->makeUser(['name' => 'budi Santoso', 'pangkat' => 'Serda', 'nrp' => '22608/P', 'email' => 'budi@uji.id', 'google_email' => 'b@g.id']);
        $andi = $this->makeUser(['name' => 'Andi', 'pangkat' => 'Letda', 'nrp' => '11111', 'email' => 'andi@uji.id']);
        $citra = $this->makeUser(['name' => 'CITRA', 'pangkat' => null, 'nrp' => null, 'email' => 'citra@uji.id']);
        foreach (['name', 'pangkat', 'nrp', 'email', 'google_email'] as $k) {
            $this->assertTrue(Rahasia::terkunci($this->mentah('users', $k, $budi->id)), $k);
        }
        // Baris lama yang belum dikonversi ikut terbaca.
        DB::table('users')->where('id', $andi->id)->update(['name' => 'Andi', 'nrp' => '11111']);

        $id = fn ($q) => $q->pluck('id')->all();
        $this->assertSame([$andi->id, $budi->id, $citra->id], $id(User::orderBy('name')));
        $this->assertSame([$citra->id, $budi->id, $andi->id], $id(User::orderByDesc('name')));
        $this->assertSame([$budi->id], $id(User::where('email', 'BUDI@uji.id')));
        $this->assertSame([$budi->id], $id(User::where(['email' => 'budi@uji.id', 'nrp' => '22608/p'])));
        $this->assertSame([$budi->id], $id(User::where('name', 'like', '%SANTO%')));
        $this->assertSame([$andi->id], $id(User::where('name', 'like', 'an_i')));
        $this->assertSame([], $id(User::where('name', 'like', '%\\%%')), 'tanda % yang di-escape adalah huruf biasa');
        $this->assertSame([$budi->id, $andi->id], $id(User::where('nrp', '22608/P')->orWhere('nrp', '11111')->orderBy('id')));
        $this->assertSame([$budi->id], $id(User::where('nrp', '!=', '11111')), 'yang kosong tidak ikut, seperti MySQL');
        $this->assertSame([$citra->id], $id(User::where('nrp', null)));
        $this->assertSame([$budi->id], $id(User::whereIn('nrp', ['22608/P', 'x'])));
        $this->assertSame([], $id(User::where('is_active', true)->where('email', 'tidak@ada')));
        $this->assertSame('budi Santoso', User::where('email', 'budi@uji.id')->value('name'));
        $this->assertSame(['Andi', 'budi Santoso', 'CITRA'], User::orderBy('name')->pluck('name')->all());

        // unique / exists
        $gagal = fn ($aturan, $n) => validator(['k' => $n], ['k' => $aturan])->fails();
        $this->assertTrue($gagal('unique:users,nrp', '22608/P'));
        $this->assertFalse($gagal("unique:users,nrp,{$budi->id}", '22608/P'));
        $this->assertTrue($gagal(\Illuminate\Validation\Rule::unique(User::class, 'email')->ignore($andi->id), 'budi@uji.id'));
        $this->assertFalse($gagal('exists:users,email', 'andi@uji.id'));
        $this->assertTrue($gagal('exists:users,email', 'x@uji.id'));
        $this->assertFalse($gagal('exists:users,id', $budi->id));
    }

    public function test_masuk_dengan_email_atau_nrp_terenkripsi(): void
    {
        $sandi = \Illuminate\Support\Facades\Hash::make('KataSandi#2026');
        $budi = $this->makeUser(['nrp' => '22608/P', 'email' => 'budi@uji.id', 'password' => $sandi]);
        $this->makeUser(['nrp' => '11111', 'email' => 'andi@uji.id', 'password' => $sandi]);
        foreach ([['email', 'budi@uji.id'], ['nrp', '22608/P']] as [$k, $v]) {
            $this->assertTrue(\Illuminate\Support\Facades\Auth::attempt([$k => $v, 'password' => 'KataSandi#2026']));
            $this->assertSame($budi->id, auth()->id());
            auth()->logout();
            $this->assertFalse(\Illuminate\Support\Facades\Auth::attempt([$k => $v, 'password' => 'salah']));
        }
        $this->assertFalse(\Illuminate\Support\Facades\Auth::attempt(['nrp' => 'tidak-ada', 'password' => 'KataSandi#2026']));

        // Aturan halaman login (LoginRequest) apa adanya.
        foreach (['budi@uji.id', '22608/P'] as $isian) {
            $r = \App\Http\Requests\Auth\LoginRequest::create('/login', 'POST', ['email' => $isian, 'password' => 'KataSandi#2026']);
            $r->authenticate();
            $this->assertSame($budi->id, auth()->id());
            auth()->logout();
        }
    }

    public function test_migrasi_identitas_pengguna_bolak_balik(): void
    {
        $id = $this->makeUser(['email' => 'budi@uji.id', 'nrp' => '22608/P'])->id;
        $this->artisan('data:enkripsi --balik --simpan')->assertSuccessful();
        (require database_path('migrations/2026_12_30_120000_widen_columns_for_encryption.php'))->up();
        $m = require database_path('migrations/2026_12_30_130000_widen_user_identity_columns.php');
        $m->up();
        $m->up();
        $this->assertSame('budi@uji.id', $this->mentah('users', 'email', $id));
        $this->artisan('data:enkripsi --simpan')->assertSuccessful();
        $this->assertSame($id, User::where('email', 'budi@uji.id')->value('id'));
        try {
            $m->down();
            $this->fail('down harus menolak selama data terenkripsi');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('--balik', $e->getMessage());
        }
        $this->artisan('data:enkripsi --balik --simpan')->assertSuccessful();
        $m->down();
        $this->assertSame('22608/P', $this->mentah('users', 'nrp', $id));
    }

    public function test_aktivasi_akun_dengan_token_terenkripsi_maupun_lama(): void
    {
        $data = ['password' => 'KataSandi#2026', 'password_confirmation' => 'KataSandi#2026'];
        $a = $this->makeUser(['nrp' => 'A1', 'activation_token' => 'SINDEN-ABC123', 'is_active' => false]);
        $b = $this->makeUser(['nrp' => 'B1', 'is_active' => false]);
        DB::table('users')->where('id', $b->id)->update(['activation_token' => 'SINDEN-LAMA11']);

        $this->post('/aktivasi', $data + ['nrp' => 'B1', 'token' => 'SINDEN-ABC123'])->assertSessionHasErrors('token');
        $this->post('/aktivasi', $data + ['nrp' => 'A1', 'token' => 'SINDEN-ABC123'])->assertSessionHasNoErrors();
        $this->post('/aktivasi', $data + ['nrp' => 'B1', 'token' => 'SINDEN-LAMA11'])->assertSessionHasNoErrors();
        $this->assertTrue($a->fresh()->is_active && $b->fresh()->is_active);
        $this->assertNull($a->fresh()->activation_token);
    }

    public function test_nomor_wa_kembar_ditolak_walau_ditulis_berbeda(): void
    {
        $a = $this->makeUser(['phone' => '081234567890']);
        $cek = fn ($n, $kecuali = null) => validator(['phone' => $n], ['phone' => [User::nomorBelumDipakai($kecuali)]])->fails();
        $this->assertTrue($cek('081234567890'));
        $this->assertTrue($cek('+62 812-3456-7890'));
        $this->assertFalse($cek('081234567891'));
        $this->assertFalse($cek('081234567890', $a->id));
    }

    public function test_pin_folder_berbagi(): void
    {
        $s = new BackupShare(['pin' => '012345']);
        $this->assertTrue(Rahasia::terkunci($s->getAttributes()['pin']));
        $this->assertTrue($s->verifyPin(' 012345 '));
        $this->assertFalse($s->verifyPin('12345'));
        $lama = (new BackupShare)->setRawAttributes(['pin' => '9999']);
        $this->assertTrue($lama->verifyPin('9999'));
    }

    public function test_pelanggaran_terenkripsi_dan_tetap_bisa_dicari(): void
    {
        $this->withoutExceptionHandling();
        $v = SoldierViolation::create(['name' => 'BUDI', 'nrp' => '1', 'case_description' => 'Terlambat Apel Pagi', 'case_development' => 'c', 'status' => 'PROSES', 'lampiran_berkas' => '[]']);
        SoldierViolation::create(['name' => 'ANDI', 'nrp' => '2', 'case_description' => 'Lain', 'status' => 'PROSES']);
        foreach (['case_description', 'case_development', 'lampiran_berkas'] as $k) {
            $this->assertTrue(Rahasia::terkunci($this->mentah('soldier_violations', $k, $v->id)), $k);
        }
        $this->actingAs($this->makeUser())->get('/soldier-violations?search=apel')->assertOk()
            ->assertInertia(fn ($p) => $p->has('violations.data', 1)->where('violations.data.0.case_description', 'Terlambat Apel Pagi'));
    }

    public function test_pemilik_nomor_dan_ucapan_ulang_tahun(): void
    {
        $this->travelTo('2026-05-07 08:00:00');
        $this->makeUser(['name' => 'Budi', 'pangkat' => 'Serda', 'phone' => '0812-3456 7890', 'birth_date' => '1990-05-07']);
        $this->makeUser(['name' => 'Andi', 'phone' => '081111111111', 'birth_date' => '1990-07-05']);
        $this->assertSame('Serda Budi', PemilikNomorWa::cari('6281234567890')[0]['nama']);
        $this->assertSame(['6281234567890'], PemilikNomorWa::nomorDari('budi'));
        \App\Models\Personnel::create(['name' => 'Citra', 'phone' => '082222222222', 'birth_date' => '1980-05-07']);

        Schema::create('ucapan_configs', function (Blueprint $t) { $t->id(); $t->string('slug'); $t->text('narasi'); $t->timestamps(); });
        $this->artisan('sinden:birthday-greeting')
            ->expectsOutputToContain('Serda Budi')->expectsOutputToContain('Citra')->doesntExpectOutputToContain('Andi')->assertSuccessful();
    }

    public function test_perintah_data_dan_migrasi_bolak_balik(): void
    {
        $id = $this->makeUser()->id;
        DB::table('users')->where('id', $id)->update(['phone' => '0811', 'birth_date' => '1991-02-03', 'updated_at' => '2020-01-01 00:00:00']);
        DB::table('personnels')->insert(['name' => 'X', 'phone' => '0822', 'birth_date' => '1980-12-31']);
        $migrasi = require database_path('migrations/2026_12_30_120000_widen_columns_for_encryption.php');

        $migrasi->up();
        $migrasi->up(); // aman diulang
        $this->assertSame('0811', $this->mentah('users', 'phone', $id));
        $this->assertSame('1991-02-03', User::find($id)->birth_date, 'data lama tetap terbaca sebelum dikonversi');

        $this->artisan('data:enkripsi')->assertSuccessful();
        $this->assertSame('0811', $this->mentah('users', 'phone', $id));

        $this->artisan('data:enkripsi --simpan')->assertSuccessful();
        $terkunci = $this->mentah('users', 'phone', $id);
        $this->assertTrue(Rahasia::terkunci($terkunci) && Rahasia::terkunci($this->mentah('personnels', 'birth_date', 1)));
        $this->assertSame('1991-02-03', User::find($id)->birth_date);
        $this->assertSame('2020-01-01 00:00:00', $this->mentah('users', 'updated_at', $id));

        $this->artisan('data:enkripsi --simpan')->assertSuccessful();
        $this->assertSame($terkunci, $this->mentah('users', 'phone', $id), 'tidak dikunci dua kali');

        try {
            $migrasi->down();
            $this->fail('down harus menolak selama data terenkripsi');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('--balik', $e->getMessage());
        }
        $this->artisan('data:enkripsi --balik --simpan')->assertSuccessful();
        $this->assertSame('0811', $this->mentah('users', 'phone', $id));
        $migrasi->down();
        $this->assertSame('1991-02-03', substr((string) $this->mentah('users', 'birth_date', $id), 0, 10));
    }

    public function test_tanggal_lahir_skhpp(): void
    {
        $s = (new Skhpp)->setRawAttributes(['nik' => '3515', 'tanggal_lahir' => '1990-05-07'], true);
        $versi = $s->versiTinjauan();
        $this->assertSame('1990-05-07', $s->tanggal_lahir->format('Y-m-d'));
        $s->fill(['nik' => '3515', 'tanggal_lahir' => '1990-05-07']);
        $this->assertFalse($s->isDirty(['nik', 'tanggal_lahir']));
        $s->syncOriginal();
        $this->assertTrue(Rahasia::terkunci($s->getRawOriginal('nik')));
        $this->assertSame($versi, $s->versiTinjauan(), 'versi tinjauan tidak berubah karena enkripsi');
        $s->makeHidden(['komandan_ttd'])->setAppends([]);
        $this->assertSame('1990-05-07', $s->toArray()['tanggal_lahir']);
    }
}
