<?php

namespace Tests\Feature;

use Tests\Feature\Security\SecuritySchema;
use Tests\TestCase;

/** Tombol di halaman Pengguna memakai Inertia: jawaban JSON polos membuat kotak error di layar. */
class UserToggleInertiaTest extends TestCase
{
    use SecuritySchema;

    private array $inertia = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'];

    public function test_status_toggle_redirects_for_inertia_and_returns_json_for_axios(): void
    {
        $target = $this->makeUser();
        $this->actingAs($this->makeUser(['role' => 'admin']));

        $this->patch("/users/{$target->id}/toggle-status", ['password' => 'rahasia-123'], $this->inertia)->assertRedirect();
        $this->assertFalse((bool) $target->fresh()->is_active);
        $this->flushHeaders();
        $this->patchJson("/users/{$target->id}/toggle-status", ['password' => 'rahasia-123'])->assertOk()->assertJsonPath('is_active', true);
    }

    public function test_otp_toggle_redirects_for_inertia(): void
    {
        $target = $this->makeUser();
        $this->actingAs($this->makeUser(['role' => 'admin']))->post("/users/{$target->id}/toggle-mfa", [], $this->inertia)->assertRedirect();
        $this->assertTrue((bool) $target->fresh()->mfa_enabled);
    }
}