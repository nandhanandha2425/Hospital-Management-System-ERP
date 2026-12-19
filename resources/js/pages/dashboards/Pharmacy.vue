<script setup lang="ts">
import StatCard from '@/components/hms/StatCard.vue';
import TextLink from '@/components/TextLink.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';

defineProps<{ stats: { low_stock: number; expiring_30: number; expired_with_stock: number; awaiting_dispense: number } }>();
</script>
<template>
    <DashboardPlaceholder title="Pharmacy" href="/dashboards/pharmacy" description="Stock and prescriptions across your branches">
        <div class="flex flex-wrap gap-4">
            <TextLink href="/pharmacy/queue">Dispense queue</TextLink>
            <TextLink href="/pharmacy/stock">Stock list</TextLink>
            <TextLink href="/pharmacy/stock/expiry">Expiry report</TextLink>
            <TextLink href="/pharmacy/stock/receive">Receive a batch</TextLink>
        </div>
        <div class="mt-4 grid grid-cols-2 gap-3 md:grid-cols-4">
            <StatCard label="Low stock medicines" :value="stats.low_stock" tone="warn" href="/pharmacy/stock?low=1" />
            <StatCard label="Batches expiring in 30 days" :value="stats.expiring_30" tone="warn" href="/pharmacy/stock/expiry" />
            <StatCard label="Expired batches with stock" :value="stats.expired_with_stock" tone="warn" href="/pharmacy/stock/expiry" />
            <StatCard label="Prescriptions waiting" :value="stats.awaiting_dispense" hint="Signed, nothing dispensed yet" href="/pharmacy/queue" />
        </div>
    </DashboardPlaceholder>
</template>
