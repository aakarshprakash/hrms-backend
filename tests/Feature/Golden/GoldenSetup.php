<?php

namespace Tests\Feature\Golden;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\PayrollRun;
use App\Models\Shift;
use App\Models\User;
use App\Services\Attendance\PunchRecorder;
use App\Services\Tenancy\IndustryTemplateService;
use App\Support\Tenancy\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Set-up shared by the golden payroll tests (docs/qa/PAYROLL-GOLDEN-SCENARIO.md): a company made
 * the way a new one is (automotive template), two Kerala branches on a 30-day basis with Sunday off,
 * and staff in a head-office branch that is never paid here (so runs hold only the scenario people).
 */
trait GoldenSetup
{
    protected Company $company;

    protected Branch $x; // HRA fixed (Legacy TVS-like)

    protected Branch $y; // HRA % of basic (Grand Motors-like)

    protected Branch $z; // head office: staff only

    protected User $owner;

    protected User $hr;

    protected User $m; // B's reporting manager

    protected User $m2; // another manager, not B's

    /** The clock at a wall-clock time in India (the app clock itself is UTC). */
    protected function at(string $ist): void
    {
        Carbon::setTestNow(CarbonImmutable::parse($ist, 'Asia/Kolkata')->utc());
    }

    protected function setUpGoldenCompany(string $companyTimezone = 'Asia/Kolkata'): void
    {
        $this->at('2026-09-01 10:00');
        $this->company = $this->makeCompany('Golden Test Motors');
        $this->company->update(['timezone' => $companyTimezone]);
        $branch = fn (string $name) => Branch::create(['company_id' => $this->company->id, 'name' => $name, 'city' => 'Kannur', 'state' => 'Kerala',
            'country' => 'India', 'timezone' => 'Asia/Kolkata', 'currency_code' => 'INR', 'payroll_days_in_month' => 30, 'week_off_days' => [0]]);
        $this->x = $branch('Legacy (test)');
        $this->y = $branch('Grand (test)');
        $this->z = $branch('Head office (test)');

        app(TenantContext::class)->runAs($this->company->id, function () {
            foreach ([$this->x, $this->y] as $b) {
                app(IndustryTemplateService::class)->apply($b, 'automotive');
                $b->update([
                    'default_shift_id' => Shift::withoutGlobalScopes()->where('branch_id', $b->id)->where('name', 'Showroom')->value('id'),
                    'salary_debit_account' => '000111222333',
                ]);
                Holiday::create(['branch_id' => $b->id, 'name' => 'Gandhi Jayanti', 'date' => '2026-10-02']);
            }
        });

        $this->owner = $this->makeUser('tenant_admin', $this->z, false)['user'];
        $this->hr = $this->makeUser('hr', $this->z)['user'];
        $this->m = $this->makeUser('manager', $this->z)['user'];
        $this->m2 = $this->makeUser('manager', $this->z)['user'];
        foreach ([[$this->hr, [$this->x, $this->y]], [$this->m, [$this->x]], [$this->m2, [$this->x]]] as [$user, $branches]) {
            foreach ($branches as $b) {
                DB::table('branch_user')->insert(['company_id' => $this->company->id, 'user_id' => $user->id, 'branch_id' => $b->id,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** Hire through the Add-employee API, as HR; returns the employee and their login. */
    protected function hire(Branch $branch, string $name, string $joined, array $extra = []): array
    {
        $id = $this->actingAs($this->hr, 'sanctum')->postJson('/api/employees', array_merge([
            'branch_id' => $branch->id, 'first_name' => $name, 'last_name' => 'Golden', 'email' => strtolower($name) . '.golden@example.test',
            'employee_code' => 'GT-' . strtoupper($name), 'date_of_joining' => $joined, 'employment_type' => 'full_time', 'biometric_emp_code' => strtoupper($name) . '01',
            'bank_name' => 'Test Bank', 'bank_account_number' => '5000' . str_pad((string) crc32($name), 10, '0', STR_PAD_LEFT), 'bank_ifsc_code' => 'SBIN0001234',
            'create_login' => true, 'password_option' => 'manual', 'password' => 'Golden2026x',
        ], $extra))->assertCreated()->json('data.id');

        $employee = Employee::withoutGlobalScopes()->findOrFail($id);
        $user = User::where('employee_id', $id)->firstOrFail();
        $user->forceFill(['must_change_password' => false])->save(); // the employee set their own password

        return [$employee, $user];
    }

    /** "Set from monthly gross" through the API, as HR. */
    protected function setGross(Employee $employee, float $gross, string $from): void
    {
        $this->actingAs($this->hr, 'sanctum')->postJson("/api/employees/{$employee->id}/salary/from-gross", [
            'monthly_gross' => $gross, 'effective_from' => $from,
        ])->assertOk();
    }

    /**
     * Device punches (branch wall clock) for every working day (Mon-Sat, not a holiday) in the range,
     * minus $skip; $special overrides a day's [in, out] (out may be null).
     */
    protected function punches(Branch $branch, Employee $employee, string $from, string $to, array $skip = [], array $special = []): void
    {
        $rows = [];
        foreach (CarbonPeriod::create($from, $to) as $d) {
            $date = $d->toDateString();
            if ($d->isSunday() || $date === '2026-10-02' || in_array($date, $skip, true)) {
                continue;
            }
            [$in, $out] = $special[$date] ?? ['09:25', '19:05'];
            foreach (array_filter([$in, $out]) as $time) {
                $rows[] = ['emp_code' => $employee->biometric_emp_code, 'punch_date_time' => "{$date} {$time}:00"];
            }
        }
        app(TenantContext::class)->runAs($this->company->id, fn () => app(PunchRecorder::class)->recordFromDevice($branch, $rows));
    }

    /** HR opens and processes a run through the API; returns it fresh. */
    protected function processRun(Branch $branch, int $month, int $year = 2026): PayrollRun
    {
        $run = PayrollRun::withoutGlobalScopes()->where('branch_id', $branch->id)->where('year', $year)->where('month', $month)->first();
        $id = $run?->id ?? $this->actingAs($this->hr, 'sanctum')->postJson('/api/payroll-runs', ['branch_id' => $branch->id, 'month' => $month, 'year' => $year])
            ->assertCreated()->json('data.id');
        $this->actingAs($this->hr, 'sanctum')->postJson("/api/payroll-runs/{$id}/run")->assertOk();

        return PayrollRun::withoutGlobalScopes()->findOrFail($id);
    }

    protected function finalizeRun(PayrollRun $run): PayrollRun
    {
        $this->actingAs($this->owner, 'sanctum')->postJson("/api/payroll-runs/{$run->id}/finalize")->assertOk();

        return $run->fresh();
    }
}
