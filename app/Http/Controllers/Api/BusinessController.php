<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Businesses (legal entities) of the organisation: their names and
 * statutory registrations. Company-level settings: writes need
 * settings.manage AND company-wide access, so a branch admin can't create
 * or re-badge a legal entity.
 */
class BusinessController extends Controller
{
    public function index(): JsonResponse
    {
        $businesses = Business::withCount('branches')->orderBy('name')->get();

        return response()->json(['data' => $businesses]);
    }

    public function show(Business $business): JsonResponse
    {
        return response()->json(['data' => $business->loadCount('branches')]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeCompanyWide();
        $business = Business::create($this->validated($request) + ['company_id' => app(TenantContext::class)->id()]);

        return response()->json(['data' => $business->loadCount('branches'), 'message' => 'Business created.'], 201);
    }

    public function update(Request $request, Business $business): JsonResponse
    {
        $this->authorizeCompanyWide();
        $business->update($this->validated($request));

        return response()->json(['data' => $business->fresh()->loadCount('branches'), 'message' => 'Business saved.']);
    }

    public function destroy(Business $business): JsonResponse
    {
        $this->authorizeCompanyWide();
        abort_if($business->branches()->exists(), 422, 'Move this business\'s branches to another business first.');
        $business->delete();

        return response()->json(['message' => 'Business deleted.']);
    }

    private function authorizeCompanyWide(): void
    {
        abort_unless($this->actor()->hasCompanyWideAccess(), 403, 'Only company-wide administrators can manage businesses.');
    }

    private function validated(Request $request): array
    {
        // Registrations are upper-case; PF/ESI codes are often typed with spaces or slashes.
        $upper = fn ($v) => is_string($v) ? strtoupper(trim($v)) : $v;
        $compact = fn ($v) => is_string($v) ? preg_replace('/[\s\/-]+/', '', strtoupper($v)) : $v;
        $request->merge(array_filter([
            'pan' => $upper($request->input('pan')),
            'tan' => $upper($request->input('tan')),
            'gstin' => $upper($request->input('gstin')),
            'bank_ifsc' => $upper($request->input('bank_ifsc')),
            'pf_establishment_code' => $compact($request->input('pf_establishment_code')),
            'esi_employer_code' => $compact($request->input('esi_employer_code')),
        ], fn ($v) => $v !== null && $v !== ''));

        return $request->validate([
            'name' => [$request->isMethod('POST') ? 'required' : 'sometimes', 'string', 'max:191'],
            'legal_name' => ['nullable', 'string', 'max:191'],
            'pan' => ['nullable', 'string', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'],
            'tan' => ['nullable', 'string', 'regex:/^[A-Z]{4}[0-9]{5}[A-Z]$/'],
            // EPFO establishment code: region(2) + office(3) + 7-digit number, optional 3-digit extension.
            'pf_establishment_code' => ['nullable', 'string', 'regex:/^[A-Z]{5}[0-9]{7}([0-9]{3})?$/'],
            'esi_employer_code' => ['nullable', 'string', 'regex:/^[0-9]{17}$/'],
            'pt_registration' => ['nullable', 'string', 'max:40'],
            'gstin' => ['nullable', 'string', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'salary_debit_account' => ['nullable', 'string', 'regex:/^[0-9]{6,20}$/'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_ifsc' => ['nullable', 'string', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'pan.regex' => 'PAN must look like ABCDE1234F.',
            'tan.regex' => 'TAN must look like ABCD12345E.',
            'pf_establishment_code.regex' => 'PF establishment code must look like KRKCH0012345 (optionally with a 3-digit extension).',
            'esi_employer_code.regex' => 'ESI employer code is 17 digits.',
            'gstin.regex' => 'GSTIN must be 15 characters, like 32ABCDE1234F1Z5.',
            'bank_ifsc.regex' => 'IFSC must look like SBIN0001234.',
            'salary_debit_account.regex' => 'Account number must be 6 to 20 digits.',
        ]);
    }
}
