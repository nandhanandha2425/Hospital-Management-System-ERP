<script setup lang="ts">
import StatCard from '@/components/hms/StatCard.vue';
import TextLink from '@/components/TextLink.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';

defineProps<{
    stats: {
        date: string;
        appointments: { booked: number; checked_in: number; no_show: number; cancelled: number };
        walk_ins: number;
        waiting: number;
        in_consult: number;
        completed: number;
        registered_today: number;
    };
}>();
</script>

<template>
    <DashboardPlaceholder title="Reception" href="/dashboards/reception" description="Patient registration, appointments and check-in">
        <ul class="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
            <li><TextLink href="/patients/search">Find or register a patient</TextLink></li>
            <li><TextLink href="/appointments/create">Book an appointment</TextLink></li>
            <li><TextLink href="/opd/desk">Open OPD desk</TextLink></li>
        </ul>

        <h2 class="mt-8 text-sm font-medium text-muted-foreground">Today, {{ stats.date }}</h2>
        <div class="mt-2 grid grid-cols-2 gap-3 md:grid-cols-4">
            <StatCard label="Booked, not arrived" :value="stats.appointments.booked" href="/opd/desk" />
            <StatCard label="Waiting to be seen" :value="stats.waiting" href="/opd/desk" />
            <StatCard label="In consultation" :value="stats.in_consult" />
            <StatCard label="Consultations done" :value="stats.completed" />
            <StatCard label="Checked in (booked)" :value="stats.appointments.checked_in" />
            <StatCard label="Walk-ins" :value="stats.walk_ins" />
            <StatCard label="No-shows" :value="stats.appointments.no_show" tone="warn" />
            <StatCard label="New patients registered" :value="stats.registered_today" href="/patients/search" />
        </div>
    </DashboardPlaceholder>
</template>
