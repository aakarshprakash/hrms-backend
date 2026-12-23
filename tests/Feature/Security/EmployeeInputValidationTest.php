<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit #13, #22 and the test-case audit: employee code, PAN, IFSC, leaving date; register scope. */
class EmployeeInputValidationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = $this->makeBranch($this->makeCompany());
        $this->admin = $this->makeUser('tenant_admin', $this->branch, false)['user'];
    }

    private function create(array $extra)
    {
        return $this->actingAs($this->admin, 'sanctum')->postJson('/api/employees', array_merge([
            'branch_id' => $this->branch->id, 'employee_code' => 'EMP-' . random_int(1000, 9999), 'first_name' => 'Valid',
            'email' => 'valid' . random_int(1000, 9999) . '@test.com', 'date_of_joining' => '2026-01-10', 'employment_type' => 'full_time',
        ], $extra));
    }

    public function test_employee_code_cannot_carry_path_or_header_characters(): void
    {
        $this->create(['employee_code' => '../../etc'])->assertJsonValidationErrors('employee_code');
        $this->create(['employee_code' => 'A..B'])->assertJsonValidationErrors('employee_code');
        $this->create(['employee_code' => "EMP 1\r\n"])->assertJsonValidationErrors('employee_code');
        $this->create(['employee_code' => 'GM/2026_01.a-1'])->assertCreated();
    }

    public function test_pan_ifsc_and_leaving_date_are_checked(): void
    {
        $this->create(['tax_id' => 'ABC123'])->assertJsonValidationErrors('tax_id');
        $this->create(['bank_ifsc_code' => 'SBIN1234567'])->assertJsonValidationErrors('bank_ifsc_code');
        $this->create(['date_of_leaving' => '2026-01-09'])->assertJsonValidationErrors('date_of_leaving');
        $this->create(['tax_id' => 'abcde1234f', 'bank_ifsc_code' => 'sbin0007853', 'date_of_leaving' => '2026-01-10'])->assertCreated();
    }

    public function test_an_unchanged_legacy_value_does_not_block_an_edit_but_a_new_bad_one_does(): void
    {
        ['employee' => $emp] = $this->makeUser('employee', $this->branch, true, ['employee_code' => 'OLD CODE', 'tax_id' => 'legacy']);

        $this->actingAs($this->admin, 'sanctum')->putJson("/api/employees/{$emp->id}", ['employee_code' => 'OLD CODE', 'tax_id' => 'legacy', 'phone' => '9876543210'])->assertOk();
        $this->actingAs($this->admin, 'sanctum')->putJson("/api/employees/{$emp->id}", ['tax_id' => 'NOTAPAN'])->assertJsonValidationErrors('tax_id');
        $this->actingAs($this->admin, 'sanctum')->putJson("/api/employees/{$emp->id}", ['date_of_leaving' => now()->subYears(3)->toDateString()])->assertJsonValidationErrors('date_of_leaving');
    }

    public function test_register_respects_branch_scope(): void
    {
        $other = $this->makeBranch($this->branch->company, 'Other');
        ['user' => $branchAdmin] = $this->makeUser('branch_admin', $this->branch, false);

        $this->actingAs($branchAdmin, 'sanctum')->postJson('/api/auth/register', [
            'name' => 'Sneaky', 'email' => 'sneaky@test.com', 'password' => 'Sneaky2026', 'branch_id' => $other->id,
            'first_name' => 'Sneaky', 'employee_code' => 'SNK-1', 'date_of_joining' => '2026-01-01', 'employment_type' => 'full_time',
        ])->assertForbidden();
    }
}
