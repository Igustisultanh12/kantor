<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Skhpp;
use App\Support\Komandan;
use App\Support\SkhppPdf;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Identitas Komandan diubah Admin lewat gembok (kata sandi + OTP WhatsApp), berlaku sesuai tanggal naskah. */
class KomandanIdentitasTest extends TestCase
{
    use SecuritySchema;

    private array $baru = ['nama' => 'Budi Santoso, S.T., M.Tr.Opsla.', 'pangkat' => 'Kolonel Laut (P)', 'nrp' => '17000/P', 'mulai' => '2026-12-01'];

    private function kodeOtpTerakhir(): string
    {
        $pesan = collect(Http::recorded())->map(fn ($r) => $r[0]->data()['msg'] ?? '')
            ->filter(fn ($m) => str_contains($m, 'UBAH IDENTITAS KOMANDAN'))->last();
        $this->assertNotNull($pesan, 'Pesan OTP tidak terkirim.');
        preg_match('/\*(\d{6})\*/', $pesan, $m);
        return $m[1];
    }

    private function bukaGembok($admin): void
    {
        $this->actingAs($admin)->postJson('/settings/komandan/otp', ['password' => 'rahasia-123'])->assertOk()->assertJsonPath('ok', true);
        $this->actingAs($admin)->postJson('/settings/komandan/otp/verifikasi', ['kode' => $this->kodeOtpTerakhir()])->assertOk();
    }

    public function test_default_is_previous_hardcoded_commander(): void
    {
        $k = Komandan::pada();
        $this->assertSame('Hari Bagio Wijayanto, M.Tr.Opsla.', $k['nama']);
        $this->assertSame('Kolonel Laut (E) NRP 16085/P', $k['pangkat_nrp']);
        $this->assertFalse(Komandan::diatur());
    }

    public function test_update_is_refused_while_locked(): void
    {
        $admin = $this->makeUser(['role' => 'admin', 'phone' => '081200000001']);
        $this->actingAs($admin)->put('/settings/komandan', $this->baru)->assertSessionHas('error');
        $this->assertFalse(Komandan::diatur());
    }

    public function test_wrong_password_sends_no_otp(): void
    {
        $admin = $this->makeUser(['role' => 'admin', 'phone' => '081200000001']);
        $this->actingAs($admin)->postJson('/settings/komandan/otp', ['password' => 'salah'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertCount(0, collect(Http::recorded())->filter(fn ($r) => str_contains($r[0]->data()['msg'] ?? '', 'KOMANDAN')));
    }

    public function test_wrong_otp_keeps_lock(): void
    {
        $admin = $this->makeUser(['role' => 'admin', 'phone' => '081200000001']);
        $this->actingAs($admin)->postJson('/settings/komandan/otp', ['password' => 'rahasia-123'])->assertOk();
        $salah = $this->kodeOtpTerakhir() === '000000' ? '111111' : '000000';
        $this->actingAs($admin)->postJson('/settings/komandan/otp/verifikasi', ['kode' => $salah])->assertStatus(422);
        $this->actingAs($admin)->put('/settings/komandan', $this->baru)->assertSessionHas('error');
        $this->assertFalse(Komandan::diatur());
    }

    public function test_non_admin_cannot_open_lock(): void
    {
        $staf = $this->makeUser(['role' => 'staf', 'phone' => '081200000002']);
        $this->actingAs($staf)->postJson('/settings/komandan/otp', ['password' => 'rahasia-123'])->assertForbidden();
        $this->actingAs($staf)->put('/settings/komandan', $this->baru)->assertForbidden();
    }

    public function test_admin_changes_commander_after_password_and_otp(): void
    {
        $admin = $this->makeUser(['role' => 'admin', 'phone' => '081200000001']);
        $this->bukaGembok($admin);

        $this->actingAs($admin)->get('/settings')->assertInertia(fn (Assert $p) => $p->where('komandan.terbuka', true));
        $this->actingAs($admin)->put('/settings/komandan', $this->baru)->assertSessionHas('success');

        // Berlaku sejak tanggal mulai; naskah sebelumnya tetap memakai Komandan lama.
        $this->assertSame('Budi Santoso, S.T., M.Tr.Opsla.', Komandan::pada('2026-12-05')['nama']);
        $this->assertSame('Kolonel Laut (P) NRP 17000/P', Komandan::pada('2026-12-01')['pangkat_nrp']);
        $this->assertSame('Hari Bagio Wijayanto, M.Tr.Opsla.', Komandan::pada('2026-11-30')['nama']);
        $this->assertSame('Budi Santoso, S.T., M.Tr.Opsla.', \App\Http\Controllers\OpenMeetingController::getCommanderData()['name']);
        $this->assertSame(1, AuditLog::where('action', 'UBAH_KOMANDAN')->count());

        // Gembok terkunci lagi setelah satu kali simpan.
        $this->actingAs($admin)->put('/settings/komandan', array_merge($this->baru, ['nama' => 'Lain']))->assertSessionHas('error');
        $this->assertSame('Budi Santoso, S.T., M.Tr.Opsla.', Komandan::pada('2026-12-05')['nama']);
    }

    public function test_skhpp_document_uses_commander_of_its_date(): void
    {
        Komandan::simpan('Budi Santoso, S.T., M.Tr.Opsla.', 'Kolonel Laut (P)', '17000/P', '2026-12-01');

        $lama = new Skhpp(['status' => 'pending', 'tanggal_skhpp' => '2026-11-20']);
        $lama->setRelation('members', collect());
        $baru = new Skhpp(['status' => 'pending', 'tanggal_skhpp' => '2026-12-02']);
        $baru->setRelation('members', collect());

        $this->assertSame('Hari Bagio Wijayanto, M.Tr.Opsla.', SkhppPdf::bahan($lama)['komandan']['nama']);
        $this->assertSame('Budi Santoso, S.T., M.Tr.Opsla.', SkhppPdf::bahan($baru)['komandan']['nama']);
        $this->assertSame('Kolonel Laut (P) NRP 17000/P', $baru->komandan_ttd['pangkat_nrp']);
    }
}
