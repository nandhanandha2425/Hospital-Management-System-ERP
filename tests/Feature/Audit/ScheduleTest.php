<?php

use Illuminate\Console\Scheduling\Schedule;

it('schedules audit:verify and audit:export daily', function () {
    $events = collect(app(Schedule::class)->events())
        ->mapWithKeys(fn ($event) => [trim(str($event->command)->after('artisan')->replace(["'", '"'], '')) => $event->expression]);

    expect($events->get('audit:verify'))->toBe('30 1 * * *')
        ->and($events->get('audit:export'))->toBe('45 1 * * *');
});
