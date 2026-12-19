<script setup lang="ts">
import QuickLink from '@/components/hms/QuickLink.vue';
import StatCard from '@/components/hms/StatCard.vue';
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
        online_today: number;
        signups_to_confirm: number;
    };
}>();
</script>

<template>
    <DashboardPlaceholder title="Reception" href="/dashboards/reception" description="Patient registration, appointments and check-in">
        <ul class="mt-4 flex flex-wrap gap-3">
            <li><QuickLink primary href="/patients/search">Find or register a patient</QuickLink></li>
            <li><QuickLink href="/appointments/create">Book an appointment</QuickLink></li>
            <li><QuickLink href="/opd/desk">Open OPD desk</QuickLink></li>
            <li>
                <QuickLink href="/reception/online-sign-ups">
                    Online sign-ups to confirm<span v-if="stats.signups_to_confirm" class="ml-1 rounded-full bg-amber-200 px-2 text-amber-950">{{
                        stats.signups_to_confirm
                    }}</span>
                </QuickLink>
            </li>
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
            <StatCard label="Booked online for today" :value="stats.online_today" href="/appointments" />
        </div>
    </DashboardPlaceholder>
</template>
