@php
    use App\Domain\Billing\Services\DocumentPdf;
    $m = fn ($v) => DocumentPdf::money($v, $decimals);
    $hasTax = (float) $doc->tax_total > 0 || $doc->lines->contains(fn ($l) => (float) $l->tax_rate > 0);
    $hasDiscount = (float) $doc->discount_total > 0;
@endphp
<html>
<head>
<style>
    body { font-family: dejavusans; font-size: 9.5pt; color: #1f2937; }
    .muted { color: #6b7280; }
    h1 { font-size: 16pt; margin: 0 0 2mm 0; }
    table { border-collapse: collapse; width: 100%; }
    .head td { vertical-align: top; }
    .box { border: 0.3mm solid #d1d5db; padding: 3mm; }
    .lines th { background: #f3f4f6; text-align: left; padding: 2mm; border-bottom: 0.3mm solid #9ca3af; font-size: 8.5pt; }
    .lines td { padding: 2mm; border-bottom: 0.2mm solid #e5e7eb; }
    .num { text-align: right; white-space: nowrap; }
    .totals td { padding: 1.2mm 2mm; }
    .grand td { font-weight: bold; font-size: 11pt; border-top: 0.4mm solid #111827; }
    .stamp { color: #b91c1c; font-size: 22pt; font-weight: bold; text-align: center; border: 0.6mm solid #b91c1c; padding: 2mm; }
</style>
</head>
<body>
<table class="head">
    <tr>
        <td style="width: 55%">
            <h1>{{ $seller['name'] ?? '' }}</h1>
            @if(($seller['trading_name'] ?? null) && $seller['trading_name'] !== $seller['name'])<div>{{ $seller['trading_name'] }}</div>@endif
            <div class="muted">{{ $seller['address'] ?? '' }}</div>
            <div class="muted">{{ collect([$seller['phone'] ?? null, $seller['email'] ?? null])->filter()->implode(' · ') }}</div>
            @if($seller['vat_number'] ?? null)<div>VAT no: <b>{{ $seller['vat_number'] }}</b></div>@endif
            @if($seller['cr_number'] ?? null)<div>CR no: {{ $seller['cr_number'] }}</div>@endif
        </td>
        <td style="width: 45%; text-align: right">
            <h1>{{ strtoupper($doc->type->label()) }}</h1>
            <div>No: <b>{{ $doc->displayNumber() }}</b></div>
            <div>Date: {{ $doc->issue_date->format('d M Y') }}</div>
            @if($doc->due_date)<div>Due: {{ $doc->due_date->format('d M Y') }}</div>@endif
            @if($doc->valid_until)<div>Valid until: {{ $doc->valid_until->format('d M Y') }}</div>@endif
            @if($doc->related)<div>Ref: {{ $doc->related->displayNumber() }}</div>@endif
            @if($doc->customer_reference)<div>Your ref: {{ $doc->customer_reference }}</div>@endif
            <div>Currency: {{ $doc->currency }}</div>
        </td>
    </tr>
</table>

@if($doc->status->value === 'void')
    <p class="stamp">VOID: {{ $doc->void_reason }}</p>
@elseif($doc->status->value === 'draft')
    <p class="stamp" style="color:#6b7280;border-color:#6b7280">DRAFT: not a valid document</p>
@endif

<div class="box" style="margin: 5mm 0">
    <div class="muted">Bill to</div>
    <div><b>{{ $buyer['legal_name'] ?? null ?: $buyer['name'] }}</b> @if($buyer['code'] ?? null)<span class="muted">({{ $buyer['code'] }})</span>@endif</div>
    @if($buyer['address'] ?? null)<div>{{ $buyer['address'] }}</div>@endif
    @if($buyer['tax_number'] ?? null)<div>VAT no: {{ $buyer['tax_number'] }}</div>@endif
    @if($buyer['cr_number'] ?? null)<div>CR no: {{ $buyer['cr_number'] }}</div>@endif
</div>

<table class="lines">
    <thead>
    <tr>
        <th style="width: 5%">#</th>
        <th>{{ __('Description') }}</th>
        <th class="num">{{ __('Qty') }}</th>
        <th class="num">{{ __('Unit price') }}</th>
        @if($hasDiscount)<th class="num">{{ __('Discount') }}</th>@endif
        @if($hasTax)<th class="num">{{ __('Tax') }}</th>@endif
        <th class="num">{{ __('Amount') }}</th>
    </tr>
    </thead>
    <tbody>
    @foreach($doc->lines as $line)
        <tr>
            <td>{{ $line->line_no }}</td>
            <td>{{ $line->description }}</td>
            <td class="num">{{ rtrim(rtrim($line->quantity, '0'), '.') }}</td>
            <td class="num">{{ $m($line->unit_price) }}</td>
            @if($hasDiscount)<td class="num">{{ (float) $line->discount_amount ? $m($line->discount_amount) : '' }}</td>@endif
            @if($hasTax)<td class="num">{{ rtrim(rtrim($line->tax_rate, '0'), '.') }}%<br><span class="muted">{{ $m($line->tax_amount) }}</span></td>@endif
            <td class="num">{{ $m($line->line_total) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="totals" style="width: 45%; margin-left: 55%; margin-top: 4mm">
    <tr><td>Subtotal</td><td class="num">{{ $m($doc->subtotal) }}</td></tr>
    @if($hasDiscount)<tr><td>Discount</td><td class="num">-{{ $m($doc->discount_total) }}</td></tr>@endif
    @if($hasTax)<tr><td>Tax</td><td class="num">{{ $m($doc->tax_total) }}</td></tr>@endif
    <tr class="grand"><td>Total {{ $doc->currency }}</td><td class="num">{{ $m($doc->total) }}</td></tr>
    @if($doc->type->isReceivable() && $doc->status->isFinal())
        <tr><td class="muted">Paid / credited</td><td class="num muted">{{ $m(bcsub($doc->total, $doc->outstanding(), 3)) }}</td></tr>
        <tr><td><b>Balance due</b></td><td class="num"><b>{{ $m($doc->outstanding()) }}</b></td></tr>
    @endif
</table>

@if($doc->notes)<p><b>Notes:</b> {{ $doc->notes }}</p>@endif
@if($doc->terms)<p class="muted"><b>Terms:</b> {!! nl2br(e($doc->terms)) !!}</p>@endif
@if($footer)<p class="muted" style="text-align:center; margin-top: 8mm">{{ $footer }}</p>@endif
</body>
</html>
