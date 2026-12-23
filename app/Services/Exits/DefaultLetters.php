<?php

namespace App\Services\Exits;

use App\Models\CertificateTemplate;
use App\Models\Employee;
use App\Models\Scopes\BranchScope;

/**
 * Relieving and experience letters come from the branch's published certificate template of that
 * type (editable in Certificates). A branch without one gets these defaults, created on first use.
 */
final class DefaultLetters
{
    public const TYPES = ['relieving' => 'Relieving letter', 'experience' => 'Experience letter'];

    private const BODIES = [
        'relieving' => <<<'HTML'
<p style="text-align:right">Date: {{issue_date}}</p>
<h2 style="text-align:center">RELIEVING LETTER</h2>
<p>To,<br><strong>{{employee_name}}</strong><br>Employee code: {{employee_code}}</p>
<p>Dear {{employee_name}},</p>
<p>This is to confirm that you have been relieved from your duties as <strong>{{designation}}</strong>
in the {{department}} department of <strong>{{company_name}}</strong> at the close of business on
<strong>{{date_of_leaving}}</strong>.</p>
<p>You were with us from {{date_of_joining}} to {{date_of_leaving}}. Your full and final settlement has
been processed as per company policy.</p>
<p>We thank you for your contribution and wish you the very best in your future endeavours.</p>
<p>For <strong>{{company_name}}</strong></p>
<p><br><br>Authorised signatory</p>
HTML,
        'experience' => <<<'HTML'
<p style="text-align:right">Date: {{issue_date}}</p>
<h2 style="text-align:center">EXPERIENCE CERTIFICATE</h2>
<p style="text-align:center">TO WHOMSOEVER IT MAY CONCERN</p>
<p>This is to certify that <strong>{{employee_name}}</strong> (Employee code: {{employee_code}}) was employed
with <strong>{{company_name}}</strong> from <strong>{{date_of_joining}}</strong> to
<strong>{{date_of_leaving}}</strong>. At the time of leaving, they held the position of
<strong>{{designation}}</strong> in the {{department}} department.</p>
<p>During their tenure we found them sincere and hardworking. We wish them success in their future career.</p>
<p>For <strong>{{company_name}}</strong></p>
<p><br><br>Authorised signatory</p>
HTML,
    ];

    public static function templateFor(Employee $employee, string $type, ?int $userId): CertificateTemplate
    {
        return CertificateTemplate::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $employee->branch_id)->where('type', $type)->where('status', 'published')
            ->latest('id')->first()
            ?? CertificateTemplate::create([
                'branch_id' => $employee->branch_id,
                'name' => self::TYPES[$type],
                'type' => $type,
                'html_body' => self::BODIES[$type],
                'status' => 'published',
                'created_by' => $userId,
            ]);
    }
}
