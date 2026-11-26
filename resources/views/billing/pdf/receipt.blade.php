@php
    use App\Domain\Billing\Services\DocumentPdf;
    $m = fn ($v) => DocumentPdf::money($v, $decimals);
@endphp
<html>
<head>
<style>
    body { font-family: dejavusans; font-size: 10pt; color: #1f2937; }
    .muted { color: #6b7280; }
    h1 { font-size: 16pt; margin: 0 0 2mm 0; }
    table { border-collapse: collapse; width: 100%; }
    td, th { padding: 2mm; }
    .lines th { background: #f3f4f6; text-align: left; border-bottom: 0.3mm solid #9ca3af; }
    .lines td { border-bottom: 0.2mm solid #e5e7eb; }
    .num { text-align: right; }
    .stamp { color: #b91c1c; font-size: 20pt; font-weight: bold; text-align: center; border: 0.6mm solid #b91c1c; padding: 2mm; }
</style>
</head>
<body>
<table>
    <tr>
        <td style="width: 55%">
            <h1>{{ $seller['name'] ?? '' }}</h1>
            <div class="muted">{{ $seller['address'] ?? '' }}</div>
            @if($seller['vat_number'] ?? null)<div>VAT no: {{ $seller['vat_number'] }}</div>@endif
        </td>
        <td style="text-align: right">
            <h1>RECEIPT</h1>
            <div>No: <b>{{ $receipt->number }}</b></div>
            <div>Date: {{ $receipt->receipt_date->format('d M Y') }}</div>
        </td>
    </tr>
</table>

@if($receipt->isVoid())<p class="stamp">VOID: {{ $receipt->void_reason }}</p>@endif

<p>Received from <b>{{ $receipt->customer->name }}</b> ({{ $receipt->customer->code }})
    the sum of <b>{{ $receipt->currency }} {{ $m($receipt->amount) }}</b>
    by {{ $receipt->method->label() }}@if($receipt->reference), ref. {{ $receipt->reference }}@endif.</p>

@if($receipt->allocations->isNotEmpty())
<table class="lines">
    <thead><tr><th>{{ __('Applied to') }}</th><th>{{ __('Date') }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
    <tbody>
    @foreach($receipt->allocations as $a)
        <tr><td>{{ $a->document->type->label() }} {{ $a->document->number }}</td><td>{{ $a->allocated_on->format('d M Y') }}</td><td class="num">{{ $m($a->amount) }}</td></tr>
    @endforeach
    </tbody>
</table>
@endif
@if((float) $receipt->unallocated() > 0)
    <p>Held as advance / on account: <b>{{ $receipt->currency }} {{ $m($receipt->unallocated()) }}</b></p>
@endif
@if($receipt->notes)<p class="muted">{{ $receipt->notes }}</p>@endif
<p class="muted" style="margin-top: 15mm">Received by: ______________________</p>
</body>
</html>
