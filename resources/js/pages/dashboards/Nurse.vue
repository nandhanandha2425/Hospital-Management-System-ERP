<script setup lang="ts">
import TextLink from '@/components/TextLink.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';
</script>

<template>
    <DashboardPlaceholder title="Nurse" href="/dashboards/nurse" description="Vitals and outpatient queues">
        <ul class="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
            <li><TextLink href="/vitals/queue">Open vitals queue</TextLink></li>
            <li><TextLink href="/opd/desk">View OPD desk</TextLink></li>
        </ul>
    </DashboardPlaceholder>
</template>
