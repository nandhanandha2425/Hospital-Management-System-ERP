<script setup lang="ts">
import ErrorSummary from '@/components/hms/billing/ErrorSummary.vue';
import InvoiceHeader from '@/components/hms/billing/InvoiceHeader.vue';
import LinesTable, { type Line, type Totals } from '@/components/hms/billing/LinesTable.vue';
import { formatDate, formatTime } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import { formatRupees, invoiceStatusLabel, invoiceStatusTone, paiseToRupeeInput, paymentMethodLabel, rupeesToPaise } from '@/components/hms/money';
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import RefundPanel from '@/components/hms/RefundPanel.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Payment = {
    id: number;
    receipt_no: string;
    amount_paise: number;
    method: string;
    reference: string | null;
    received_at: string | null;
    received_by: string | null;
};

const props = defineProps<{
    invoice: Totals & {
        id: number;
        invoice_no: string | null;
        status: string;
        issued_at: string | null;
        issued_by: string | null;
        cancelled_at: string | null;
        cancel_reason: string | null;
        discount_reason: string | null;
    };
    patient: { uhid: string | null; name: string | null; sex: 'female' | 'male' | 'other' | null; age: number | null };
    encounter: { token: string; date: string | null; doctor: string | null } | null;
    items: Line[];
    payments: Payment[];
    can: { edit: boolean; cancel: boolean; pay: boolean };
    notice?: string | null;
}>();

const base = computed(() => `/billing/invoices/${props.invoice.id}`);
const title = computed(() => (props.invoice.invoice_no ? `Invoice ${props.invoice.invoice_no}` : `Draft invoice #${props.invoice.id}`));

/* Payment. */
const methods = ['cash', 'card', 'upi', 'other'] as const;
const newKey = () => crypto.randomUUID();
// One key per payment form: a repeated click or a retried request can never record the payment twice.
const pay = useForm({
    amount: paiseToRupeeInput(Math.max(0, props.invoice.balance_paise)),
    method: 'cash',
    reference: '',
    idempotency_key: newKey(),
});
const payPaise = computed(() => rupeesToPaise(pay.amount));
const needsReference = computed(() => pay.method === 'card' || pay.method === 'upi');
const amountError = computed(() => {
    if (payPaise.value === null) return 'Enter rupees, for example 500 or 499.50.';
    if (payPaise.value <= 0) return 'The amount must be more than zero.';
    if (payPaise.value > props.invoice.balance_paise)
        return `The amount is more than the balance due (${formatRupees(props.invoice.balance_paise)}).`;
    return null;
});
const referenceMissing = computed(() => needsReference.value && !pay.reference.trim());
function recordPayment() {
    if (amountError.value || referenceMissing.value) return;
    pay.post(`${base.value}/payments`, {
        preserveScroll: true,
        onSuccess: () => {
            pay.reset('reference');
            pay.idempotency_key = newKey();
            // Suggest what is still owed, not the amount just paid.
            pay.amount = paiseToRupeeInput(Math.max(0, props.invoice.balance_paise));
        },
    });
}

const cancelOpen = ref(false);
function cancel(reason: string) {
    router.post(`${base.value}/cancel`, { reason }, { preserveScroll: true });
}
</script>

<template>
    <HmsPage
        :title="title"
        :notice="notice"
        :breadcrumbs="[
            { title: 'Billing', href: '/dashboards/billing' },
            { title: 'Invoices', href: '/billing/invoices' },
            { title: 'Invoice', href: base },
        ]"
    >
        <template #actions>
            <StatusPill :tone="invoiceStatusTone[invoice.status]">{{ invoiceStatusLabel[invoice.status] ?? invoice.status }}</StatusPill>
            <Button as-child variant="outline"><a :href="`${base}/print`" target="_blank" rel="noopener">Print invoice</a></Button>
            <Button v-if="can.edit" as-child variant="outline"><Link :href="`${base}/edit`">Edit draft</Link></Button>
            <Button v-if="can.cancel" variant="outline" @click="cancelOpen = true">Cancel invoice</Button>
        </template>

        <ErrorSummary />
        <InvoiceHeader :patient="patient" :encounter="encounter" />

        <p v-if="invoice.issued_at" class="text-sm text-muted-foreground">
            Issued {{ formatDate(invoice.issued_at) }} {{ formatTime(invoice.issued_at) }} by {{ invoice.issued_by }}
        </p>
        <p
            v-if="invoice.status === 'cancelled'"
            class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100"
        >
            Cancelled {{ formatDate(invoice.cancelled_at) }}: {{ invoice.cancel_reason }}
        </p>

        <section aria-labelledby="lines-heading" class="grid gap-2">
            <h2 id="lines-heading" class="font-semibold">Lines</h2>
            <LinesTable :items="items" :totals="invoice" :discount-reason="invoice.discount_reason" :show-paid="invoice.status !== 'draft'" />
        </section>

        <section aria-labelledby="payments-heading" class="grid gap-2">
            <h2 id="payments-heading" class="font-semibold">Payments</h2>
            <p v-if="!payments.length" class="text-sm text-muted-foreground">No payments yet.</p>
            <div v-else class="overflow-x-auto rounded-lg border bg-card">
                <table class="w-full text-sm">
                    <caption class="sr-only">
                        Payments against this invoice
                    </caption>
                    <thead class="bg-muted text-left">
                        <tr>
                            <th scope="col" class="px-3 py-2">Receipt</th>
                            <th scope="col" class="px-3 py-2">Received</th>
                            <th scope="col" class="px-3 py-2">Method</th>
                            <th scope="col" class="px-3 py-2 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="p in payments" :key="p.id" class="border-t">
                            <th scope="row" class="px-3 py-2 text-left font-medium">
                                <a :href="`/billing/receipts/${p.id}`" target="_blank" rel="noopener" class="underline underline-offset-4">{{
                                    p.receipt_no
                                }}</a>
                            </th>
                            <td class="px-3 py-2">{{ formatDate(p.received_at) }} {{ formatTime(p.received_at) }} · {{ p.received_by }}</td>
                            <td class="px-3 py-2">
                                {{ paymentMethodLabel[p.method] ?? p.method }}<span v-if="p.reference"> · {{ p.reference }}</span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ formatRupees(p.amount_paise) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="can.pay && invoice.balance_paise > 0" aria-labelledby="pay-heading" class="rounded-lg border bg-card p-4">
            <h2 id="pay-heading" class="font-semibold">Record a payment</h2>
            <form class="mt-2 grid max-w-xl gap-3" @submit.prevent="recordPayment">
                <FormField
                    id="pay-amount"
                    label="Amount (Rs)"
                    required
                    :hint="`Balance due ${formatRupees(invoice.balance_paise)}.`"
                    :error="amountError ?? pay.errors.amount"
                >
                    <template #default="{ id, aria }"><Input :id="id" v-model="pay.amount" v-bind="aria" inputmode="decimal" /></template>
                </FormField>
                <fieldset class="grid gap-1">
                    <legend class="text-sm font-medium">Method</legend>
                    <div class="flex flex-wrap gap-4">
                        <label v-for="m in methods" :key="m" class="flex items-center gap-2 text-sm">
                            <input v-model="pay.method" type="radio" name="method" :value="m" class="size-4" />
                            {{ paymentMethodLabel[m] }}
                        </label>
                    </div>
                    <p v-if="pay.errors.method" class="text-sm text-destructive">{{ pay.errors.method }}</p>
                </fieldset>
                <FormField
                    id="pay-reference"
                    :label="
                        pay.method === 'upi' ? 'UPI transaction reference' : pay.method === 'card' ? 'Card slip reference' : 'Reference (optional)'
                    "
                    :required="needsReference"
                    :error="pay.errors.reference ?? (referenceMissing && pay.isDirty ? 'Enter the card slip or UPI transaction reference.' : null)"
                >
                    <template #default="{ id, aria }"><Input :id="id" v-model="pay.reference" v-bind="aria" maxlength="100" /></template>
                </FormField>
                <div>
                    <Button type="submit" :disabled="pay.processing || !!amountError || referenceMissing">
                        Record {{ payPaise && !amountError ? formatRupees(payPaise) : 'payment' }}
                    </Button>
                </div>
            </form>
        </section>

        <RefundPanel v-if="invoice.status === 'issued'" :invoice-id="String(invoice.id)" :refresh-key="invoice.balance_paise" />

        <ReasonDialog
            v-model:open="cancelOpen"
            title="Cancel invoice"
            description="Only an invoice without payments can be cancelled. The record and its number are kept."
            confirm-label="Cancel invoice"
            destructive
            :min-length="3"
            @confirm="cancel"
        />
    </HmsPage>
</template>
