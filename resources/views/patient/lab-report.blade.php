<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Lab report</title>
<style>body{font:15px system-ui;max-width:850px;margin:2rem auto;padding:1rem;color:#111}button{font:inherit;min-height:44px;padding:.5rem 1.25rem;border:1px solid #444;border-radius:.4rem;background:#fff;color:#111;cursor:pointer}button:disabled{border-color:#bbb;background:#f3f3f3;color:#6b6b6b;cursor:not-allowed}table{border-collapse:collapse;width:100%}th,td{text-align:left;border-bottom:1px solid #aaa;padding:.45rem .5rem;vertical-align:top}.muted{color:#555}.flag{font-weight:700}.status{display:inline-block;margin-top:.25rem;padding:.05rem .4rem;border:1px solid #0369a1;border-radius:.3rem;color:#075985;font-size:13px;font-weight:700}tr.updating td{background:#f0f9ff}.print-note{margin:.5rem 0 0}.print-blocked{display:none}@media screen and (max-width:32rem){body{padding:.75rem}thead{display:none}table,tbody,tr,td{display:block}td{border:0;padding:.1rem 0}tr{padding-top:.6rem}tr:not(.note)>td:first-child{font-weight:700}td .muted{font-weight:400}td[data-label]::before{content:attr(data-label) ": ";color:#555;font-weight:400}td[data-label]:empty{display:none}tr.note{padding-top:.25rem}tr.updating td{padding-left:.5rem;padding-right:.5rem}tr.note td,tr.updating td:last-child{padding-bottom:.6rem;border-bottom:1px solid #aaa}}@media print{button,.print-note{display:none}body{margin:0;max-width:none}.no-print .report{display:none}.no-print .print-blocked{display:block}}</style></head>
<body @class(['no-print' => ! $printable])>
@if ($printable)
<button type="button" onclick="window.print()">Print</button>
@else
<button type="button" disabled aria-describedby="print-note">Print</button>
<p id="print-note" class="print-note">Printing is turned off until your doctor shares the new result.</p>
<p class="print-blocked">This report is being updated. Your doctor will share the new result. You can print the report after that.</p>
@endif
<div class="report">
<h1>{{ $hospital }}</h1>
<p class="muted">{{ $branch }} ({{ $branch_code }})</p>
<h2>Laboratory report</h2>
<p>Patient: {{ $patient['name'] }} · UHID: {{ $patient['uhid'] }} · {{ $patient['age_sex'] }}</p>
<p>Ordered on: {{ $ordered_on }}</p>
<table>
<thead><tr><th scope="col">Test</th><th scope="col">Result</th><th scope="col">Unit</th><th scope="col">Reference range</th><th scope="col">Flag</th></tr></thead>
<tbody>
@foreach ($rows as $row)
@if ($row['state'] === 'updating')
<tr class="updating">
<td>{{ $row['test'] }}@if ($row['accession'])<br><span class="muted">Sample {{ $row['accession'] }}</span>@endif</td>
<td colspan="4"><strong>Being updated.</strong> Your doctor will share the new result.</td>
</tr>
@else
<tr>
<td>{{ $row['test'] }}@if ($row['accession'])<br><span class="muted">Sample {{ $row['accession'] }}</span>@endif</td>
<td data-label="Result">{{ $row['value'] }}@if ($row['previous_released_at'])<br><span class="status">Corrected result</span>@endif</td>
<td data-label="Unit">{{ $row['unit'] }}</td>
<td data-label="Reference range">{{ $row['ref_range'] }}</td>
<td class="flag" data-label="Flag">{{ match ($row['flag']) { 'low' => 'Low', 'high' => 'High', 'critical_low' => 'Critically low', 'critical_high' => 'Critically high', 'abnormal' => 'Abnormal', default => '' } }}</td>
</tr>
<tr class="note"><td colspan="5" class="muted">@if ($row['previous_released_at'])Corrected result. It replaces the result released to you on {{ $row['previous_released_at'] }}. @endif Checked by the lab: {{ $row['approved_by'] }}, {{ $row['approved_at'] }}. Released to you by {{ $row['released_by'] }}, {{ $row['released_at'] }}.</td></tr>
@endif
@endforeach
</tbody>
</table>
@if ($pending > 0)<p>{{ $pending }} more {{ $pending === 1 ? 'test is' : 'tests are' }} not ready yet. They will appear here after your doctor has reviewed them.</p>@endif
<p class="muted">Please discuss these results with your doctor.@unless (app()->isProduction()) Synthetic demonstration data.@endunless</p>
</div>
</body></html>
