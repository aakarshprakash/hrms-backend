<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit #1, #21: PAN / Aadhaar / bank account and login metadata never leak through plain serialisation. */
class SensitiveDataExposureTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_serialisation_hides_sensitive_fields(): void
    {
        $branch = $this->makeBranch($this->makeCompany());
        ['employee' => $emp] = $this->makeUser('employee', $branch, true, [
            'tax_id' => 'ABCDE1234F', 'national_id' => '123412341234', 'bank_account_number' => '001122334455',
        ]);

        $array = $emp->fresh()->toArray();

        foreach (['tax_id', 'national_id', 'bank_account_number'] as $field) {
            $this->assertArrayNotHasKey($field, $array);
        }
    }

    public function test_nested_employee_in_session_payload_has_no_sensitive_fields(): void
    {
        $branch = $this->makeBranch($this->makeCompany());
        ['user' => $user] = $this->makeUser('employee', $branch, true, ['tax_id' => 'ABCDE1234F']);
        $user->forceFill(['last_login_ip' => '203.0.113.9'])->save();

        $this->actingAs($user, 'sanctum')->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonMissingPath('data.user.employee.tax_id')
            ->assertJsonMissingPath('data.user.last_login_ip')
            ->assertJsonMissingPath('data.user.is_super_admin');
    }

    public function test_authorised_and_masked_views_still_get_the_fields(): void
    {
        $branch = $this->makeBranch($this->makeCompany());
        ['user' => $hr] = $this->makeUser('hr', $branch);
        ['employee' => $emp] = $this->makeUser('employee', $branch, true, ['tax_id' => 'ABCDE1234F']);

        $this->actingAs($hr, 'sanctum')->getJson("/api/employees/{$emp->id}")->assertJsonPath('data.tax_id', 'ABCDE1234F');
        $this->app['auth']->forgetGuards();
        $this->actingAs($hr, 'sanctum')->getJson('/api/employees?search=' . $emp->employee_code)->assertJsonPath('data.0.tax_id', 'ABCDE1234F');
    }
}
