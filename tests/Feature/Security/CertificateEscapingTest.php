<?php

namespace Tests\Feature\Security;

use App\Services\CertificateResolverService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit #10: employee data placed into certificate HTML is escaped (dompdf renders it). */
class CertificateEscapingTest extends TestCase
{
    use RefreshDatabase;

    public function test_placeholders_are_html_escaped(): void
    {
        $branch = $this->makeBranch($company = $this->makeCompany());
        ['employee' => $emp] = $this->makeUser('employee', $branch, true, ['first_name' => '<img src="data:image/svg+xml,x">', 'last_name' => 'Evil']);
        app(TenantContext::class)->set($company->id);

        $html = app(CertificateResolverService::class)->resolve('<p>{{employee_name}}</p>', $emp->fresh());

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;img', $html);
        $this->assertSame('<p>No &amp; 1</p>', app(CertificateResolverService::class)->resolveWithCertNumber('<p>{{certificate_number}}</p>', 'No & 1'));
    }
}
