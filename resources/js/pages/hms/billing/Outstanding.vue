<script setup lang="ts">
import { formatDate } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import { formatRupees } from '@/components/hms/refundMoney';
import StatusPill from '@/components/hms/StatusPill.vue';
import { touchButton, touchInput } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

/**
 * Outstanding balances: issued invoices with balance > 0, per patient, aged from the issue date.
 * Patient details are UHID and name only (no phone, no address). Figures come from the server (paise).
 */
type Bucket = '0_30' | '31_60' | '61_plus';
type Buckets = Record<Bucket, number>;
type InvoiceRow = {
    id: string;
    invoice_no: string | null;
    show_url: string | null;
    issued_at: string | null;
    age_days: number;
    bucket: Bucket;
    total_paise: number;
    paid_paise: number;
    refunded_paise: number;
    net_paid_paise: number;
    balance_paise: number;
};
type PatientRow = {
    patient: { id: string; uhid: string | null; name: string | null };
    balance_paise: number;
    oldest_age_days: number;
    buckets: Buckets;
    invoices: InvoiceRow[];
};

const props = defineProps<{
    as_of: string;
    search: string | null;
    totals: { patients: number; invoices: number; balance_paise: number; buckets: Buckets };
    truncated: boolean;
    patients: PatientRow[];
    breadcrumbs?: Array<{ title: string; href: string }>;
}>();

const uhid = ref(props.search ?? '');
const busy = ref(false);

const bucketLabel: Record<Bucket, string> = { '0_30': '0 to 30 days', '31_60': '31 to 60 days', '61_plus': '61 days or more' };
const bucketTone = { '0_30': 'neutral', '31_60': 'warning', '61_plus': 'danger' } as const;
const bucketKeys: Bucket[] = ['0_30', '31_60', '61_plus'];

function submit() {
    const value = uhid.value.trim();
    router.get(route('billing.outstanding'), value ? { uhid: value } : {}, {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
    });
}

function clear() {
    uhid.value = '';
    submit();
}
</script>

<template>
    <HmsPage
        title="Outstanding balances"
        :description="`Issued invoices that are not fully paid, as of ${formatDate(props.as_of)}. Approved refunds add back to the balance; pending ones do not.`"
        :breadcrumbs="props.breadcrumbs"
    >
        <form class="flex flex-wrap items-end gap-2" role="search" aria-label="Search outstanding balances by UHID" @submit.prevent="submit">
            <div class="w-full max-w-xs">
                <FormField id="outstanding-uhid" label="Patient UHID" hint="Part of a UHID is enough, e.g. BR1-0001.">
                    <template #default="{ id, aria }">
                        <Input :id="id" v-model="uhid" v-bind="aria" :class="touchInput" autocomplete="off" spellcheck="false" maxlength="30" />
                    </template>
                </FormField>
            </div>
            <Button type="submit" :class="touchButton" :disabled="busy">Search</Button>
            <Button v-if="props.search" type="button" variant="outline" :class="touchButton" :disabled="busy" @click="clear">Show all</Button>
        </form>

        <section aria-labelledby="outstanding-summary" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <h2 id="outstanding-summary" class="sr-only">Summary</h2>
            <div class="rounded-lg border bg-card p-4">
                <p class="text-sm text-muted-foreground">Total outstanding</p>
                <p class="text-2xl font-semibold tabular-nums">{{ formatRupees(props.totals.balance_paise) }}</p>
                <p class="text-xs text-muted-foreground">{{ props.totals.invoices }} invoices · {{ props.totals.patients }} patients</p>
            </div>
            <div v-for="key in bucketKeys" :key="key" class="rounded-lg border bg-card p-4">
                <p class="text-sm text-muted-foreground">Age {{ bucketLabel[key] }}</p>
                <p class="text-2xl font-semibold tabular-nums">{{ formatRupees(props.totals.buckets[key]) }}</p>
            </div>
        </section>

        <p v-if="props.truncated" role="note" class="text-sm text-muted-foreground">
            Showing the oldest patients only. Search by UHID to find a specific patient.
        </p>
        <p v-if="!props.patients.length" class="rounded-md border p-6 text-center text-muted-foreground">
            {{ props.search ? `No outstanding balance for UHIDs matching “${props.search}”.` : 'No outstanding balances.' }}
        </p>

        <section
            v-for="row in props.patients"
            :key="row.patient.id"
            class="rounded-lg border bg-card p-4"
            :aria-labelledby="`patient-${row.patient.id}`"
        >
            <header class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 :id="`patient-${row.patient.id}`" class="font-semibold">
                    <span class="font-mono">{{ row.patient.uhid }}</span> · {{ row.patient.name }}
                </h2>
                <p class="text-sm">
                    Balance <span class="font-semibold tabular-nums">{{ formatRupees(row.balance_paise) }}</span>
                    <span class="text-muted-foreground"> · oldest {{ row.oldest_age_days }} days</span>
                </p>
            </header>
            <div class="mt-2 overflow-x-auto">
                <table class="w-full text-sm">
                    <caption class="sr-only">
                        Outstanding invoices for
                        {{
                            row.patient.uhid
                        }}
                    </caption>
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2">Invoice</th>
                            <th scope="col" class="px-3 py-2">Issued</th>
                            <th scope="col" class="px-3 py-2">Age</th>
                            <th scope="col" class="px-3 py-2 text-right">Total</th>
                            <th scope="col" class="px-3 py-2 text-right">Paid</th>
                            <th scope="col" class="px-3 py-2 text-right">Refunded</th>
                            <th scope="col" class="px-3 py-2 text-right">Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="inv in row.invoices" :key="inv.id" class="border-t">
                            <th scope="row" class="px-3 py-2 text-left font-medium">
                                <Link v-if="inv.show_url" :href="inv.show_url" class="underline underline-offset-4">{{ inv.invoice_no }}</Link>
                                <span v-else>{{ inv.invoice_no }}</span>
                            </th>
                            <td class="px-3 py-2">{{ formatDate(inv.issued_at) }}</td>
                            <td class="px-3 py-2">
                                <StatusPill :tone="bucketTone[inv.bucket]" :icon="false"
                                    >{{ inv.age_days }} days ({{ bucketLabel[inv.bucket] }})</StatusPill
                                >
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ formatRupees(inv.total_paise) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ formatRupees(inv.paid_paise) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ formatRupees(inv.refunded_paise) }}</td>
                            <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ formatRupees(inv.balance_paise) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </HmsPage>
</template>
