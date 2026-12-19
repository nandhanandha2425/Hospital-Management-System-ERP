<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import { formatRupees } from '@/components/hms/money';
import EmptyState from '@/components/patient/EmptyState.vue';
import LinkNotices from '@/components/patient/LinkNotices.vue';
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalLink } from '@/types/patient';
import { ExternalLink, Receipt } from 'lucide-vue-next';

defineProps<{
    invoices: Array<{
        id: string;
        invoice_no: string;
        date: string | null;
        status: 'issued' | 'cancelled';
        total_paise: number;
        paid_paise: number;
        balance_paise: number;
        receipts: Array<{ id: string; receipt_no: string; date: string | null; amount_paise: number }>;
    }>;
    outstanding_paise: number;
    links: PortalLink[];
}>();
</script>

<template>
    <PatientLayout title="Bills and receipts">
        <h1 class="text-2xl font-semibold">Bills & receipts</h1>

        <LinkNotices :links="links" class="mt-4" />

        <div
            class="mt-4 rounded-xl border-2 p-4"
            :class="outstanding_paise > 0 ? 'border-amber-300 bg-amber-50' : 'border-primary/40 bg-secondary/50'"
        >
            <p class="text-base">Balance to pay</p>
            <p class="text-3xl font-bold">{{ formatRupees(outstanding_paise) }}</p>
            <p class="mt-1 text-sm text-muted-foreground">Please pay at the billing counter. Online payment is coming later.</p>
        </div>

        <ul v-if="invoices.length" class="mt-6 grid gap-4">
            <li v-for="inv in invoices" :key="inv.id" class="rounded-xl border border-border bg-card p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <p class="text-base font-semibold">Invoice {{ inv.invoice_no }}</p>
                        <p class="text-sm text-muted-foreground">{{ inv.date }}</p>
                    </div>
                    <StatusPill v-if="inv.status === 'cancelled'" tone="neutral">Cancelled</StatusPill>
                    <StatusPill v-else-if="inv.balance_paise > 0" tone="warning">Balance due</StatusPill>
                    <StatusPill v-else tone="success">Paid</StatusPill>
                </div>
                <dl class="mt-3 grid grid-cols-3 gap-2 text-base">
                    <div>
                        <dt class="text-sm text-muted-foreground">Total</dt>
                        <dd class="font-semibold">{{ formatRupees(inv.total_paise) }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">Paid</dt>
                        <dd class="font-semibold">{{ formatRupees(inv.paid_paise) }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">Balance</dt>
                        <dd class="font-semibold">{{ formatRupees(inv.balance_paise) }}</dd>
                    </div>
                </dl>
                <div class="mt-3 flex flex-wrap gap-2">
                    <a
                        :href="`/patient/bills/invoices/${inv.id}`"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex min-h-12 items-center gap-2 rounded-md border border-input px-4 text-base font-semibold text-primary hover:bg-accent"
                    >
                        <ExternalLink class="size-4" aria-hidden="true" />
                        View invoice
                    </a>
                    <a
                        v-for="r in inv.receipts"
                        :key="r.id"
                        :href="`/patient/bills/receipts/${r.id}`"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex min-h-12 items-center gap-2 rounded-md border border-input px-4 text-base hover:bg-accent"
                    >
                        <Receipt class="size-4" aria-hidden="true" />
                        Receipt {{ r.receipt_no }} · {{ formatRupees(r.amount_paise) }}
                    </a>
                </div>
            </li>
        </ul>
        <EmptyState v-else :icon="Receipt" title="No bills yet" class="mt-6">Your invoices and receipts will show here after a visit.</EmptyState>
    </PatientLayout>
</template>
