<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\SchedulingException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Marks booked appointments whose slot ended more than the grace period ago as
 * no-show and clears their `slot_lock`. Runs for every branch.
 */
class MarkNoShowAppointments extends Command
{
    protected $signature = 'appointments:mark-no-shows';

    protected $description = 'Mark booked appointments as no-show once the slot end plus the grace period has passed';

    public function handle(AppointmentService $service): int
    {
        $cutoff = CarbonImmutable::now('UTC')->subMinutes(AppointmentService::graceMinutes());
        $marked = 0;

        Appointment::acrossBranches()
            ->where('status', AppointmentStatus::Booked->value)
            ->where('slot_end', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($appointments) use ($service, &$marked) {
                foreach ($appointments as $appointment) {
                    try {
                        $service->markNoShow($appointment);
                        $marked++;
                    } catch (SchedulingException) {
                        // Checked in or cancelled in the meantime: leave it alone.
                    }
                }
            });

        $this->info("Marked {$marked} appointment(s) as no-show.");

        return self::SUCCESS;
    }
}
