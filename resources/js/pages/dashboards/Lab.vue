<script setup lang="ts">
import StatCard from '@/components/hms/StatCard.vue';
import TextLink from '@/components/TextLink.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';
const labels = {
    awaiting_collection: 'Awaiting collection',
    awaiting_receipt: 'Awaiting receipt',
    awaiting_entry: 'Awaiting entry',
    awaiting_approval: 'Awaiting approval',
    urgent: 'Urgent open items',
};
defineProps<{ stats: Record<keyof typeof labels, number> }>();
</script>
<template>
    <DashboardPlaceholder title="Laboratory" href="/dashboards/lab" description="Open tests across your branches">
        <TextLink href="/lab/worklist">Open lab worklist</TextLink>
        <div class="mt-4 grid grid-cols-2 gap-3 md:grid-cols-5">
            <StatCard v-for="(label, key) in labels" :key="key" :label="label" :value="stats[key]" :tone="key === 'urgent' ? 'warn' : 'default'" />
        </div>
    </DashboardPlaceholder>
</template>
