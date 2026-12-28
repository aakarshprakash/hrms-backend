<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>{{ $title }} — {{ $chequeLine }}</title>
<style>
    @page { margin: 32px 40px 90px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #111; margin: 0; }
    table { border-collapse: collapse; }
    .head { width: 100%; }
    .company { font-size: 20px; font-weight: bold; letter-spacing: .5px; }
    .title { text-align: center; font-size: 12px; font-weight: bold; margin: 18px 0 10px; }
    .ch { font-size: 10px; font-weight: bold; margin-bottom: 3px; }
    .grid { width: 100%; }
    .grid th, .grid td { border: 1px solid #000; padding: 3px 5px; }
    .grid th { font-size: 9px; text-align: left; }
    .num { text-align: right; }
    .total td { font-weight: bold; }
    .sign { width: 100%; margin-top: 46px; }
    .sign td { width: 50%; font-size: 9px; color: #333; padding-top: 4px; }
    .footer { position: fixed; bottom: -60px; left: 0; right: 0; border-top: 1px solid #999; padding-top: 6px; font-size: 8.5px; color: #333; text-align: center; }
</style>
</head>
<body>

<table class="head">
    <tr>
        <td class="company">{{ strtoupper($company?->name ?? '') }}</td>
        <td style="text-align: right;">
            @if ($logo && file_exists($logo))
                <img src="{{ $logo }}" style="height: 40px;">
            @endif
        </td>
    </tr>
</table>

<div class="title">{{ $title }}</div>
<div class="ch">{{ $chequeLine }}</div>

<table class="grid">
    <thead>
        <tr>
            <th>Serial_No</th><th>Debit_Ac</th><th class="num">Amount</th><th>IFSC_Code</th>
            <th>Credit_Ac_No</th><th>Beneficiary_Name</th><th>Scheme_Type</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $r)
            <tr>
                <td>{{ $r['serial'] }}</td>
                <td>{{ $debitAccount }}</td>
                <td class="num">{{ number_format($r['amount'], 2, '.', '') }}</td>
                <td>{{ $r['ifsc'] }}</td>
                <td>{{ $r['account'] }}</td>
                <td>{{ $r['name'] }}</td>
                <td>SB</td>
            </tr>
        @endforeach
        <tr class="total">
            <td></td><td>TOTAL</td><td class="num">{{ number_format($total, 2, '.', '') }}</td><td></td><td></td><td></td><td></td>
        </tr>
    </tbody>
</table>

<table class="sign">
    <tr>
        <td>Authorised signatory</td>
        <td style="text-align: right;">Authorised signatory &amp; seal</td>
    </tr>
</table>

<div class="footer">
    {{ collect([$company?->address_line1, $company?->address_line2, $company?->city, $company?->postal_code])->filter()->implode(', ') }}
    @if ($company?->phone) &nbsp;·&nbsp; Tel: {{ $company->phone }} @endif
    @if ($company?->email) &nbsp;·&nbsp; {{ $company->email }} @endif
    @if ($company?->website) &nbsp;·&nbsp; {{ $company->website }} @endif
</div>

</body>
</html>
