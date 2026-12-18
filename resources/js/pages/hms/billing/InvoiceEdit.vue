<script setup lang="ts">
import ErrorSummary from '@/components/hms/billing/ErrorSummary.vue';
import InvoiceHeader from '@/components/hms/billing/InvoiceHeader.vue';
import LinesTable, { type Line, type Totals } from '@/components/hms/billing/LinesTable.vue';
import FormField from '@/components/hms/FormField.vue';
import { formatRupees, paiseToRupeeInput, rupeesToPaise } from '@/components/hms/money';
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type Candidate = {
    key: string;
    source_type: string;
    kind: string;
    description: string;
    quantity: number;
    unit_price_paise: number;
    amount_paise: number;
    available: boolean;
    blocked: string | null;
};

const props = defineProps<{
    invoice: Totals & { id: number; status: string; discount_reason: string | null };
    patient: { uhid: string | null; name: string | null; sex: 'female' | 'male' | 'other' | null; age: number | null };
    encounter: { token: string; date: string | null; doctor: string | null } | null;
    items: Line[];
    candidates: Candidate[];
    can: { edit: boolean; issue: boolean; cancel: boolean };
    notice?: string | null;
}>();

const base = computed(() => `/billing/invoices/${props.invoice.id}`);
const busy = ref(false);
const visit = { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) };

/* Proposed lines: available ones start ticked. */
const available = computed(() => props.candidates.filter((c) => c.available));
const selected = ref<string[]>([]);
watch(
    () => props.candidates,
    () => (selected.value = available.value.map((c) => c.key)),
    { immediate: true },
);
function addSelected() {
    if (!selected.value.length) return;
    router.put(base.value, { sources: selected.value }, visit);
}

/* Hand-entered line. */
const line = useForm({ description: '', quantity: '1', unit_price: '' });
const lineError = computed(() =>
    line.unit_price !== '' && rupeesToPaise(line.unit_price) === null ? 'Enter rupees, for example 250 or 250.50.' : null,
);
function addLine() {
    if (lineError.value) return;
    line.post(`${base.value}/lines`, { preserveScroll: true, onSuccess: () => line.reset() });
}

function remove(item: Line) {
    router.delete(`${base.value}/lines/${item.id}`, visit);
}

/* Discount. */
const discount = useForm({
    discount: props.invoice.discount_paise ? paiseToRupeeInput(props.invoice.discount_paise) : '0',
    discount_reason: props.invoice.discount_reason ?? '',
});
const discountPaise = computed(() => rupeesToPaise(discount.discount));
const discountError = computed(() => {
    if (discountPaise.value === null) return 'Enter rupees, for example 100 or 99.50.';
    if (discountPaise.value > props.invoice.subtotal_paise) return 'The discount cannot be more than the subtotal.';
    return null;
});
const reasonMissing = computed(() => (discountPaise.value ?? 0) > 0 && !discount.discount_reason.trim());
function saveDiscount() {
    if (discountError.value || reasonMissing.value) return;
    discount.put(`${base.value}/discount`, { preserveScroll: true });
}

/* Issue (two-step) and cancel. */
const confirmIssue = ref(false);
function issue() {
    router.post(`${base.value}/issue`, {}, visit);
}
const cancelOpen = ref(false);
function cancel(reason: string) {
    router.post(`${base.value}/cancel`, { reason }, visit);
}
</script>

<template>
    <HmsPage
        title="Draft invoice"
        description="Lines can change until the invoice is issued. Issuing assigns the number and freezes the lines."
        :notice="notice"
        :breadcrumbs="[
            { title: 'Billing', href: '/dashboards/billing' },
            { title: 'Invoices', href: '/billing/invoices' },
            { title: 'Draft invoice', href: `${base}/edit` },
        ]"
    >
        <template #actions>
            <Button as-child variant="outline"><a :href="`${base}/print`" target="_blank" rel="noopener">Print draft</a></Button>
            <Button v-if="can.cancel" variant="outline" :disabled="busy" @click="cancelOpen = true">Cancel draft</Button>
        </template>

        <ErrorSummary />
        <InvoiceHeader :patient="patient" :encounter="encounter" />

        <section aria-labelledby="lines-heading" class="grid gap-2">
            <h2 id="lines-heading" class="font-semibold">Lines</h2>
            <LinesTable
                :items="items"
                :totals="invoice"
                :discount-reason="invoice.discount_reason"
                :removable="can.edit"
                :busy="busy"
                @remove="remove"
            />
        </section>

        <section v-if="candidates.length" aria-labelledby="proposed-heading" class="rounded-lg border bg-card p-4">
            <h2 id="proposed-heading" class="font-semibold">Not yet billed for this visit</h2>
            <form class="mt-2 grid gap-2" @submit.prevent="addSelected">
                <fieldset class="grid gap-1">
                    <legend class="sr-only">Choose lines to add</legend>
                    <label
                        v-for="c in candidates"
                        :key="c.key"
                        class="flex flex-wrap items-center gap-3 rounded px-1 py-1"
                        :class="c.available ? '' : 'opacity-70'"
                    >
                        <input
                            v-model="selected"
                            type="checkbox"
                            class="size-4"
                            :value="c.key"
                            :disabled="!c.available"
                            :aria-describedby="c.blocked ? `blocked-${c.key}` : undefined"
                        />
                        <span class="flex-1"
                            >{{ c.description }} <span v-if="c.quantity > 1" class="text-muted-foreground">× {{ c.quantity }}</span></span
                        >
                        <span class="tabular-nums">{{ c.available ? formatRupees(c.amount_paise) : '' }}</span>
                        <span v-if="c.blocked" :id="`blocked-${c.key}`" class="basis-full pl-7 text-xs text-muted-foreground">{{ c.blocked }}</span>
                    </label>
                </fieldset>
                <div>
                    <Button type="submit" :disabled="busy || !selected.length"
                        >Add {{ selected.length }} selected line{{ selected.length === 1 ? '' : 's' }}</Button
                    >
                </div>
            </form>
        </section>

        <div class="grid gap-4 lg:grid-cols-2">
            <section aria-labelledby="other-heading" class="rounded-lg border bg-card p-4">
                <h2 id="other-heading" class="font-semibold">Add another charge</h2>
                <form class="mt-2 grid gap-3" @submit.prevent="addLine">
                    <FormField id="line-description" label="Description" required :error="line.errors.description">
                        <template #default="{ id, aria }"><Input :id="id" v-model="line.description" v-bind="aria" maxlength="200" /></template>
                    </FormField>
                    <div class="grid grid-cols-2 gap-3">
                        <FormField id="line-quantity" label="Quantity" required :error="line.errors.quantity">
                            <template #default="{ id, aria }">
                                <Input :id="id" v-model="line.quantity" v-bind="aria" type="number" min="1" max="999" step="1" inputmode="numeric" />
                            </template>
                        </FormField>
                        <FormField id="line-price" label="Unit price (Rs)" required :error="lineError ?? line.errors.unit_price">
                            <template #default="{ id, aria }"
                                ><Input :id="id" v-model="line.unit_price" v-bind="aria" inputmode="decimal" placeholder="250.00"
                            /></template>
                        </FormField>
                    </div>
                    <div>
                        <Button type="submit" variant="outline" :disabled="line.processing || !line.description.trim() || !line.unit_price"
                            >Add charge</Button
                        >
                    </div>
                </form>
            </section>

            <section aria-labelledby="discount-heading" class="rounded-lg border bg-card p-4">
                <h2 id="discount-heading" class="font-semibold">Discount</h2>
                <form class="mt-2 grid gap-3" @submit.prevent="saveDiscount">
                    <FormField
                        id="discount-amount"
                        label="Discount (Rs)"
                        :hint="`At most the subtotal, ${formatRupees(invoice.subtotal_paise)}.`"
                        :error="discountError ?? discount.errors.discount"
                    >
                        <template #default="{ id, aria }"><Input :id="id" v-model="discount.discount" v-bind="aria" inputmode="decimal" /></template>
                    </FormField>
                    <FormField
                        id="discount-reason"
                        label="Reason"
                        :required="(discountPaise ?? 0) > 0"
                        :error="discount.errors.discount_reason ?? (reasonMissing ? 'A discount needs a reason.' : null)"
                    >
                        <template #default="{ id, aria }"
                            ><Input :id="id" v-model="discount.discount_reason" v-bind="aria" maxlength="255"
                        /></template>
                    </FormField>
                    <div>
                        <Button type="submit" variant="outline" :disabled="discount.processing || !!discountError || reasonMissing"
                            >Save discount</Button
                        >
                    </div>
                </form>
            </section>
        </div>

        <section v-if="can.issue" aria-labelledby="issue-heading" class="rounded-lg border bg-card p-4">
            <h2 id="issue-heading" class="font-semibold">Issue</h2>
            <p class="text-sm text-muted-foreground">
                Total {{ formatRupees(invoice.total_paise) }}. After issuing, lines and discount cannot change.
            </p>
            <div class="mt-2 flex flex-wrap gap-2">
                <Button v-if="!confirmIssue" :disabled="busy || !items.length || invoice.total_paise <= 0" @click="confirmIssue = true"
                    >Issue invoice</Button
                >
                <template v-else>
                    <Button :disabled="busy" @click="issue">Yes, issue for {{ formatRupees(invoice.total_paise) }}</Button>
                    <Button variant="outline" @click="confirmIssue = false">Back</Button>
                </template>
            </div>
        </section>

        <ReasonDialog
            v-model:open="cancelOpen"
            title="Cancel draft invoice"
            description="The draft is kept for the record. Its lines can then be billed on another invoice."
            confirm-label="Cancel draft"
            destructive
            :min-length="3"
            @confirm="cancel"
        />
    </HmsPage>
</template>
