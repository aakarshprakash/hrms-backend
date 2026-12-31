<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Services\Enquiries\EnquiryFile;
use App\Support\Xlsx;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The Excel sheet for setting many salaries: a template listing the staff, and reading it back. Saves nothing itself. */
class SalarySheet
{
    private const CODE_HEADINGS = ['employeecode', 'empcode', 'code'];

    private const SALARY_HEADINGS = ['newmonthlysalary', 'monthlysalary', 'newsalary', 'monthlygross', 'gross', 'salary'];

    private const MAX_REPORTED_ERRORS = 50;

    /** @param  Collection<int, Employee>  $staff */
    public function template(Collection $staff): string
    {
        return Xlsx::build([
            ['Employee code', 'Name', 'Department', 'New monthly salary'],
            ...$staff->map(fn (Employee $e) => [$e->employee_code, $e->full_name, $e->department?->name, null])->values()->all(),
        ], [16, 28, 22, 20], [0], 'Salaries');
    }

    /**
     * Matches rows to staff by employee code. Rows with no salary are left out; ones that can't be used are reported.
     *
     * @param  Collection<int, Employee>  $staff
     * @return array{rows: list<array{employee_id: int, monthly_gross: float}>, errors: list<array{row: int, message: string}>, skipped: int}
     */
    public function read(UploadedFile $file, Collection $staff, ?int $ownEmployeeId): array
    {
        $byCode = $staff->keyBy(fn (Employee $e) => Str::lower($e->employee_code));
        $columns = null;
        $rows = $errors = [];
        foreach (EnquiryFile::rows($file) as $line => $cells) {
            if ($columns === null) {
                $columns = $this->columns($cells);

                continue;
            }
            $code = $cells[$columns['code']] ?? '';
            $salary = $cells[$columns['salary']] ?? '';
            if ($salary === '') {
                continue;
            }
            $employee = $byCode->get(Str::lower($code));
            $amount = $this->amount($salary);
            $error = match (true) {
                $code === '' => 'The employee code is missing.',
                ! $employee => "No active employee in this branch has the code {$code}.",
                $employee->id === $ownEmployeeId => 'Someone else must set your own salary.',
                isset($rows[$employee->id]) => "{$employee->full_name} ({$code}) is in the file more than once. The first row was used.",
                $amount === null => "“{$salary}” is not a salary for {$employee->full_name}. Enter only the amount, e.g. 25000.",
                default => null,
            };
            if ($error) {
                $errors[] = ['row' => $line, 'message' => $error];
            } else {
                $rows[$employee->id] = ['employee_id' => $employee->id, 'monthly_gross' => $amount];
            }
        }
        if (! $rows && ! $errors) {
            throw ValidationException::withMessages(['file' => 'No salaries found. Fill in the “New monthly salary” column and upload the file again.']);
        }

        return ['rows' => array_values($rows), 'errors' => array_slice($errors, 0, self::MAX_REPORTED_ERRORS), 'skipped' => count($errors)];
    }

    /** @return array{code: int, salary: int} */
    private function columns(array $headings): array
    {
        $headings = array_map(fn ($h) => preg_replace('/[^a-z]/', '', Str::lower($h)), $headings);
        $find = fn (array $names) => collect($names)->map(fn ($n) => array_search($n, $headings, true))->first(fn ($i) => $i !== false);
        [$code, $salary] = [$find(self::CODE_HEADINGS), $find(self::SALARY_HEADINGS)];
        if ($code === null || $salary === null) {
            throw ValidationException::withMessages(['file' => 'The first row needs the headings “Employee code” and “New monthly salary”. Download the template to start from.']);
        }

        return ['code' => $code, 'salary' => $salary];
    }

    /** "25000", "₹25,000" or "1,25,000.50"; null for anything unclear, such as "25,50", so it is never guessed. */
    private function amount(string $text): ?float
    {
        $text = preg_replace('/^(₹|rs\.?|inr)\s*/iu', '', $text);

        return preg_match('/^(\d+|\d{1,3}(,\d{2,3})*,\d{3})(\.\d+)?$/', $text) ? round((float) str_replace(',', '', $text), 2) : null;
    }
}
