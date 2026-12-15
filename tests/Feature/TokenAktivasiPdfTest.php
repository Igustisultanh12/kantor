<?php

namespace Tests\Feature;

use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

class TokenAktivasiPdfTest extends TestCase
{
    use SecuritySchema;

    public function test_cetak_token_aktivasi_pdf_tidak_error(): void
    {
        $baru = $this->makeUser(['is_active' => false, 'activation_token' => 'XY12ZQ', 'name' => 'Personel Baru']);

        $res = $this->actingAs($this->makeUser(['role' => 'admin']))->get('/users/print-token-pdf?ids=' . $baru->id);

        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
    }

    public function test_cetak_token_khusus_admin(): void
    {
        $this->actingAs($this->makeUser(['role' => 'staf']))->get('/users/print-token-pdf')->assertStatus(403);
    }
}
