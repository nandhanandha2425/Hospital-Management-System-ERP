<script setup lang="ts">
import QuickLink from '@/components/hms/QuickLink.vue';
import StatCard from '@/components/hms/StatCard.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';

defineProps<{
    stats: { date: string; waiting_for_vitals: number; in_consult: number; checked_in_today: number; samples_to_collect?: number };
}>();
</script>

<template>
    <DashboardPlaceholder title="Nurse" href="/dashboards/nurse" description="Vitals and outpatient queues">
        <ul class="mt-4 flex flex-wrap gap-3">
            <li><QuickLink primary href="/vitals/queue">Open vitals queue</QuickLink></li>
            <li><QuickLink href="/lab/worklist">Open lab worklist</QuickLink></li>
            <li><QuickLink href="/opd/desk">View OPD desk</QuickLink></li>
        </ul>

        <h2 class="mt-8 text-sm font-medium text-muted-foreground">Today, {{ stats.date }}</h2>
        <div class="mt-2 grid grid-cols-2 gap-3 md:grid-cols-3">
            <StatCard label="Patients waiting (vitals queue)" :value="stats.waiting_for_vitals" href="/vitals/queue" />
            <StatCard
                v-if="stats.samples_to_collect !== undefined"
                label="Lab samples to collect"
                :value="stats.samples_to_collect"
                :tone="stats.samples_to_collect > 0 ? 'warn' : 'default'"
                href="/lab/worklist"
            />
            <StatCard label="In consultation" :value="stats.in_consult" />
            <StatCard label="Checked in today" :value="stats.checked_in_today" />
        </div>
    </DashboardPlaceholder>
</template>
