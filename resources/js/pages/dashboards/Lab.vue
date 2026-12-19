<script setup lang="ts">
import QuickLink from '@/components/hms/QuickLink.vue';
import StatCard from '@/components/hms/StatCard.vue';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';

const labels = {
    awaiting_collection: 'Awaiting collection',
    awaiting_receipt: 'Awaiting receipt',
    awaiting_entry: 'Awaiting entry',
    awaiting_approval: 'Awaiting approval',
    urgent: 'Urgent open items',
};
defineProps<{ stats: Record<keyof typeof labels, number> }>();

// Each count opens the page where that step is done. Hiding a link is cosmetic: the server checks every page.
const permissions = computed<string[]>(() => (usePage().props.auth as { permissions?: string[] }).permissions ?? []);
function target(key: keyof typeof labels): string {
    if (key === 'awaiting_entry' && permissions.value.includes('lab.results.enter')) return '/lab-results/entry';
    if (key === 'awaiting_approval' && permissions.value.includes('lab.results.approve')) return '/lab-results/approvals';
    return '/lab/worklist';
}
</script>
<template>
    <DashboardPlaceholder title="Laboratory" href="/dashboards/lab" description="Open tests across your branches">
        <ul class="mt-4 flex flex-wrap gap-3">
            <li><QuickLink primary href="/lab/worklist">Open lab worklist</QuickLink></li>
            <li v-if="permissions.includes('lab.results.enter')"><QuickLink href="/lab-results/entry">Enter results</QuickLink></li>
            <li v-if="permissions.includes('lab.results.approve')"><QuickLink href="/lab-results/approvals">Approve results</QuickLink></li>
        </ul>
        <div class="mt-4 grid grid-cols-2 gap-3 md:grid-cols-5">
            <StatCard
                v-for="(label, key) in labels"
                :key="key"
                :label="label"
                :value="stats[key]"
                :tone="key === 'urgent' ? 'warn' : 'default'"
                :href="target(key)"
            />
        </div>
    </DashboardPlaceholder>
</template>
