<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import { appointmentTone } from '@/components/patient/appointmentTone';
import Notice from '@/components/patient/Notice.vue';
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalAppointment } from '@/types/patient';
import { Link } from '@inertiajs/vue3';
import { CalendarPlus, House } from 'lucide-vue-next';

defineProps<{ appointment: PortalAppointment; just_booked: boolean; help_phone: string }>();
</script>

<template>
    <PatientLayout :title="`Appointment ${appointment.reference}`">
        <Notice v-if="just_booked" tone="success" role="alert" class="mb-5">
            <p class="text-lg font-semibold">You are booked</p>
            <p class="mt-1">Your appointment is confirmed. It is also on Reception's list for the day.</p>
        </Notice>

        <h1 class="text-2xl font-semibold">Appointment details</h1>

        <div class="mt-4 rounded-xl border-2 border-primary/40 bg-card p-4">
            <dl class="grid gap-3 text-base sm:grid-cols-[10rem_1fr]">
                <dt class="text-muted-foreground">Reference</dt>
                <dd class="text-lg font-bold">{{ appointment.reference }}</dd>
                <dt class="text-muted-foreground">Doctor</dt>
                <dd class="font-semibold">{{ appointment.doctor }}</dd>
                <dt class="text-muted-foreground">Specialty</dt>
                <dd>{{ appointment.specialty }}</dd>
                <dt class="text-muted-foreground">Branch</dt>
                <dd>{{ appointment.branch }}</dd>
                <dt class="text-muted-foreground">Date</dt>
                <dd class="font-semibold">{{ appointment.date_label }}</dd>
                <dt class="text-muted-foreground">Time</dt>
                <dd class="text-lg font-bold text-primary">{{ appointment.time_label }}</dd>
                <dt class="text-muted-foreground">Status</dt>
                <dd>
                    <StatusPill :tone="appointmentTone(appointment.status)" class="text-sm">{{ appointment.status_label }}</StatusPill>
                </dd>
                <dt class="text-muted-foreground">Visit</dt>
                <dd>{{ appointment.visit_type }}</dd>
                <template v-if="appointment.token">
                    <dt class="text-muted-foreground">Queue token</dt>
                    <dd class="text-lg font-bold">{{ appointment.token }}</dd>
                </template>
            </dl>
        </div>

        <section v-if="appointment.status === 'booked'" class="mt-6 rounded-xl bg-secondary/60 p-4 text-base" aria-labelledby="next-steps">
            <h2 id="next-steps" class="text-lg font-semibold">What happens next</h2>
            <ol class="mt-2 list-decimal space-y-1 pl-5">
                <li>Please arrive 15 minutes before your time.</li>
                <li>
                    At Reception, tell them your reference <span class="font-semibold">{{ appointment.reference }}</span> or your UHID.
                </li>
                <li>Reception gives you your queue token when you arrive.</li>
            </ol>
            <p class="mt-3">
                Need to cancel or change it? Call <a :href="`tel:${help_phone}`" class="font-semibold underline">{{ help_phone }}</a
                >.
            </p>
        </section>

        <div class="mt-6 grid gap-3 sm:grid-cols-2">
            <Link
                href="/patient"
                class="inline-flex min-h-12 items-center justify-center gap-2 rounded-md bg-primary px-4 text-base font-semibold text-primary-foreground hover:bg-primary/90"
            >
                <House class="size-5" aria-hidden="true" />
                Go to my dashboard
            </Link>
            <Link
                href="/patient/book"
                class="inline-flex min-h-12 items-center justify-center gap-2 rounded-md border border-input px-4 text-base font-semibold hover:bg-accent"
            >
                <CalendarPlus class="size-5" aria-hidden="true" />
                Book another appointment
            </Link>
        </div>
    </PatientLayout>
</template>
