<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit #16: newly set kiosk PINs are 6 digits. */
class KioskPinTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_pins_must_have_six_digits(): void
    {
        $branch = $this->makeBranch($this->makeCompany());
        ['user' => $user, 'employee' => $emp] = $this->makeUser('employee', $branch);
        ['user' => $admin] = $this->makeUser('tenant_admin', $branch, false);

        $this->actingAs($user, 'sanctum')->putJson('/api/me/kiosk-pin', ['pin' => '1234', 'pin_confirmation' => '1234'])->assertStatus(422);
        $this->actingAs($user, 'sanctum')->putJson('/api/me/kiosk-pin', ['pin' => '123456', 'pin_confirmation' => '123456'])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'sanctum')->putJson("/api/employees/{$emp->id}/kiosk-pin", ['pin' => '4321'])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->putJson("/api/employees/{$emp->id}/kiosk-pin", ['pin' => '654321'])->assertOk();
    }
}
