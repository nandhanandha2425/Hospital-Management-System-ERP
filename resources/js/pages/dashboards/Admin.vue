<script setup lang="ts">
import TextLink from '@/components/TextLink.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';
</script>

<template>
    <DashboardPlaceholder title="Administration" href="/dashboards/admin" description="Staff accounts, audit and reports">
        <ul class="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
            <li><TextLink :href="route('admin.users.index')">Manage staff accounts</TextLink></li>
            <li><TextLink href="/admin/doctor-schedules">Manage doctor schedules</TextLink></li>
        </ul>
    </DashboardPlaceholder>
</template>
