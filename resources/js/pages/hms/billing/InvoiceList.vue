<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import { formatDate } from '@/components/hms/format';
import { formatRupees, invoiceStatusLabel, invoiceStatusTone } from '@/components/hms/money';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

type Row = {
    id: number;
    invoice_no: string | null;
    status: string;
    date: string | null;
    uhid: string | null;
    patient: string | null;
    total_paise: number;
    balance_paise: number | null;
};
type Page = { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };

const props = defineProps<{ invoices: Page; filters: { q: string; status: string }; can: { create: boolean } }>();

const q = ref(props.filters.q);
const status = ref(props.filters.status);

function search() {
    router.get('/billing/invoices', { q: q.value.trim() || undefined, status: status.value || undefined }, { preserveState: true, replace: true });
}
</script>

<template>
    <HmsPage
        title="Invoices"
        description="Search by invoice number or UHID."
        :breadcrumbs="[
            { title: 'Billing', href: '/dashboards/billing' },
            { title: 'Invoices', href: '/billing/invoices' },
        ]"
    >
        <template #actions>
            <Button v-if="can.create" as-child><Link href="/billing/invoices/new">New invoice</Link></Button>
        </template>

        <form class="flex flex-wrap items-end gap-3" role="search" @submit.prevent="search">
            <div class="grid gap-1">
                <label for="invoice-search" class="text-sm font-medium">Invoice number or UHID</label>
                <Input id="invoice-search" v-model="q" type="search" class="w-72" maxlength="40" placeholder="INV/2026/000012 or BR1-000123" />
            </div>
            <div class="grid gap-1">
                <label for="invoice-status" class="text-sm font-medium">Status</label>
                <select id="invoice-status" v-model="status" class="h-9 rounded-md border bg-background px-3 text-sm" @change="search">
                    <option value="">All</option>
                    <option v-for="(label, key) in invoiceStatusLabel" :key="key" :value="key">{{ label }}</option>
                </select>
            </div>
            <Button type="submit" variant="outline">Search</Button>
        </form>

        <div class="overflow-x-auto rounded-lg border bg-card">
            <table class="w-full text-sm">
                <caption class="sr-only">
                    Invoices, newest first
                </caption>
                <thead class="bg-muted text-left">
                    <tr>
                        <th scope="col" class="px-2 py-2 lg:px-3">Invoice</th>
                        <th scope="col" class="hidden px-2 py-2 lg:table-cell lg:px-3">Date</th>
                        <th scope="col" class="px-2 py-2 lg:px-3">Patient</th>
                        <th scope="col" class="px-2 py-2 lg:px-3">Status</th>
                        <th scope="col" class="px-2 py-2 text-right lg:px-3">Total</th>
                        <th scope="col" class="px-2 py-2 text-right lg:px-3">Balance</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!invoices.data.length">
                        <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No invoices match.</td>
                    </tr>
                    <tr v-for="row in invoices.data" :key="row.id" class="border-t">
                        <th scope="row" class="px-2 py-2 text-left font-medium lg:px-3">
                            <Link
                                :href="row.status === 'draft' ? `/billing/invoices/${row.id}/edit` : `/billing/invoices/${row.id}`"
                                class="inline-block whitespace-nowrap py-2 underline underline-offset-4"
                            >
                                {{ row.invoice_no ?? `Draft #${row.id}` }}
                            </Link>
                            <span class="block text-xs font-normal text-muted-foreground lg:hidden">{{ formatDate(row.date) }}</span>
                        </th>
                        <td class="hidden whitespace-nowrap px-2 py-2 lg:table-cell lg:px-3">{{ formatDate(row.date) }}</td>
                        <td class="px-2 py-2 lg:px-3">
                            {{ row.patient }} <span class="block font-mono text-xs text-muted-foreground">{{ row.uhid }}</span>
                        </td>
                        <td class="px-2 py-2 lg:px-3">
                            <StatusPill :tone="invoiceStatusTone[row.status]">{{ invoiceStatusLabel[row.status] ?? row.status }}</StatusPill>
                        </td>
                        <td class="whitespace-nowrap px-2 py-2 text-right tabular-nums lg:px-3">{{ formatRupees(row.total_paise) }}</td>
                        <td class="whitespace-nowrap px-2 py-2 text-right tabular-nums lg:px-3">
                            <template v-if="row.balance_paise === null">—</template>
                            <template v-else-if="row.balance_paise <= 0">Paid</template>
                            <template v-else>{{ formatRupees(row.balance_paise) }}</template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <nav v-if="invoices.links.length > 3" class="flex flex-wrap gap-1" aria-label="Pages">
            <template v-for="(link, i) in invoices.links" :key="i">
                <Link
                    v-if="link.url"
                    :href="link.url"
                    class="rounded border px-3 py-1 text-sm"
                    :class="link.active ? 'bg-primary text-primary-foreground' : ''"
                    :aria-current="link.active ? 'page' : undefined"
                    preserve-state
                    ><span v-html="link.label"
                /></Link>
            </template>
        </nav>
    </HmsPage>
</template>
