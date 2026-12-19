<script setup lang="ts">
import StatCard from '@/components/hms/StatCard.vue';
import TextLink from '@/components/TextLink.vue';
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
        <ul class="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
            <li><TextLink href="/lab/worklist">Open lab worklist</TextLink></li>
            <li v-if="permissions.includes('lab.results.enter')"><TextLink href="/lab-results/entry">Enter results</TextLink></li>
            <li v-if="permissions.includes('lab.results.approve')"><TextLink href="/lab-results/approvals">Approve results</TextLink></li>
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
