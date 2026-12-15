<script setup lang="ts">
import TextLink from '@/components/TextLink.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';
</script>

<template>
    <DashboardPlaceholder title="Doctor" href="/dashboards/doctor" description="Your OPD queue and consultations">
        <ul class="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
            <li><TextLink href="/opd/queue">Open my queue</TextLink></li>
            <li><TextLink href="/appointments">View appointments</TextLink></li>
        </ul>
    </DashboardPlaceholder>
</template>
