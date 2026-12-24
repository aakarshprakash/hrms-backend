@php
    $s = $exit->settlement ?? [];
    $money = fn ($v) => number_format((float) $v, 2);
    $earnings = collect($s['lines'] ?? [])->where('side', 'earning')->filter(fn ($l) => (float) $l['amount'] > 0);
    $deductions = collect($s['lines'] ?? [])->where('side', 'deduction')->filter(fn ($l) => (float) $l['amount'] > 0);
    $t = $s['totals'] ?? [];
    $emp = $exit->employee;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Full &amp; final settlement — {{ $emp->full_name }}</title>
<style>
    @page { margin: 28px 32px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #1e293b; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    .right { text-align: right; }
    .muted { color: #64748b; }
    .company { font-size: 15px; font-weight: bold; color: #0f172a; }
    .title { font-size: 11px; font-weight: bold; letter-spacing: 2px; color: #2563eb; }
    .rule { height: 3px; background: #2563eb; margin: 10px 0 12px; }
    .info td { padding: 4px 8px; width: 25%; vertical-align: top; border: 1px solid #e2e8f0; }
    .label { font-size: 8px; text-transform: uppercase; letter-spacing: .5px; color: #64748b; }
    .value { font-size: 10px; font-weight: bold; color: #0f172a; }
    .lines th { background: #f1f5f9; font-size: 8.5px; text-transform: uppercase; color: #475569; padding: 6px 8px; text-align: left; }
    .lines td { padding: 5px 8px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
    .lines .total td { border-top: 1px solid #cbd5e1; font-weight: bold; background: #f8fafc; }
    .net { background: #0f172a; color: #fff; }
    .net td { padding: 10px 14px; }
    .net .amt { font-size: 16px; font-weight: bold; text-align: right; }
    .note { font-size: 8px; color: #64748b; margin-top: 3px; }
    .sign td { padding-top: 46px; width: 33%; text-align: center; font-size: 9px; color: #475569; }
    .sign .line { border-top: 1px solid #94a3b8; margin: 0 14px; padding-top: 4px; }
</style>
</head>
<body>
<table>
    <tr>
        <td><div class="company">{{ $emp->branch?->company?->name ?? $emp->branch?->name }}</div>
            <div class="muted">{{ $emp->branch?->name }}{{ $emp->branch?->city ? ', ' . $emp->branch->city : '' }}</div></td>
        <td class="right"><div class="title">FULL &amp; FINAL SETTLEMENT</div>
            <div class="muted">Paid with {{ $s['posted']['month'] ?? $s['pay_month_label'] ?? '' }} payroll</div></td>
    </tr>
</table>
<div class="rule"></div>

<table class="info">
    <tr>
        <td><div class="label">Employee</div><div class="value">{{ $emp->full_name }}</div></td>
        <td><div class="label">Code</div><div class="value">{{ $emp->employee_code }}</div></td>
        <td><div class="label">Designation</div><div class="value">{{ $emp->designation?->title ?? '—' }}</div></td>
        <td><div class="label">Reason for leaving</div><div class="value">{{ \App\Models\EmployeeExit::typeLabel($exit->type) }}</div></td>
    </tr>
    <tr>
        <td><div class="label">Date of joining</div><div class="value">{{ $emp->date_of_joining?->format('d M Y') ?? '—' }}</div></td>
        <td><div class="label">Resignation / notice date</div><div class="value">{{ $exit->resignation_date->format('d M Y') }}</div></td>
        <td><div class="label">Last working day</div><div class="value">{{ $exit->last_working_day->format('d M Y') }}</div></td>
        <td><div class="label">Service</div><div class="value">{{ $s['gratuity']['service'] ?? '—' }}</div></td>
    </tr>
    <tr>
        <td><div class="label">Notice period</div><div class="value">{{ $s['notice']['period'] ?? 0 }} days</div></td>
        <td><div class="label">Notice served</div><div class="value">{{ $s['notice']['served'] ?? 0 }} days</div></td>
        <td><div class="label">Basic / Basic + DA</div><div class="value">{{ $money($s['pay']['basic'] ?? 0) }} / {{ $money($s['pay']['basic_da'] ?? 0) }}</div></td>
        <td><div class="label">Monthly gross</div><div class="value">{{ $money($s['pay']['gross'] ?? 0) }}</div></td>
    </tr>
</table>

<table class="lines" style="margin-top: 12px;">
    <tr><th style="width: 50%;">Earnings</th><th>Working</th><th class="right">Amount (₹)</th></tr>
    @forelse ($earnings as $l)
        <tr><td>{{ $l['label'] }}@if ($l['reason'])<div class="note">{{ $l['reason'] }}</div>@endif</td><td class="muted">{{ $l['working'] }}</td><td class="right">{{ $money($l['amount']) }}</td></tr>
    @empty
        <tr><td colspan="3" class="muted">None</td></tr>
    @endforelse
    <tr class="total"><td colspan="2">Total earnings</td><td class="right">{{ $money($t['earnings'] ?? 0) }}</td></tr>
</table>

<table class="lines" style="margin-top: 10px;">
    <tr><th style="width: 50%;">Deductions / recoveries</th><th>Working</th><th class="right">Amount (₹)</th></tr>
    @forelse ($deductions as $l)
        <tr><td>{{ $l['label'] }}@if ($l['reason'])<div class="note">{{ $l['reason'] }}</div>@endif</td><td class="muted">{{ $l['working'] }}</td><td class="right">{{ $money($l['amount']) }}</td></tr>
    @empty
        <tr><td colspan="3" class="muted">None</td></tr>
    @endforelse
    <tr class="total"><td colspan="2">Total deductions</td><td class="right">{{ $money($t['deductions'] ?? 0) }}</td></tr>
</table>

<table class="net" style="margin-top: 12px;">
    <tr>
        <td>Net settlement (earnings − deductions)</td>
        <td class="amt">₹ {{ $money($t['net'] ?? 0) }}</td>
    </tr>
</table>
@if (($s['final_salary']['available'] ?? false))
    <div class="note">Final month salary for {{ $s['final_salary']['month'] }} (estimated net ₹ {{ $money($s['final_salary']['net']) }}) is paid by the regular payroll run and is not included above.</div>
@endif
@if ((float) $exit->recoverable_amount > 0)
    <div class="note" style="color: #b91c1c; font-size: 10px;">Amount recoverable from the employee: ₹ {{ $money($exit->recoverable_amount) }}</div>
@endif
@if (! empty($s['gratuity']))
    <div class="note">Gratuity: {{ $s['gratuity']['reason'] }} {{ $s['gratuity']['eligible'] ? $s['gratuity']['working'] : '' }}</div>
@endif
@foreach ($s['notes'] ?? [] as $n)
    <div class="note">{{ $n }}</div>
@endforeach

<table class="sign">
    <tr>
        <td><div class="line">Prepared by{{ $exit->preparer ? ': ' . $exit->preparer->name : '' }}</div></td>
        <td><div class="line">Approved by{{ $exit->approver ? ': ' . $exit->approver->name : '' }}</div></td>
        <td><div class="line">Received by employee</div></td>
    </tr>
</table>
<div class="note" style="text-align: center; margin-top: 14px;">Status: {{ ucfirst($exit->status) }} · Generated {{ now()->format('d M Y H:i') }}</div>
</body>
</html>
