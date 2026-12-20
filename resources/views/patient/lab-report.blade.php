<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Lab report</title>
<style>body{font:15px system-ui;max-width:850px;margin:2rem auto;padding:1rem;color:#111}table{border-collapse:collapse;width:100%}th,td{text-align:left;border-bottom:1px solid #aaa;padding:.45rem .5rem;vertical-align:top}.muted{color:#555}.flag{font-weight:700}@media print{button{display:none}body{margin:0;max-width:none}}</style></head><body>
<button type="button" onclick="window.print()">Print</button>
<h1>{{ $hospital }}</h1>
<p class="muted">{{ $branch }} ({{ $branch_code }})</p>
<h2>Laboratory report</h2>
<p>Patient: {{ $patient['name'] }} · UHID: {{ $patient['uhid'] }} · {{ $patient['age_sex'] }}</p>
<p>Ordered on: {{ $ordered_on }}</p>
<table>
<thead><tr><th scope="col">Test</th><th scope="col">Result</th><th scope="col">Unit</th><th scope="col">Reference range</th><th scope="col">Flag</th></tr></thead>
<tbody>
@foreach ($rows as $row)
<tr>
<td>{{ $row['test'] }}@if ($row['accession'])<br><span class="muted">Sample {{ $row['accession'] }}</span>@endif</td>
<td>{{ $row['value'] }}</td>
<td>{{ $row['unit'] }}</td>
<td>{{ $row['ref_range'] }}</td>
<td class="flag">{{ match ($row['flag']) { 'low' => 'Low', 'high' => 'High', 'critical_low' => 'Critically low', 'critical_high' => 'Critically high', 'abnormal' => 'Abnormal', default => '' } }}</td>
</tr>
<tr><td colspan="5" class="muted">Checked by the lab: {{ $row['approved_by'] }}, {{ $row['approved_at'] }}. Released to you by {{ $row['released_by'] }}, {{ $row['released_at'] }}.</td></tr>
@endforeach
</tbody>
</table>
@if ($pending > 0)<p>{{ $pending }} more {{ $pending === 1 ? 'test is' : 'tests are' }} not ready yet. They will appear here after your doctor has reviewed them.</p>@endif
<p class="muted">Please discuss these results with your doctor.@unless (app()->isProduction()) Synthetic demonstration data.@endunless</p>
</body></html>
