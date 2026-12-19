@php($rs = fn (int $p) => \App\Services\Billing\Money::format($p))
@php($tz = config('hms.hospital_timezone'))
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>{{ $invoice['invoice_no'] ? 'Invoice '.$invoice['invoice_no'] : 'Draft invoice' }}</title>
<style>body{font:15px system-ui;max-width:850px;margin:2rem auto;padding:1rem;color:#111}table{border-collapse:collapse;width:100%}th,td{text-align:left;border-bottom:1px solid #aaa;padding:.4rem .5rem}.r{text-align:right;font-variant-numeric:tabular-nums}.muted{color:#555}.flag{border:2px solid #111;padding:.25rem .5rem;display:inline-block;font-weight:600}@media print{button{display:none}body{margin:0;max-width:none}}</style></head><body>
<button type="button" onclick="window.print()">Print</button>
<header>
<h1>{{ $hospital }}</h1>
<p class="muted">{{ $branch }} ({{ $branch_code }})</p>
<h2>{{ $invoice['status'] === 'draft' ? 'Draft invoice (not valid for payment)' : 'Invoice' }} {{ $invoice['invoice_no'] }}</h2>
@if ($invoice['status'] === 'cancelled')<p class="flag">CANCELLED</p>@endif
</header>
<p>Patient: {{ $patient['name'] }} · UHID: {{ $patient['uhid'] }}</p>
<p>
@if ($invoice['issued_at'])Date: {{ \Carbon\CarbonImmutable::parse($invoice['issued_at'])->setTimezone($tz)->format('d M Y') }}@endif
@if ($encounter) · Visit: {{ $encounter['date'] }} {{ $encounter['token'] }} · Doctor: {{ $encounter['doctor'] }}@endif
</p>
<table>
<thead><tr><th scope="col">#</th><th scope="col">Description</th><th scope="col" class="r">Qty</th><th scope="col" class="r">Unit price</th><th scope="col" class="r">Amount</th></tr></thead>
<tbody>
@foreach ($items as $i => $item)
<tr><td>{{ $i + 1 }}</td><td>{{ $item['description'] }}</td><td class="r">{{ $item['quantity'] }}</td><td class="r">{{ $rs($item['unit_price_paise']) }}</td><td class="r">{{ $rs($item['amount_paise']) }}</td></tr>
@endforeach
</tbody>
<tfoot>
<tr><th colspan="4" class="r">Subtotal</th><td class="r">{{ $rs($invoice['subtotal_paise']) }}</td></tr>
@if ($invoice['discount_paise'] > 0)<tr><th colspan="4" class="r">Discount ({{ $invoice['discount_reason'] }})</th><td class="r">-{{ $rs($invoice['discount_paise']) }}</td></tr>@endif
<tr><th colspan="4" class="r">Total</th><td class="r"><strong>{{ $rs($invoice['total_paise']) }}</strong></td></tr>
<tr><th colspan="4" class="r">Paid</th><td class="r">{{ $rs($invoice['paid_paise']) }}</td></tr>
@if ($invoice['refunded_paise'] > 0)<tr><th colspan="4" class="r">Refunded</th><td class="r">-{{ $rs($invoice['refunded_paise']) }}</td></tr>@endif
<tr><th colspan="4" class="r">Balance due</th><td class="r"><strong>{{ $rs($invoice['balance_paise']) }}</strong></td></tr>
</tfoot>
</table>
@if (count($payments))
<h3>Payments</h3>
<table>
<thead><tr><th scope="col">Receipt</th><th scope="col">Date</th><th scope="col">Method</th><th scope="col" class="r">Amount</th></tr></thead>
<tbody>
@foreach ($payments as $p)
<tr><td>{{ $p['receipt_no'] }}</td><td>{{ \Carbon\CarbonImmutable::parse($p['received_at'])->setTimezone($tz)->format('d M Y H:i') }}</td><td>{{ strtoupper($p['method']) }}</td><td class="r">{{ $rs($p['amount_paise']) }}</td></tr>
@endforeach
</tbody>
</table>
@endif
<p class="muted">All amounts in Indian rupees.@unless (app()->isProduction()) Synthetic demonstration data.@endunless</p>
</body></html>
