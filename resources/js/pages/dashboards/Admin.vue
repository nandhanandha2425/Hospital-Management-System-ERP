<script setup lang="ts">
import QuickLink from '@/components/hms/QuickLink.vue';
import StatCard from '@/components/hms/StatCard.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';

defineProps<{
    stats: {
        date: string;
        active_staff: number;
        deactivated_staff: number;
        awaiting_first_login: number;
        two_factor_pending: number;
        audit_events_today: number;
        refunds_awaiting_approval: number;
    };
}>();
</script>

<template>
    <DashboardPlaceholder title="Administration" href="/dashboards/admin" description="Staff accounts, audit and reports">
        <ul class="mt-4 flex flex-wrap gap-3">
            <li><QuickLink primary :href="route('admin.users.index')">Manage staff accounts</QuickLink></li>
            <li><QuickLink href="/admin/doctor-schedules">Manage doctor schedules</QuickLink></li>
            <li><QuickLink :href="route('lab.results.coverage.index')">Lab release coverage</QuickLink></li>
        </ul>

        <h2 class="mt-8 text-sm font-medium text-muted-foreground">Accounts and security</h2>
        <div class="mt-2 grid grid-cols-2 gap-3 md:grid-cols-3">
            <StatCard label="Active staff accounts" :value="stats.active_staff" :href="route('admin.users.index')" />
            <StatCard label="Deactivated accounts" :value="stats.deactivated_staff" />
            <StatCard
                label="Waiting for first login"
                :value="stats.awaiting_first_login"
                tone="warn"
                hint="Still on a temporary password"
                :href="route('admin.users.index')"
            />
            <StatCard
                label="Two-factor not set up"
                :value="stats.two_factor_pending"
                tone="warn"
                hint="Doctor, billing and admin accounts"
                :href="route('admin.users.index')"
            />
            <StatCard label="Audit events today" :value="stats.audit_events_today" :hint="`Date ${stats.date}`" />
        </div>

        <h2 class="mt-8 text-sm font-medium text-muted-foreground">Billing</h2>
        <div class="mt-2 grid grid-cols-2 gap-3 md:grid-cols-3">
            <StatCard
                label="Refunds awaiting approval"
                :value="stats.refunds_awaiting_approval"
                tone="warn"
                hint="Requested by billing staff; you cannot approve your own"
                :href="route('billing.refunds.index')"
            />
        </div>
    </DashboardPlaceholder>
</template>
