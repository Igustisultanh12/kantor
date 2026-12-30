<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\SpJaga;
use App\Models\SpJagaPerwira;
use App\Support\WaktuTte;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Revisi SP Jaga bertanda tangan: hanya pengaju, OTP WhatsApp, TTE Pasops, status revisi di QR. */
class SpJagaRevisiTest extends TestCase
{
    use SecuritySchema;

    protected function setUp(): void
    {
        parent::setUp(); // SecuritySchema dipasang otomatis (setUpSecuritySchema)
        (require database_path('migrations/2026_08_31_110000_create_sp_jagas_tables.php'))->up();
        (require database_path('migrations/2026_11_18_100000_add_revision_to_sp_jagas_table.php'))->up();
        (require database_path('migrations/2026_11_30_100000_add_aktif_to_sp_jaga_perwiras_table.php'))->up();
        (require database_path('migrations/2026_11_30_110000_add_tukar_libur_to_sp_jagas_table.php'))->up();
        (require database_path('migrations/2026_08_07_120000_create_app_notifications_table.php'))->up();
        // Halaman verifikasi QR memeriksa kode SKHPP lebih dulu.
        (require database_path('migrations/2026_08_05_130000_create_skhpps_and_skhpp_members_tables.php'))->up();
        (require database_path('migrations/2026_12_15_100000_add_pemohon_identity_columns.php'))->up();
        (require database_path('migrations/2026_12_30_140000_widen_skhpp_and_sp_jaga_columns.php'))->up();
    }

    private function spTerbit(int $pembuatId, string $kode = 'TTE-SPJAGA-UJI-ASLI'): SpJaga
    {
        $sp = SpJaga::create([
            'nomor_sprin' => 'Sprin/ 50 /XI/2026', 'nomor_urut' => '50', 'bulan' => 11, 'tahun' => 2026, 'bulan_romawi' => 'XI',
            'tmt_mulai' => '2026-11-01', 'tmt_selesai' => '2026-11-30', 'tanggal_surat' => '2026-10-28',
            'perwira_tertua_nama' => 'Perwira Uji', 'perwira_tertua_pangkat_nrp' => 'Kapten Laut (P) NRP 1/P',
            'total_personel_count' => 1, 'total_personel_terbilang' => 'Satu', 'ttd_type' => 'tte', 'status' => 'published',
            'verification_code' => $kode, 'approved_at' => '2026-10-28 09:15:00', 'created_by' => $pembuatId,
        ]);
        SpJagaPerwira::create(['sp_jaga_id' => $sp->id, 'no_urut' => 1, 'nama' => 'Perwira Uji', 'tgl_1' => '1']);
        return $sp;
    }

    private function payloadRevisi(): array
    {
        return [
            'alasan_revisi' => 'Pergantian personel jaga',
            'tmt_mulai' => '2026-11-01', 'tmt_selesai' => '2026-11-30',
            'perwiras' => [['nama' => 'Perwira Pengganti', 'pangkat_korps' => 'Lettu Laut (P)', 'nrp' => '2/P', 'tgl_1' => '1']],
            'anggotas' => [['tanggal_list_text' => '1, 5', 'anggota_items' => [['nama' => 'Anggota A', 'role_jaga' => 'ANGGOTA']]]],
            // Diabaikan server: nomor & periode terkunci ke SP asli.
            'nomor_urut' => '99', 'bulan' => 3, 'tahun' => 2030,
        ];
    }

    /** Ambil kode OTP dari pesan WhatsApp terakhir yang dikirim ke gateway (dipalsukan). */
    private function kodeOtpTerakhir(): string
    {
        $pesan = collect(Http::recorded())->map(fn ($r) => $r[0]->data()['msg'] ?? '')->filter(fn ($m) => str_contains($m, 'KODE VERIFIKASI REVISI'))->last();
        $this->assertNotNull($pesan, 'Pesan OTP tidak terkirim.');
        preg_match('/\*(\d{6})\*/', $pesan, $m);
        return $m[1];
    }

    public function test_inactive_officer_is_saved_without_counting_and_one_must_stay_active(): void
    {
        $pengaju = $this->makeUser(['can_manage_sp_jaga' => true, 'phone' => '081200000001']);
        $sp = $this->spTerbit($pengaju->id);
        $sp->update(['status' => 'pending_signature']);

        $payload = fn (array $perwiras) => [
            'bulan' => 12, 'tahun' => 2026, 'nomor_urut' => '60', 'ttd_type' => 'tte',
            'tmt_mulai' => '2026-12-01', 'tmt_selesai' => '2026-12-31', 'tanggal_surat' => '2026-11-30',
            'perwiras' => $perwiras,
            'anggotas' => [['tanggal_list_text' => '1', 'anggota_items' => [['nama' => 'Anggota A', 'role_jaga' => 'ANGGOTA']]]],
        ];

        $this->actingAs($pengaju)->put("/sp-jaga/{$sp->id}", $payload([
            ['nama' => 'Perwira Aktif', 'aktif' => true, 'tgl_1' => '01'],
            ['nama' => 'Perwira Cuti', 'aktif' => false],
        ]))->assertSessionHasNoErrors();

        // SP Desember dikeluarkan 30 November -> romawi mengikuti tanggal surat (XI), bukan periode (XII).
        $this->assertSame('Sprin/ 60 /XI/2026', $sp->fresh()->nomor_sprin);

        $rows = SpJagaPerwira::where('sp_jaga_id', $sp->id)->orderBy('no_urut')->get();
        $this->assertSame([true, false], $rows->pluck('aktif')->all());
        $this->assertSame(2, (int) $sp->fresh()->total_personel_count); // 1 perwira aktif + 1 anggota

        // Anchor rotasi bulan berikutnya tidak memuat perwira nonaktif.
        $anchor = \App\Support\DutyRoster::rotationAnchor($sp->fresh());
        $this->assertSame(['Perwira Aktif'], array_column($anchor['perwiras'], 'nama'));

        // Tukar Libur tersimpan dan ikut ke anchor rotasi bulan berikutnya.
        $this->actingAs($pengaju)->put("/sp-jaga/{$sp->id}", $payload([
            ['nama' => 'Perwira Aktif', 'nrp' => '1/P', 'tgl_1' => '01'],
            ['nama' => 'Perwira Dua', 'nrp' => '2/P'],
        ]) + ['tukar_libur' => [['a' => ['nama' => 'Perwira Aktif', 'nrp' => '1/P'], 'b' => ['nama' => 'Perwira Dua', 'nrp' => '2/P']], ['a' => ['nama' => '']]]])
            ->assertSessionHasNoErrors();
        $tukar = [['a' => ['nama' => 'Perwira Aktif', 'nrp' => '1/P'], 'b' => ['nama' => 'Perwira Dua', 'nrp' => '2/P']]];
        $this->assertSame($tukar, $sp->fresh()->tukar_libur);
        $this->assertSame($tukar, \App\Support\DutyRoster::rotationAnchor($sp->fresh())['tukar_libur']);

        $this->actingAs($pengaju)->put("/sp-jaga/{$sp->id}", $payload([['nama' => 'Perwira Cuti', 'aktif' => false]]))
            ->assertSessionHasErrors('perwiras');
    }

    public function test_pending_sp_can_resend_tte_notification_to_pasops(): void
    {
        Http::fake(['*' => Http::response(['status' => true], 200)]);
        $operator = $this->makeUser(['can_manage_sp_jaga' => true, 'phone' => '081200000001']);
        $this->makeUser(['role' => 'pasops', 'phone' => '081200000009']);
        $sp = $this->spTerbit($operator->id);
        $sp->update(['status' => 'pending_signature']);

        $this->actingAs($operator)->post("/sp-jaga/{$sp->id}/kirim-ulang-notif-pasops")->assertSessionHas('success');
        $pesan = collect(Http::recorded())->map(fn ($r) => $r[0]->data()['msg'] ?? '')->filter(fn ($m) => str_contains($m, 'PENGAJUAN TTE'));
        $this->assertCount(1, $pesan);

        // SP yang sudah terbit tidak perlu dikirim ulang.
        $sp->update(['status' => 'published']);
        $this->actingAs($operator)->post("/sp-jaga/{$sp->id}/kirim-ulang-notif-pasops")->assertSessionHas('error');
    }

    public function test_fix_command_aligns_sprin_number_with_letter_date(): void
    {
        $pengaju = $this->makeUser(['can_manage_sp_jaga' => true]);
        $sp = $this->spTerbit($pengaju->id); // periode November, tanggal surat 28 Oktober, nomor /XI/
        $rev = SpJaga::create(['revisi_dari_id' => $sp->id, 'revisi_ke' => 1, 'nomor_sprin' => $sp->nomor_sprin, 'bulan' => 11, 'tahun' => 2026,
            'tmt_mulai' => '2026-11-01', 'tmt_selesai' => '2026-11-30', 'tanggal_surat' => '2026-11-10', 'ttd_type' => 'tte', 'status' => 'published', 'created_by' => $pengaju->id, 'perwira_tertua_nama' => 'Perwira Uji', 'perwira_tertua_pangkat_nrp' => 'Kapten', 'total_personel_count' => 1, 'total_personel_terbilang' => 'Satu', 'verification_code' => 'TTE-SPJAGA-UJI-REV']);

        $this->artisan('sp-jaga:perbaiki-nomor')->assertSuccessful();
        $this->assertSame('Sprin/ 50 /XI/2026', $sp->fresh()->nomor_sprin); // pratinjau tidak mengubah

        $this->artisan('sp-jaga:perbaiki-nomor', ['--simpan' => true])->assertSuccessful();
        $this->assertSame('Sprin/ 50 /X/2026', $sp->fresh()->nomor_sprin);
        $this->assertSame('Sprin/ 50 /X/2026', $rev->fresh()->nomor_sprin); // revisi ikut nomor SP asli
    }

    public function test_only_the_submitter_can_start_a_revision(): void
    {
        $pengaju = $this->makeUser(['can_manage_sp_jaga' => true, 'phone' => '081200000001']);
        $sp = $this->spTerbit($pengaju->id);

        $lain = $this->makeUser(['can_manage_sp_jaga' => true, 'phone' => '081200000002']);
        $this->actingAs($lain)->postJson("/sp-jaga/{$sp->id}/revisi/otp")->assertForbidden();
        $this->actingAs($this->makeUser(['phone' => '0812']))->postJson("/sp-jaga/{$sp->id}/revisi/otp")->assertForbidden(); // tanpa izin SP Jaga
    }

    public function test_revision_requires_otp_then_is_signed_immediately_and_keeps_the_number(): void
    {
        $pengaju = $this->makeUser(['can_manage_sp_jaga' => true, 'phone' => '081200000001']);
        $sp = $this->spTerbit($pengaju->id);

        $pasops = $this->makeUser(['role' => 'pasops']);

        // Tanpa OTP: form & simpan ditolak.
        $this->actingAs($pengaju)->get("/sp-jaga/{$sp->id}/revisi")->assertRedirect('/sp-jaga');
        $this->actingAs($pengaju)->post("/sp-jaga/{$sp->id}/revisi", $this->payloadRevisi())->assertForbidden();

        $this->actingAs($pengaju)->postJson("/sp-jaga/{$sp->id}/revisi/otp")->assertOk()->assertJsonPath('ok', true);
        $kode = $this->kodeOtpTerakhir();

        $salah = $kode === '000000' ? '111111' : '000000';
        $this->actingAs($pengaju)->postJson("/sp-jaga/{$sp->id}/revisi/otp/verifikasi", ['kode' => $salah])->assertStatus(422);
        $this->actingAs($pengaju)->postJson("/sp-jaga/{$sp->id}/revisi/otp/verifikasi", ['kode' => $kode])
            ->assertOk()->assertJsonPath('redirect', route('sp-jaga.revisi', $sp->id));

        $this->actingAs($pengaju)->get("/sp-jaga/{$sp->id}/revisi")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('SpJaga/Edit')->where('revisi.revisi_ke', 1)->where('revisi.nomor_sprin', 'Sprin/ 50 /XI/2026'));

        $this->actingAs($pengaju)->post("/sp-jaga/{$sp->id}/revisi", $this->payloadRevisi())->assertSessionHasNoErrors()->assertRedirect('/sp-jaga');

        $rev = SpJaga::where('revisi_dari_id', $sp->id)->firstOrFail();
        // Lolos OTP + simpan = langsung disahkan dengan TTE Pasops hari ini.
        $this->assertSame(1, (int) $rev->revisi_ke);
        $this->assertSame('published', $rev->status);
        $this->assertSame('tte', $rev->ttd_type);
        $this->assertNotNull($rev->approved_at);
        $this->assertSame(now()->toDateString(), $rev->tanggal_surat->toDateString());
        $this->assertSame('Sprin/ 50 /XI/2026', $rev->nomor_sprin);
        $this->assertSame('50', (string) $rev->nomor_urut);
        $this->assertSame(11, (int) $rev->bulan);
        $this->assertNotSame($sp->verification_code, $rev->verification_code);
        $this->assertTrue(AppNotification::where('role', 'pasops')->where('title', 'TTE Revisi SP Jaga')->exists());

        // Izin OTP hanya sekali pakai: simpan lagi tanpa OTP baru ditolak.
        $this->actingAs($pengaju)->post("/sp-jaga/{$sp->id}/revisi", $this->payloadRevisi())->assertForbidden();
        $this->assertSame(1, SpJaga::where('revisi_dari_id', $sp->id)->count());

        // "Setujui & TTE" pada SP yang sudah terbit tidak mengubah waktu TTE.
        $waktu = $rev->approved_at->toDateTimeString();
        $this->travel(2)->hours();
        $this->actingAs($pasops)->post("/sp-jaga/{$rev->id}/approve-tte");
        $this->assertSame($waktu, $rev->fresh()->approved_at->toDateTimeString());
        // Daftar: revisi tampil di bawah SP asli, bukan baris tersendiri.
        $this->actingAs($pengaju)->get('/sp-jaga')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('spJagas.total', 1)
            ->where('spJagas.data.0.id', $sp->id)
            ->where('spJagas.data.0.revisions.0.revisi_ke', 1)
            ->where('spJagas.data.0.can_revise', true));

        // QR revisi: status revisi ke-1. QR dokumen asli: sudah direvisi.
        $this->get('/verify-doc/' . $rev->verification_code)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('doc.revisi.jenis', 'revisi')->where('doc.revisi.revisi_ke', 1)
            ->where('doc.revisi.alasan', 'Pergantian personel jaga'));
        $this->get('/verify-doc/' . $sp->verification_code)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('doc.revisi.jenis', 'asli_digantikan')->where('doc.revisi.pengganti_ke', 1)
            ->where('doc.waktu_tte', '28 Oktober 2026, pukul 09.15 WIB'));
    }

    public function test_otp_locks_after_too_many_wrong_codes(): void
    {
        $pengaju = $this->makeUser(['can_manage_sp_jaga' => true, 'phone' => '081200000001']);
        $sp = $this->spTerbit($pengaju->id);
        $this->actingAs($pengaju)->postJson("/sp-jaga/{$sp->id}/revisi/otp")->assertOk();
        $kode = $this->kodeOtpTerakhir();
        $salah = $kode === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($pengaju)->postJson("/sp-jaga/{$sp->id}/revisi/otp/verifikasi", ['kode' => $salah])->assertStatus(422);
        }
        // Kode yang benar pun tidak berlaku lagi.
        $this->actingAs($pengaju)->postJson("/sp-jaga/{$sp->id}/revisi/otp/verifikasi", ['kode' => $kode])->assertStatus(422);
    }

    public function test_user_without_whatsapp_number_gets_a_clear_message(): void
    {
        $pengaju = $this->makeUser(['can_manage_sp_jaga' => true, 'phone' => null]);
        $sp = $this->spTerbit($pengaju->id);
        $this->actingAs($pengaju)->postJson("/sp-jaga/{$sp->id}/revisi/otp")->assertStatus(422)->assertJsonPath('ok', false);
    }

    public function test_personal_notification_without_recipient_goes_to_admin_not_everyone(): void
    {
        $n = AppNotification::notify(null, null, 'Pribadi', 'isi');
        $this->assertSame('admin', $n->role);

        $siaran = AppNotification::notify(null, null, 'Siaran', 'isi', 'info', null, null, null, true);
        $this->assertNull($siaran->role);
        $this->assertNull($siaran->user_id);
    }

    public function test_tte_time_text_uses_real_time_and_omits_midnight_for_date_only(): void
    {
        $this->assertSame('28 Oktober 2026, pukul 09.15 WIB', WaktuTte::teks('2026-10-28 09:15:00'));
        $this->assertSame('28 Oktober 2026', WaktuTte::teks(null, '2026-10-28'));
        $this->assertNull(WaktuTte::teks(null, null));
    }

    public function test_signed_sp_cannot_be_edited_or_deleted_but_pending_one_can(): void
    {
        $admin = $this->makeUser(['role' => 'admin', 'can_manage_sp_jaga' => true]);
        $sp = $this->spTerbit($admin->id);

        $this->actingAs($admin)->get("/sp-jaga/{$sp->id}/edit")->assertRedirect('/sp-jaga');
        $this->actingAs($admin)->put("/sp-jaga/{$sp->id}", $this->payloadRevisi() + ['tanggal_surat' => '2026-11-01', 'ttd_type' => 'tte'])
            ->assertRedirect('/sp-jaga');
        $this->assertSame('Perwira Uji', $sp->fresh()->perwiras()->first()->nama);

        $this->actingAs($admin)->delete("/sp-jaga/{$sp->id}")->assertRedirect();
        $this->assertNotNull(SpJaga::find($sp->id));

        // SP yang belum ditandatangani tetap bisa diedit & dihapus.
        $draf = $this->spTerbit($admin->id, 'TTE-SPJAGA-UJI-DRAF');
        $draf->update(['status' => 'pending_signature']);
        $this->actingAs($admin)->get("/sp-jaga/{$draf->id}/edit")->assertOk();
        $this->actingAs($admin)->delete("/sp-jaga/{$draf->id}")->assertRedirect();
        $this->assertNull(SpJaga::find($draf->id));
    }

    public function test_sp_edited_after_tte_before_this_feature_becomes_revision_one(): void
    {
        $admin = $this->makeUser(['role' => 'admin', 'can_manage_sp_jaga' => true]);

        // Diedit setelah TTE: daftar jaga dibuat ulang sesudah approved_at.
        $diedit = $this->spTerbit($admin->id, 'TTE-SPJAGA-UJI-EDIT');
        // Tidak diedit: daftar jaga dibuat sebelum TTE.
        $utuh = $this->spTerbit($admin->id, 'TTE-SPJAGA-UJI-UTUH');
        $utuh->update(['approved_at' => now()->addMinute()]);

        $migrasi = require database_path('migrations/2026_11_18_110000_convert_post_tte_edits_to_sp_jaga_revisions.php');
        $migrasi->up();
        $migrasi->up(); // aman dijalankan ulang

        $rev = SpJaga::where('revisi_dari_id', $diedit->id)->get();
        $this->assertCount(1, $rev);
        $rev = $rev->first();
        $this->assertSame(1, (int) $rev->revisi_ke);
        $this->assertSame('published', $rev->status);
        $this->assertSame($diedit->nomor_sprin, $rev->nomor_sprin);
        $this->assertNotSame($diedit->verification_code, $rev->verification_code);
        $this->assertSame('Perwira Uji', $rev->perwiras()->first()->nama);
        $this->assertSame(1, $diedit->perwiras()->count()); // SP asli tetap utuh
        $this->assertSame(0, SpJaga::where('revisi_dari_id', $utuh->id)->count());

        // QR SP asli kini menunjukkan sudah direvisi.
        $this->get('/verify-doc/TTE-SPJAGA-UJI-EDIT')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('doc.revisi.jenis', 'asli_digantikan')->where('doc.revisi.pengganti_ke', 1));
    }

    public function test_restore_command_puts_back_the_signed_original_roster(): void
    {
        $admin = $this->makeUser(['role' => 'admin', 'can_manage_sp_jaga' => true]);
        $sp = SpJaga::create([
            'nomor_sprin' => 'Sprin/ 55 /XI/2026', 'nomor_urut' => '55', 'bulan' => 11, 'tahun' => 2026, 'bulan_romawi' => 'XI',
            'tmt_mulai' => '2026-11-01', 'tmt_selesai' => '2026-11-30', 'tanggal_surat' => '2026-11-01',
            'total_personel_count' => 26, 'total_personel_terbilang' => 'Dua Puluh Enam', 'ttd_type' => 'tte', 'status' => 'published',
            'verification_code' => 'TTE-SPJAGA-UJI-55', 'approved_at' => '2026-10-30 10:00:00', 'created_by' => $admin->id,
        ]);
        // Isi keliru hasil edit lama (6 perwira, sesuai screenshot).
        foreach ([['Bambang', '82068'], ['Indra Gunawan', '19739/P'], ['Bayu Aji K', '22029/P'], ['Erwan Junaidi', '84025'], ["Agus Sub'chan", '25724/P'], ['Agus Musonif', '26327/P']] as $i => [$n, $nrp]) {
            SpJagaPerwira::create(['sp_jaga_id' => $sp->id, 'no_urut' => $i + 1, 'nama' => $n, 'nrp' => $nrp, 'tgl_1' => '01']);
        }
        $otomatis = SpJaga::create(array_merge($sp->only(['nomor_sprin', 'nomor_urut', 'bulan', 'tahun', 'ttd_type', 'status', 'created_by']), [
            'revisi_dari_id' => $sp->id, 'revisi_ke' => 1, 'verification_code' => 'TTE-SPJAGA-UJI-55-R1',
            'revisi_alasan' => 'Perubahan setelah TTE sebelum fitur revisi tersedia (dipindahkan otomatis).',
        ]));
        $berkas = 'database/data/sp_jaga/sprin-55-xi-2026-asli.json';

        // Pratinjau: tidak mengubah apa pun.
        $this->artisan('sp-jaga:pulihkan-perwira', ['berkas' => $berkas])->assertSuccessful();
        $this->assertSame(6, $sp->perwiras()->count());

        $this->artisan('sp-jaga:pulihkan-perwira', ['berkas' => $berkas, '--simpan' => true, '--hapus-revisi-otomatis' => true])->assertSuccessful();
        $p = $sp->perwiras()->get();
        $this->assertSame(['Bambang', 'Rizal Nurdin W.', 'Bayu Aji K', 'Indra Gunawan', 'Erwan Junaidi', "Agus Sub'chan", 'Agus Musonif'], $p->pluck('nama')->all());
        $this->assertSame(['-', '06', '12', '18', '-', '-', '-'], collect(range(1, 7))->map(fn ($k) => $p[1]->{"tgl_{$k}"})->all());
        $this->assertSame(27, (int) $sp->fresh()->total_personel_count);
        $this->assertNull(SpJaga::find($otomatis->id));

        // Dijalankan lagi: isi sudah berbeda dari dugaan → ditolak, tidak dobel.
        $this->artisan('sp-jaga:pulihkan-perwira', ['berkas' => $berkas, '--simpan' => true])->assertFailed();
        $this->assertSame(7, $sp->perwiras()->count());

        // Hasil pemulihan tidak terbaca sebagai "diedit setelah TTE" oleh migrasi.
        (require database_path('migrations/2026_11_18_110000_convert_post_tte_edits_to_sp_jaga_revisions.php'))->up();
        $this->assertSame(0, SpJaga::where('revisi_dari_id', $sp->id)->count());
    }
}
