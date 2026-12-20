<script setup lang="ts">
import { formatRupees } from '@/components/hms/money';
import StatusPill from '@/components/hms/StatusPill.vue';
import { appointmentTone } from '@/components/patient/appointmentTone';
import LinkNotices from '@/components/patient/LinkNotices.vue';
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalAppointment, PortalLink } from '@/types/patient';
import { Link } from '@inertiajs/vue3';
import { CalendarDays, CalendarPlus, ChevronRight, FileText, Receipt, UserRound } from 'lucide-vue-next';

defineProps<{
    first_name: string;
    next_appointment: PortalAppointment | null;
    links: PortalLink[];
    counts: { upcoming: number; documents: number; outstanding_paise: number };
}>();
</script>

<template>
    <PatientLayout title="My dashboard">
        <h1 class="text-2xl font-semibold">Hello{{ first_name ? `, ${first_name}` : '' }}</h1>

        <LinkNotices :links="links" class="mt-4" />

        <Link
            href="/patient/book"
            class="mt-5 flex min-h-16 w-full items-center justify-center gap-3 rounded-xl bg-primary px-5 text-xl font-semibold text-primary-foreground shadow hover:bg-primary/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
        >
            <CalendarPlus class="size-6" aria-hidden="true" />
            Book an appointment
        </Link>

        <section class="mt-6" aria-labelledby="next-heading">
            <h2 id="next-heading" class="text-lg font-semibold">My next appointment</h2>
            <div v-if="next_appointment" class="mt-3 rounded-xl border-2 border-primary/40 bg-secondary/50 p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <p class="text-xl font-semibold">{{ next_appointment.date_label }}</p>
                    <StatusPill :tone="appointmentTone(next_appointment.status)">{{ next_appointment.status_label }}</StatusPill>
                </div>
                <p class="mt-1 text-2xl font-bold text-primary">{{ next_appointment.time_label }}</p>
                <dl class="mt-3 grid gap-1 text-base">
                    <div>
                        <dt class="sr-only">Doctor</dt>
                        <dd class="font-semibold">{{ next_appointment.doctor }}</dd>
                    </div>
                    <div>
                        <dt class="sr-only">Specialty</dt>
                        <dd>{{ next_appointment.specialty }}</dd>
                    </div>
                    <div>
                        <dt class="sr-only">Branch</dt>
                        <dd>{{ next_appointment.branch }}</dd>
                    </div>
                    <div class="text-muted-foreground">
                        <dt class="inline">Reference:</dt>
                        <dd class="ms-1 inline font-semibold text-foreground">{{ next_appointment.reference }}</dd>
                    </div>
                    <div v-if="next_appointment.token" class="text-muted-foreground">
                        <dt class="inline">Queue token:</dt>
                        <dd class="ms-1 inline font-semibold text-foreground">{{ next_appointment.token }}</dd>
                    </div>
                </dl>
                <Link
                    :href="`/patient/appointments/${next_appointment.id}`"
                    class="mt-4 inline-flex min-h-12 items-center gap-1 rounded-md px-1 text-base font-semibold text-primary underline"
                >
                    View details
                    <ChevronRight class="size-5" aria-hidden="true" />
                </Link>
            </div>
            <div v-else class="mt-3 rounded-xl border border-dashed border-border bg-muted/40 p-5 text-base text-muted-foreground">
                You have no upcoming appointments. Tap <span class="font-semibold text-foreground">Book an appointment</span> to choose a doctor and
                time.
            </div>
        </section>

        <nav class="mt-6 grid grid-cols-1 gap-3 sm:grid-cols-2" aria-label="My sections">
            <Link href="/patient/appointments" class="flex min-h-20 items-center gap-4 rounded-xl border border-border bg-card p-4 hover:bg-accent">
                <CalendarDays class="size-7 shrink-0 text-primary" aria-hidden="true" />
                <span class="flex-1">
                    <span class="block text-lg font-semibold">My appointments</span>
                    <span class="block text-sm text-muted-foreground">{{ counts.upcoming }} upcoming, plus past visits</span>
                </span>
                <ChevronRight class="size-5 text-muted-foreground" aria-hidden="true" />
            </Link>
            <Link href="/patient/records" class="flex min-h-20 items-center gap-4 rounded-xl border border-border bg-card p-4 hover:bg-accent">
                <FileText class="size-7 shrink-0 text-primary" aria-hidden="true" />
                <span class="flex-1">
                    <span class="block text-lg font-semibold">Reports & prescriptions</span>
                    <span class="block text-sm text-muted-foreground">{{ counts.documents }} ready to view</span>
                </span>
                <ChevronRight class="size-5 text-muted-foreground" aria-hidden="true" />
            </Link>
            <Link href="/patient/bills" class="flex min-h-20 items-center gap-4 rounded-xl border border-border bg-card p-4 hover:bg-accent">
                <Receipt class="size-7 shrink-0 text-primary" aria-hidden="true" />
                <span class="flex-1">
                    <span class="block text-lg font-semibold">Bills & receipts</span>
                    <span class="block text-sm text-muted-foreground">
                        {{ counts.outstanding_paise > 0 ? `${formatRupees(counts.outstanding_paise)} to pay` : 'Nothing to pay' }}
                    </span>
                </span>
                <ChevronRight class="size-5 text-muted-foreground" aria-hidden="true" />
            </Link>
            <Link href="/patient/profile" class="flex min-h-20 items-center gap-4 rounded-xl border border-border bg-card p-4 hover:bg-accent">
                <UserRound class="size-7 shrink-0 text-primary" aria-hidden="true" />
                <span class="flex-1">
                    <span class="block text-lg font-semibold">My profile</span>
                    <span class="block text-sm text-muted-foreground">Name, mobile and UHID</span>
                </span>
                <ChevronRight class="size-5 text-muted-foreground" aria-hidden="true" />
            </Link>
        </nav>
    </PatientLayout>
</template>
