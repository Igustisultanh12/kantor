<?php

namespace Tests\Feature;

use App\Models\PusatDokumen;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Pusat Dokumen: format dokumen yang diunggah petugas dan diunduh semua personel. */
class PusatDokumenTest extends TestCase
{
    use SecuritySchema;

    private const DOCX = "PK\x03\x04 isi docx";

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_16_100000_create_pusat_dokumen_table.php'))->up();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function berkas(string $nama = 'SOAL SC NIKAH.docx', string $isi = self::DOCX): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nama, $isi);
    }

    private function unggah($user, ?UploadedFile $berkas = null, string $kategori = 'Soal SC')
    {
        return $this->actingAs($user)->postJson('/pusat-dokumen', ['kategori' => $kategori, 'berkas' => $berkas ?? $this->berkas()]);
    }

    public function test_tamu_tidak_bisa_membuka_atau_mengunduh(): void
    {
        $this->unggah($this->makeUser())->assertCreated();
        auth()->logout();
        $this->get('/pusat-dokumen')->assertRedirectContains('/login');
        $this->get('/pusat-dokumen/1/unduh')->assertRedirectContains('/login');
    }

    public function test_unggahan_disimpan_privat_dan_judul_diambil_dari_nama_berkas(): void
    {
        $this->unggah($u = $this->makeUser())->assertCreated();
        $d = PusatDokumen::firstOrFail();
        $this->assertSame(['SOAL SC NIKAH', 'Soal SC', 'docx', $u->id], [$d->judul, $d->kategori, $d->ekstensi, $d->user_id]);
        Storage::disk('local')->assertExists($d->path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_anggota_sintel_bisa_mengunduh_tetapi_tidak_bisa_mengunggah(): void
    {
        $this->unggah($this->makeUser())->assertCreated();
        $sintel = $this->makeUser(['role' => 'anggotasintel']);
        $this->actingAs($sintel)->get('/pusat-dokumen')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('PusatDokumen/Index', false)->where('bolehUnggah', false)->has('dokumen', 1)
            ->where('dokumen.0.boleh_ubah', false)->missing('dokumen.0.path'));
        $r = $this->actingAs($sintel)->get('/pusat-dokumen/1/unduh')->assertOk()->assertDownload('SOAL SC NIKAH.docx');
        $this->assertSame(self::DOCX, $r->streamedContent());
        $this->unggah($sintel, $this->berkas('LAIN.docx'))->assertForbidden();
    }

    public function test_jenis_berkas_selain_dokumen_ditolak(): void
    {
        $u = $this->makeUser();
        $this->unggah($u, $this->berkas('shell.php', '<?php echo 1;'))->assertJsonValidationErrors('berkas');
        $this->unggah($u, $this->berkas('samaran.docx', '<?php echo 1;'))->assertJsonValidationErrors('berkas');
        $this->assertSame(0, PusatDokumen::count());
    }

    public function test_nama_yang_sama_dalam_satu_kategori_ditolak(): void
    {
        $u = $this->makeUser();
        $this->unggah($u)->assertCreated();
        $this->unggah($u)->assertJsonValidationErrors('judul');
        $this->unggah($u, null, 'RH SC')->assertCreated();
    }

    public function test_pengunggah_bisa_mengganti_berkas_dan_berkas_lama_dihapus(): void
    {
        $this->unggah($u = $this->makeUser());
        $lama = PusatDokumen::first()->path;
        $this->actingAs($u)->postJson('/pusat-dokumen/1', [
            'judul' => 'Soal 1/2: nikah', 'kategori' => 'Soal SC', 'berkas' => $this->berkas('baru.pdf', '%PDF-1.7 baru'),
        ])->assertOk();
        $d = PusatDokumen::first();
        $this->assertSame('pdf', $d->ekstensi);
        Storage::disk('local')->assertMissing($lama);
        Storage::disk('local')->assertExists($d->path);
        // Garis miring & titik dua di judul tidak boleh menggagalkan unduhan.
        $this->get('/pusat-dokumen/1/unduh')->assertOk()->assertDownload('Soal 1-2- nikah.pdf');
    }

    public function test_hanya_pengunggah_atau_admin_yang_bisa_mengubah_dan_menghapus(): void
    {
        $this->unggah($this->makeUser());
        $path = PusatDokumen::first()->path;
        $lain = $this->makeUser();
        $this->actingAs($lain)->postJson('/pusat-dokumen/1', ['judul' => 'X', 'kategori' => 'Y'])->assertForbidden();
        $this->actingAs($lain)->deleteJson('/pusat-dokumen/1')->assertForbidden();
        $this->actingAs($this->makeUser(['role' => 'admin']))->deleteJson('/pusat-dokumen/1')->assertOk();
        $this->assertSame(0, PusatDokumen::count());
        Storage::disk('local')->assertMissing($path);
    }
}
