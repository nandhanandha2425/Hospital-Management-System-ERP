<script setup lang="ts">
import { formatRupees, paymentMethodLabel } from '@/components/hms/money';
import QuickLink from '@/components/hms/QuickLink.vue';
import StatCard from '@/components/hms/StatCard.vue';
import DashboardPlaceholder from './DashboardPlaceholder.vue';

defineProps<{
    stats: {
        date: string;
        collections: Record<'cash' | 'card' | 'upi' | 'other', { count: number; total_paise: number }>;
        collected_today_paise: number;
        awaiting_payment: number;
        drafts: number;
        fees_pending: number;
    };
}>();
</script>
<template>
    <DashboardPlaceholder
        title="Billing"
        href="/dashboards/billing"
        description="Today's collections and invoices waiting for action in your branches"
    >
        <div class="flex flex-wrap gap-3">
            <QuickLink primary href="/billing/invoices/new">New invoice</QuickLink>
            <QuickLink href="/billing/invoices">Invoices</QuickLink>
            <QuickLink href="/billing/outstanding">Outstanding balances</QuickLink>
            <QuickLink href="/billing/refunds">Refunds</QuickLink>
        </div>
        <div class="mt-4 grid grid-cols-2 gap-3 md:grid-cols-4">
            <StatCard label="Invoices awaiting payment" :value="stats.awaiting_payment" tone="warn" href="/billing/invoices?status=issued" />
            <StatCard label="Draft invoices" :value="stats.drafts" href="/billing/invoices?status=draft" />
            <StatCard
                label="Consultation fees pending"
                :value="stats.fees_pending"
                tone="warn"
                href="/billing/invoices/new"
                hint="Signed consultations, fee not paid or waived"
            />
            <StatCard label="Collected today" :value="formatRupees(stats.collected_today_paise)" />
        </div>
        <section aria-labelledby="collections-heading" class="mt-6">
            <h2 id="collections-heading" class="font-semibold">Today's collections by method</h2>
            <table class="mt-2 w-full max-w-md text-sm">
                <caption class="sr-only">
                    Payments received today, by method
                </caption>
                <thead class="text-left">
                    <tr>
                        <th scope="col" class="py-1">Method</th>
                        <th scope="col" class="py-1 text-right">Payments</th>
                        <th scope="col" class="py-1 text-right">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, method) in stats.collections" :key="method" class="border-t">
                        <th scope="row" class="py-1 text-left font-normal">{{ paymentMethodLabel[method] ?? method }}</th>
                        <td class="py-1 text-right tabular-nums">{{ row.count }}</td>
                        <td class="py-1 text-right tabular-nums">{{ formatRupees(row.total_paise) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </DashboardPlaceholder>
</template>
