<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Prescription</title>
<style>body{font:16px system-ui;max-width:850px;margin:2rem auto;padding:1rem;color:#111}table{border-collapse:collapse;width:100%}th,td{text-align:left;border-bottom:1px solid #aaa;padding:.5rem}@media print{button{display:none}body{margin:0;max-width:none}}</style></head><body>
<button onclick="window.print()">Print</button>
<h1>{{ $prescription->branch->name }}</h1><h2>Prescription</h2>
<p>Patient: {{ $prescription->patient->name }} · UHID: {{ $prescription->patient->uhid }}</p>
<p>Doctor: {{ $prescription->doctor->name }} · Date: {{ $prescription->created_at->format('d M Y') }} · Status: {{ $prescription->status->value }}</p>
<table><thead><tr><th>Medicine</th><th>Dose</th><th>Frequency</th><th>Duration</th><th>Route</th><th>Instructions</th></tr></thead><tbody>
@foreach($prescription->items as $item)<tr><td>{{ $item->medicine_name }} {{ $item->strength }} {{ $item->form }}</td><td>{{ $item->dose }}</td><td>{{ $item->frequency }}</td><td>{{ $item->duration_days }} days</td><td>{{ $item->route }}</td><td>{{ $item->instructions }}</td></tr>@endforeach
</tbody></table><p>{{ $prescription->advice }}</p></body></html>
