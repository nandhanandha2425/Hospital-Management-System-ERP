<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Prescription</title>
<style>body{font:16px system-ui;max-width:850px;margin:2rem auto;padding:1rem;color:#111}button{font:inherit;min-height:44px;padding:.5rem 1.25rem;border:1px solid #444;border-radius:.4rem;background:#fff;color:#111;cursor:pointer}table{border-collapse:collapse;width:100%}th,td{text-align:left;border-bottom:1px solid #aaa;padding:.5rem}@media screen and (max-width:32rem){body{padding:.75rem}thead{display:none}table,tbody,tr,td{display:block}tr{padding:.6rem 0;border-bottom:1px solid #aaa}td{border:0;padding:.1rem 0}td:first-child{font-weight:700}td[data-label]::before{content:attr(data-label) ": ";color:#555;font-weight:400}td[data-label]:empty{display:none}}@media print{button{display:none}body{margin:0;max-width:none}}</style></head><body>
<button onclick="window.print()">Print</button>
<h1>{{ $prescription->branch->name }}</h1><h2>Prescription</h2>
<p>Patient: {{ $prescription->patient->name }} · UHID: {{ $prescription->patient->uhid }}</p>
<p>Doctor: {{ $prescription->doctor->name }} · Date: {{ $prescription->created_at->format('d M Y') }} · Status: {{ $prescription->status->value }}</p>
<table><thead><tr><th>Medicine</th><th>Dose</th><th>Frequency</th><th>Duration</th><th>Route</th><th>Instructions</th></tr></thead><tbody>
@foreach($prescription->items as $item)<tr><td>{{ $item->medicine_name }} {{ $item->strength }} {{ $item->form }}</td><td data-label="Dose">{{ $item->dose }}</td><td data-label="Frequency">{{ $item->frequency }}</td><td data-label="Duration">{{ $item->duration_days }} days</td><td data-label="Route">{{ $item->route }}</td><td data-label="Instructions">{{ $item->instructions }}</td></tr>@endforeach
</tbody></table><p>{{ $prescription->advice }}</p></body></html>
