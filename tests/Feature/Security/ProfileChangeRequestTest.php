<?php

namespace Tests\Feature\Security;

use App\Models\ProfileChangeRequest;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Personel hanya mengubah WhatsApp & email sendiri; nama, pangkat, dan NRP lewat persetujuan Admin. */
class ProfileChangeRequestTest extends TestCase
{
    use SecuritySchema;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_08_07_120000_create_app_notifications_table.php'))->up();
        (require database_path('migrations/2026_12_29_100000_create_profile_change_requests_table.php'))->up();
    }

    private function isian(array $over = []): array
    {
        return array_merge(['name' => 'Budi Benar', 'pangkat' => 'Sertu', 'nrp' => '12345', 'alasan' => 'Salah ketik'], $over);
    }

    public function test_personnel_only_changes_phone_and_email(): void
    {
        $u = $this->makeUser(['name' => 'Budi', 'pangkat' => 'Serda', 'nrp' => '111']);
        $this->actingAs($u)->patch('/profile', ['name' => 'X', 'pangkat' => 'Kolonel', 'nrp' => '999', 'email' => 'Baru@Example.test', 'phone' => '0812-3456-7890'])
            ->assertSessionHasNoErrors();
        $u->refresh();
        $this->assertSame(['Budi', 'Serda', '111', 'baru@example.test', '081234567890'], [$u->name, $u->pangkat, $u->nrp, $u->email, $u->phone]);

        // Nomor tersimpan tampil lagi di formulir (dulu selalu kosong).
        $this->get('/profile')->assertInertia(fn (Assert $p) => $p->where('phone', '081234567890')->where('pengajuan', null));
        $this->delete('/profile', ['password' => 'rahasia-123'])->assertForbidden();
        $this->assertNotNull($u->fresh());
    }

    public function test_phone_is_validated_but_old_number_does_not_block_email(): void
    {
        $this->makeUser(['phone' => '081200000001']);
        $u = $this->makeUser(['phone' => '021-555', 'mfa_enabled' => true]);
        $this->actingAs($u)->withSession(['mfa_verified' => true]);
        $this->patch('/profile', ['email' => $u->email, 'phone' => ''])->assertSessionHasErrors('phone');
        $this->patch('/profile', ['email' => $u->email, 'phone' => 'abc'])->assertSessionHasErrors('phone');
        $this->patch('/profile', ['email' => $u->email, 'phone' => '081200000001'])->assertSessionHasErrors('phone');
        $this->patch('/profile', ['email' => 'lain@example.test', 'phone' => '021-555'])->assertSessionHasNoErrors();
        $this->assertSame('lain@example.test', $u->fresh()->email);
    }

    public function test_changing_password_stops_redirect_to_profile_on_every_login(): void
    {
        $u = $this->makeUser(['must_change_password' => true]);
        $this->actingAs($u)->get('/profile')->assertInertia(fn (Assert $p) => $p->where('wajibGantiSandi', true));
        $this->put('/password', ['current_password' => 'rahasia-123', 'password' => 'Sandi-Baru-456', 'password_confirmation' => 'Sandi-Baru-456'])->assertSessionHasNoErrors();
        $this->assertFalse((bool) $u->fresh()->must_change_password);
    }

    public function test_admin_approves_request(): void
    {
        $u = $this->makeUser(['name' => 'Budi', 'pangkat' => 'Sertu', 'nrp' => '111']);
        $this->actingAs($u)->post('/profile/pengajuan', $this->isian())->assertSessionHasNoErrors();
        $p = ProfileChangeRequest::firstOrFail();
        $this->assertSame(['name', 'nrp'], array_keys($p->perubahan)); // pangkat tidak berubah
        $this->assertSame('Budi', $u->fresh()->name);
        $this->assertDatabaseHas('app_notifications', ['role' => 'admin', 'link' => '/users']);

        $this->post('/profile/pengajuan', $this->isian(['name' => 'Lagi']))->assertSessionHasErrors('name'); // masih ada yang menunggu
        $this->post("/users/pengajuan/{$p->id}/setujui");
        $this->assertSame('menunggu', $p->fresh()->status); // bukan Admin

        $this->actingAs($this->makeUser(['role' => 'admin']));
        $this->get('/users')->assertInertia(fn (Assert $a) => $a->has('pengajuanPerubahan', 1)->where('pengajuanPerubahan.0.personel', 'Sertu Budi'));
        $this->post("/users/pengajuan/{$p->id}/setujui")->assertSessionHasNoErrors();
        $this->assertSame(['Budi Benar', 'Sertu', '12345'], [$u->fresh()->name, $u->fresh()->pangkat, $u->fresh()->nrp]);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $u->id, 'link' => '/profile']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'SETUJUI PERUBAHAN DATA')->count());
        $this->post("/users/pengajuan/{$p->id}/tolak", ['catatan_admin' => 'x'])->assertSessionHasErrors('pengajuan');
    }

    public function test_rejection_and_duplicate_nrp_change_nothing(): void
    {
        $u = $this->makeUser(['name' => 'Budi', 'pangkat' => 'Sertu', 'nrp' => '111']);
        $this->actingAs($u)->post('/profile/pengajuan', $this->isian(['name' => 'Budi', 'nrp' => '111']))->assertSessionHasErrors('name'); // tanpa perubahan
        $this->post('/profile/pengajuan', $this->isian())->assertSessionHasNoErrors();
        $p = ProfileChangeRequest::firstOrFail();

        $this->makeUser(['nrp' => '12345']); // NRP keburu dipakai akun lain
        $this->actingAs($this->makeUser(['role' => 'admin']));
        $this->post("/users/pengajuan/{$p->id}/setujui")->assertSessionHasErrors('pengajuan');
        $this->post("/users/pengajuan/{$p->id}/tolak")->assertSessionHasErrors('catatan_admin');
        $this->post("/users/pengajuan/{$p->id}/tolak", ['catatan_admin' => 'NRP milik orang lain'])->assertSessionHasNoErrors();
        $this->assertSame(['ditolak', 'Budi', '111'], [$p->fresh()->status, $u->fresh()->name, $u->fresh()->nrp]);
    }
}
