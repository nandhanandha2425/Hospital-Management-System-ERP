@php($rs = fn (int $p) => \App\Services\Billing\Money::format($p))
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Receipt {{ $payment->receipt_no }}</title>
<style>body{font:15px system-ui;max-width:600px;margin:2rem auto;padding:1rem;color:#111}button{font:inherit;min-height:44px;padding:.5rem 1.25rem;border:1px solid #444;border-radius:.4rem;background:#fff;color:#111;cursor:pointer}dl{display:grid;grid-template-columns:max-content 1fr;gap:.4rem 1rem}dt{color:#555}dd{margin:0}.amount{font-size:1.6rem;font-weight:700;font-variant-numeric:tabular-nums}.muted{color:#555}@media print{button{display:none}body{margin:0;max-width:none}}</style></head><body>
<button type="button" onclick="window.print()">Print</button>
<h1>{{ $hospital }}</h1>
<p class="muted">{{ $branch }} ({{ $branch_code }})</p>
<h2>Payment receipt {{ $payment->receipt_no }}</h2>
<dl>
<dt>Date</dt><dd>{{ $payment->received_at->setTimezone(config('hms.hospital_timezone'))->format('d M Y H:i') }}</dd>
<dt>Patient</dt><dd>{{ $patient->name }} · UHID {{ $patient->uhid }}</dd>
<dt>Invoice</dt><dd>{{ $invoice->invoice_no }}</dd>
<dt>Method</dt><dd>{{ strtoupper($payment->method->value) }}@if ($payment->reference) · Ref {{ $payment->reference }}@endif</dd>
<dt>Received by</dt><dd>{{ $payment->receiver?->name }}</dd>
<dt>Amount received</dt><dd class="amount">{{ $rs($payment->amount_paise) }}</dd>
<dt>Invoice total</dt><dd>{{ $rs($totals->total) }}</dd>
<dt>Balance due now</dt><dd>{{ $rs($totals->balance()) }}</dd>
</dl>
<p class="muted">All amounts in Indian rupees.@unless (app()->isProduction()) Synthetic demonstration data.@endunless</p>
</body></html>
