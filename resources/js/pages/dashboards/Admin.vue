<script setup lang="ts">
import TextLink from '@/components/TextLink.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';
</script>

<template>
    <DashboardPlaceholder title="Administration" href="/dashboards/admin" description="Staff accounts, audit and reports">
        <p class="mt-4 text-sm">
            <TextLink :href="route('admin.users.index')">Manage staff accounts</TextLink>
        </p>
    </DashboardPlaceholder>
</template>
