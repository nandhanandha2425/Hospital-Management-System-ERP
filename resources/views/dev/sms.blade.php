<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta http-equiv="refresh" content="10"><title>Test SMS inbox</title>
<style>body{font:16px system-ui;max-width:720px;margin:1.5rem auto;padding:1rem;color:#111}li{border:1px solid #cfe3d4;border-radius:.5rem;padding:.75rem 1rem;margin:.5rem 0;list-style:none}ul{padding:0}.muted{color:#555;font-size:.9rem}.note{background:#fff7e6;border:1px solid #f0c36d;border-radius:.5rem;padding:.75rem 1rem}</style></head><body>
<h1>Test SMS inbox</h1>
<p class="note">Local testing only. No real SMS is sent: sign-in codes appear here instead. This page does not exist in production. It refreshes every 10 seconds.</p>
@if (count($messages) === 0)
<p>No messages yet. Ask for a code on the patient sign-in page.</p>
@else
<ul>
@foreach ($messages as $m)
<li><div class="muted">To {{ $m['to'] }} · {{ \Carbon\CarbonImmutable::parse($m['sent_at'])->setTimezone(config('hms.hospital_timezone'))->format('d M Y, g:i:s A') }}</div><div>{{ $m['message'] }}</div></li>
@endforeach
</ul>
@endif
<p><a href="{{ route('patient.sign-in') }}">Back to patient sign-in</a></p>
</body></html>
