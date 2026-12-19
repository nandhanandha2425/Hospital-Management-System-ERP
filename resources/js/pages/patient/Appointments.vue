<script setup lang="ts">
import AppointmentCard from '@/components/patient/AppointmentCard.vue';
import EmptyState from '@/components/patient/EmptyState.vue';
import LinkNotices from '@/components/patient/LinkNotices.vue';
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalAppointment, PortalLink } from '@/types/patient';
import { Link } from '@inertiajs/vue3';
import { CalendarDays, CalendarPlus } from 'lucide-vue-next';

defineProps<{ upcoming: PortalAppointment[]; past: PortalAppointment[]; links: PortalLink[] }>();
</script>

<template>
    <PatientLayout title="My appointments">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-semibold">My appointments</h1>
            <Link
                href="/patient/book"
                class="inline-flex min-h-12 items-center gap-2 rounded-md bg-primary px-4 text-base font-semibold text-primary-foreground hover:bg-primary/90"
            >
                <CalendarPlus class="size-5" aria-hidden="true" />
                Book an appointment
            </Link>
        </div>

        <LinkNotices :links="links" class="mt-4" />

        <section class="mt-6" aria-labelledby="upcoming-heading">
            <h2 id="upcoming-heading" class="text-lg font-semibold">Upcoming</h2>
            <div v-if="upcoming.length" class="mt-3 grid gap-3">
                <AppointmentCard v-for="a in upcoming" :key="a.id" :appointment="a" />
            </div>
            <EmptyState v-else :icon="CalendarDays" title="No upcoming appointments" class="mt-3">
                When you book, your appointment shows here.
            </EmptyState>
        </section>

        <section class="mt-8" aria-labelledby="past-heading">
            <h2 id="past-heading" class="text-lg font-semibold">Past and cancelled</h2>
            <div v-if="past.length" class="mt-3 grid gap-3">
                <AppointmentCard v-for="a in past" :key="a.id" :appointment="a" />
            </div>
            <EmptyState v-else title="Nothing here yet" class="mt-3">Your earlier appointments will show here.</EmptyState>
        </section>

        <p class="mt-8 text-base text-muted-foreground">
            To cancel or change an appointment, please call Reception. Online cancellation is coming later.
        </p>
    </PatientLayout>
</template>
