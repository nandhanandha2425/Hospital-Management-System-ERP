<script setup lang="ts">
import TextLink from '@/components/TextLink.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';
</script>

<template>
    <DashboardPlaceholder title="Reception" href="/dashboards/reception" description="Patient registration, appointments and check-in">
        <ul class="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
            <li><TextLink href="/patients/search">Find or register a patient</TextLink></li>
            <li><TextLink href="/appointments/create">Book an appointment</TextLink></li>
            <li><TextLink href="/opd/desk">Open OPD desk</TextLink></li>
        </ul>
    </DashboardPlaceholder>
</template>
