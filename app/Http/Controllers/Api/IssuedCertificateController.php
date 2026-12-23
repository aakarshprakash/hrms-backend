<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IssuedCertificate;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class IssuedCertificateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = IssuedCertificate::with(['employee.media', 'templateVersion'])->visibleTo($request->user());

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function show(IssuedCertificate $certificate): JsonResponse
    {
        $this->authorizeEmployeeVisible($certificate->employee_id);

        return response()->json(['data' => $certificate->load(['employee', 'templateVersion', 'request'])]);
    }

    public function pdf(IssuedCertificate $certificate): Response
    {
        $this->authorizeEmployeeVisible($certificate->employee_id);
        \App\Support\Auth\SecurityAudit::export(request(), 'certificate PDF', ['certificate_id' => $certificate->id, 'employee_id' => $certificate->employee_id], 1, $certificate);

        // Private storage; older certificates may still sit on the public disk.
        $disk = collect(['local', 'public'])->first(fn ($d) => $certificate->pdf_path && Storage::disk($d)->exists($certificate->pdf_path));

        if ($disk) {
            $contents = Storage::disk($disk)->get($certificate->pdf_path);
            return response($contents, 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'inline; filename="' . $certificate->certificate_number . '.pdf"',
            ]);
        }

        // Regenerate if missing
        $pdf      = Pdf::loadHtml($certificate->resolved_html)->setPaper('a4', 'portrait');
        $filename = \App\Support\Tenancy\TenantStorage::path($certificate->company_id, 'certificates/' . $certificate->certificate_number . '.pdf');
        Storage::disk('local')->put($filename, $pdf->output());

        $certificate->update(['pdf_path' => $filename]);

        return response($pdf->output(), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $certificate->certificate_number . '.pdf"',
        ]);
    }
}
