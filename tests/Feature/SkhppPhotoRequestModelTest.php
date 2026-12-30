<?php

namespace Tests\Feature;

use App\Models\SkhppPhotoRequest;
use App\Support\Realtime;
use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Permintaan foto SKHPP: link sekali pakai berlaku 72 jam, dicari lewat hash token. */
class SkhppPhotoRequestModelTest extends TestCase
{
    use SecuritySchema;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_03_100000_create_skhpp_photo_requests_table.php'))->up();
        (require database_path('migrations/2026_12_04_100000_add_token_hash_lama_to_skhpp_photo_requests_table.php'))->up();
        (require database_path('migrations/2026_12_04_110000_make_letter_details_nullable_on_skhpp_photo_requests_table.php'))->up();
        (require database_path('migrations/2026_12_15_100000_add_pemohon_identity_columns.php'))->up();
        (require database_path('migrations/2026_12_30_140000_widen_skhpp_and_sp_jaga_columns.php'))->up();
    }

    private function permintaan(array $over = []): SkhppPhotoRequest
    {
        return SkhppPhotoRequest::create(array_merge([
            'nama' => 'Ketut Uji', 'pengantar_dari' => 'Dandenma', 'pengantar_nomor' => 'B/12/XI/2026',
            'pengantar_tanggal' => '2026-11-30', 'kegiatan' => 'Seleksi Diktukpa', 'is_pernikahan' => false,
            'created_by' => 1,
        ], $over));
    }

    private function tokenDari(string $url): string
    {
        return substr($url, strrpos($url, '/') + 1);
    }

    public function test_issue_link_stores_only_hash_lookup_and_expires_in_72_hours(): void
    {
        $r = $this->permintaan();
        $url = $r->issueLink();
        $token = $this->tokenDari($url);

        $this->assertStringContainsString('/foto-skhpp/', $url);
        $this->assertSame(40, strlen($token));
        $this->assertSame(hash('sha256', $token), $r->fresh()->token_hash);
        $this->assertEqualsWithDelta(now()->addHours(72)->timestamp, $r->fresh()->expires_at->timestamp, 5);
        $this->assertSame($r->id, SkhppPhotoRequest::findOpenByToken($token)?->id);
        $this->assertSame($url, $r->fresh()->link());
    }

    public function test_find_open_returns_null_when_expired_consumed_or_closed(): void
    {
        $kedaluwarsa = $this->permintaan();
        $t1 = $this->tokenDari($kedaluwarsa->issueLink());
        $kedaluwarsa->update(['expires_at' => now()->subMinute()]);

        $terpakai = $this->permintaan();
        $t2 = $this->tokenDari($terpakai->issueLink());
        $terpakai->consumeLink();

        $batal = $this->permintaan();
        $t3 = $this->tokenDari($batal->issueLink());
        $batal->update(['status' => 'batal']);

        $this->assertNull(SkhppPhotoRequest::findOpenByToken($t1));
        $this->assertNull(SkhppPhotoRequest::findOpenByToken($t2));
        $this->assertNull(SkhppPhotoRequest::findOpenByToken($t3));
        $this->assertNull($kedaluwarsa->fresh()->link());
        $this->assertNull($terpakai->fresh()->link());
    }

    public function test_table_maps_to_skhpp_realtime_module(): void
    {
        $this->assertSame('skhpp', Realtime::moduleForTable('skhpp_photo_requests'));
    }
}
