<script setup lang="ts">
import QuickLink from '@/components/hms/QuickLink.vue';
import StatCard from '@/components/hms/StatCard.vue';
import TextLink from '@/components/TextLink.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';

defineProps<{
    stats: {
        date: string;
        waiting: number;
        in_consult: number;
        completed: number;
        next: { token: string; patient: string | null; waiting_minutes: number } | null;
        /** Lab results workstream: approved results on your orders you have not opened yet. */
        results_ready?: number;
        /** Approved results of your patients not yet released to their online account. */
        results_to_release?: number;
    };
}>();
</script>

<template>
    <DashboardPlaceholder title="Doctor" href="/dashboards/doctor" description="Your OPD queue and consultations">
        <ul class="mt-4 flex flex-wrap gap-3">
            <li><QuickLink primary href="/opd/queue">Open my queue</QuickLink></li>
            <li><QuickLink href="/lab-results/mine">Lab results</QuickLink></li>
            <li><QuickLink href="/appointments">View appointments</QuickLink></li>
        </ul>

        <h2 class="mt-8 text-sm font-medium text-muted-foreground">Today, {{ stats.date }}</h2>
        <div class="mt-2 grid grid-cols-2 gap-3 md:grid-cols-3">
            <StatCard label="Waiting" :value="stats.waiting" href="/opd/queue" />
            <StatCard label="In consultation" :value="stats.in_consult" href="/opd/queue" />
            <StatCard label="Completed" :value="stats.completed" />
            <StatCard v-if="stats.results_ready !== undefined" label="Results ready" :value="stats.results_ready" href="/lab-results/mine" />
            <StatCard
                v-if="stats.results_to_release !== undefined"
                label="To release to patients"
                :value="stats.results_to_release"
                href="/lab-results/mine"
            />
        </div>

        <section class="mt-6 max-w-xl rounded-lg border p-4" aria-labelledby="next-heading">
            <h2 id="next-heading" class="text-sm font-medium text-muted-foreground">Next in your queue</h2>
            <p v-if="stats.next" class="mt-1 text-lg font-semibold">
                {{ stats.next.token }} · {{ stats.next.patient }}
                <span class="text-sm font-normal text-muted-foreground">waiting {{ stats.next.waiting_minutes }} min</span>
            </p>
            <p v-if="stats.next" class="mt-2 text-sm"><TextLink href="/opd/queue">Go to my queue and see this patient</TextLink></p>
            <p v-else class="mt-1 text-sm text-muted-foreground">No one is waiting.</p>
        </section>
    </DashboardPlaceholder>
</template>
