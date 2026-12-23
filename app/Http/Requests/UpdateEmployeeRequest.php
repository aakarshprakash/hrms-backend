<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // An employee with a genuinely empty last name (single-name staff,
        // common for records without a full legal name on file) round-trips
        // through the edit form as an empty string, which
        // ConvertEmptyStringsToNull turns into null -- failing the "string"
        // rule below even though nothing actually changed. Restore it.
        if ($this->has('last_name') && $this->input('last_name') === null) {
            $this->merge(['last_name' => '']);
        }

        $this->merge(StoreEmployeeRequest::normalisedIds($this));
    }

    /**
     * Values the form sends back unchanged (incl. the masked PAN / account a
     * viewer without employees.sensitive sees) are left out, so records saved
     * before the format rules existed can still be edited.
     */
    public function validationData(): array
    {
        $data = parent::validationData();
        $employee = $this->route('employee');
        if (! $employee instanceof Employee) {
            return $data;
        }

        foreach (['employee_code', 'tax_id', 'bank_ifsc_code', ...Employee::SENSITIVE] as $key) {
            if (! array_key_exists($key, $data) || ! is_string($data[$key])) {
                continue;
            }
            $current = (string) $employee->getAttribute($key);
            $plain = preg_replace('/\s+/', '', $current);
            $masked = str_repeat('X', max(0, strlen($plain) - 4)) . substr($plain, -4);
            if ($current !== '' && in_array(strtoupper($data[$key]), [strtoupper($current), $masked], true)) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    public function withValidator($validator): void
    {
        // date_of_joining may not be in an update, so compare with the stored one.
        $validator->after(function ($validator) {
            $leaving = $this->input('date_of_leaving');
            $joining = $this->input('date_of_joining', $this->route('employee')?->date_of_joining?->toDateString());
            if ($leaving && $joining && ! $validator->errors()->has('date_of_leaving') && strtotime($leaving) < strtotime($joining)) {
                $validator->errors()->add('date_of_leaving', 'The date of leaving must be on or after the date of joining.');
            }
        });
    }

    public function rules(): array
    {
        return [
            'branch_id' => ['sometimes', 'integer', 'exists:branches,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'designation_id' => ['nullable', 'integer', 'exists:designations,id'],
            'employee_code' => [
                'sometimes',
                'string',
                'max:191',
                ...StoreEmployeeRequest::CODE_RULES,
                Rule::unique('employees', 'employee_code')->where('company_id', app(TenantContext::class)->id())->ignore($this->route('employee')),
            ],
            'biometric_emp_code' => [
                'nullable', 'string', 'max:50',
                Rule::unique('employees', 'biometric_emp_code')
                    ->where(fn ($q) => $q->where('branch_id', $this->input('branch_id', $this->route('employee')?->branch_id)))
                    ->ignore($this->route('employee')),
            ],
            'first_name' => ['sometimes', 'string', 'max:191'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:191'],
            'email' => ['sometimes', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:50'],
            'date_of_birth' => ['nullable', 'date'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'date_of_joining' => ['sometimes', 'date'],
            'employment_type' => ['sometimes', Rule::in(['full_time', 'part_time', 'contract', 'intern'])],
            'reporting_manager_id' => ['nullable', 'integer', 'exists:employees,id'],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'terminated'])],
        ] + StoreEmployeeRequest::profileRules();
    }
}
