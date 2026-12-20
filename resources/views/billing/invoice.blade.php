@php($rs = fn (int $p) => \App\Services\Billing\Money::format($p))
@php($tz = config('hms.hospital_timezone'))
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $invoice['invoice_no'] ? 'Invoice '.$invoice['invoice_no'] : 'Draft invoice' }}</title>
<style>body{font:15px system-ui;max-width:850px;margin:2rem auto;padding:1rem;color:#111}button{font:inherit;min-height:44px;padding:.5rem 1.25rem;border:1px solid #444;border-radius:.4rem;background:#fff;color:#111;cursor:pointer}table{border-collapse:collapse;width:100%}th,td{text-align:left;border-bottom:1px solid #aaa;padding:.4rem .5rem}.r{text-align:right;font-variant-numeric:tabular-nums}.muted{color:#555}.flag{border:2px solid #111;padding:.25rem .5rem;display:inline-block;font-weight:600}@media screen and (max-width:32rem){body{padding:.75rem}thead{display:none}table,tbody,tfoot,tr,th,td{display:block}tbody tr{padding:.6rem 0;border-bottom:1px solid #aaa}th,td{border:0;padding:.1rem 0}.r{text-align:left}td.n,td.desc{display:inline;font-weight:700}td.n::after{content:". "}td[data-label]::before{content:attr(data-label) ": ";color:#555}td[data-label]:empty{display:none}tfoot{padding-top:.5rem}tfoot tr{display:flex;justify-content:space-between;gap:1rem}tfoot th{font-weight:400}}@media print{button{display:none}body{margin:0;max-width:none}}</style></head><body>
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
<tr><td class="n">{{ $i + 1 }}</td><td class="desc">{{ $item['description'] }}</td><td class="r" data-label="Qty">{{ $item['quantity'] }}</td><td class="r" data-label="Unit price">{{ $rs($item['unit_price_paise']) }}</td><td class="r" data-label="Amount">{{ $rs($item['amount_paise']) }}</td></tr>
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
<tr><td data-label="Receipt">{{ $p['receipt_no'] }}</td><td data-label="Date">{{ \Carbon\CarbonImmutable::parse($p['received_at'])->setTimezone($tz)->format('d M Y H:i') }}</td><td data-label="Method">{{ strtoupper($p['method']) }}</td><td class="r" data-label="Amount">{{ $rs($p['amount_paise']) }}</td></tr>
@endforeach
</tbody>
</table>
@endif
<p class="muted">All amounts in Indian rupees.@unless (app()->isProduction()) Synthetic demonstration data.@endunless</p>
</body></html>
