<script setup lang="ts">
import { formatDate, formatTime } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import { formatRupees, paiseToInput, parseRupeesToPaise, refundMethodLabel } from '@/components/hms/refundMoney';
import ApproveRefundDialog from '@/components/hms/refunds/ApproveRefundDialog.vue';
import RefundStatusPill from '@/components/hms/refunds/RefundStatusPill.vue';
import type { ApproveDecision, PanelPayment, PanelResponse, RefundRow } from '@/components/hms/refunds/types';
import { selectClass, textareaClass, touchButton, touchInput } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { RefreshCw, Undo2, UserX } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';

/**
 * Refunds of one invoice, loaded from `billing.refunds.for-invoice`. Shows each payment with what can still be
 * refunded, a request form, and the refund history. Every button is shown only when the server says it is
 * allowed (`can_request`, `can_decide`); the server re-checks every action, including that the approver
 * is not the requester. Never logs payloads.
 */
const props = defineProps<{ invoiceId: string; refreshKey?: number }>();

const state = ref<'loading' | 'ready' | 'error' | 'forbidden'>('loading');
const data = ref<PanelResponse | null>(null);
const notice = ref<string | null>(null);
const failure = ref<string | null>(null);
const busy = ref(false);

const paymentId = ref('');
const amount = ref('');
const reason = ref('');
const formErrors = ref<Record<string, string>>({});
const approving = ref<RefundRow | null>(null);
const rejecting = ref<RefundRow | null>(null);

const uid = `refund-${Math.random().toString(36).slice(2, 8)}`;
const when = (iso: string | null) => (iso ? `${formatDate(iso)}, ${formatTime(iso)}` : '');
const csrf = () => decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1] ?? '');

const requestable = computed<PanelPayment[]>(() => (data.value?.payments ?? []).filter((p) => p.can_request));
const selected = computed(() => requestable.value.find((p) => p.id === paymentId.value) ?? null);

async function load() {
    state.value = 'loading';
    try {
        const response = await fetch(route('billing.refunds.for-invoice', { invoice: props.invoiceId }), {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        if (response.status === 403 || response.status === 404) {
            state.value = 'forbidden';
            return;
        }
        if (!response.ok) throw new Error(`Request failed (${response.status})`);
        data.value = (await response.json()) as PanelResponse;
        if (!requestable.value.some((p) => p.id === paymentId.value)) paymentId.value = requestable.value[0]?.id ?? '';
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}

/** POST JSON; returns true on success, otherwise fills `failure` / `formErrors` with the server's message. */
async function send(url: string, body: Record<string, unknown>): Promise<boolean> {
    busy.value = true;
    failure.value = null;
    formErrors.value = {};
    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body),
        });
        if (response.ok) return true;
        const payload = await response.json().catch(() => ({}));
        if (response.status === 422 && payload.errors) {
            formErrors.value = Object.fromEntries(Object.entries(payload.errors as Record<string, string[]>).map(([k, v]) => [k, v[0]]));
            failure.value = Object.values(formErrors.value)[0] ?? 'Check the form.';
        } else if (response.status === 403) {
            failure.value =
                payload.message && payload.message !== 'This action is unauthorized.' ? payload.message : 'You are not allowed to do this.';
        } else {
            failure.value = payload.message ?? `The request failed (${response.status}).`;
        }
        return false;
    } catch {
        failure.value = 'The server could not be reached. Try again.';
        return false;
    } finally {
        busy.value = false;
    }
}

// One key per request form: a repeated click can never create a second refund request.
const requestKey = ref(crypto.randomUUID());

async function submitRequest() {
    const errors: Record<string, string> = {};
    const paise = parseRupeesToPaise(amount.value);
    if (!selected.value) errors.payment = 'Choose the payment to refund.';
    if (paise === null) errors.amount_paise = 'Enter an amount in rupees greater than zero, with at most two decimals.';
    else if (selected.value && paise > selected.value.refundable_paise)
        errors.amount_paise = `At most ${formatRupees(selected.value.refundable_paise)} can still be refunded on this payment.`;
    if (reason.value.trim().length < 5) errors.reason = 'Enter a reason of at least 5 characters.';
    formErrors.value = errors;
    if (Object.keys(errors).length || !selected.value || paise === null) return;

    if (await send(selected.value.request_url, { amount_paise: paise, reason: reason.value.trim(), idempotency_key: requestKey.value })) {
        requestKey.value = crypto.randomUUID();
        notice.value = `Refund of ${formatRupees(paise)} requested. Another person with approval rights must approve it.`;
        amount.value = '';
        reason.value = '';
        await load();
    }
}

async function approve(decision: ApproveDecision) {
    const row = approving.value;
    if (!row?.approve_url) return;
    if (await send(row.approve_url, decision)) notice.value = `Refund of ${formatRupees(row.amount_paise)} approved.`;
    await load();
}

async function reject(note: string) {
    const row = rejecting.value;
    if (!row?.reject_url) return;
    if (await send(row.reject_url, { decision_note: note })) notice.value = `Refund of ${formatRupees(row.amount_paise)} rejected.`;
    await load();
}

onMounted(load);
watch(() => props.invoiceId, load);
// A new payment on the invoice changes its balance: reload so the new receipt can be refunded without pressing Refresh.
watch(() => props.refreshKey, load);
</script>

<template>
    <Card aria-labelledby="refunds-heading">
        <CardHeader class="flex flex-row items-start justify-between gap-3 space-y-0">
            <div>
                <CardTitle id="refunds-heading" class="flex items-center gap-2 text-base">
                    <Undo2 class="size-4" aria-hidden="true" /> Refunds
                </CardTitle>
                <CardDescription
                    >A refund is paid out only after a second person approves it. The requester can never approve their own request.</CardDescription
                >
            </div>
            <Button type="button" variant="outline" size="sm" :disabled="state === 'loading' || busy" @click="load">
                <RefreshCw class="size-4" aria-hidden="true" /> Refresh
            </Button>
        </CardHeader>

        <CardContent class="grid gap-4">
            <div aria-live="polite" class="grid gap-2">
                <p v-if="state === 'loading'" class="text-sm text-muted-foreground">Loading refunds…</p>
                <p v-else-if="state === 'forbidden'" class="text-sm text-muted-foreground">You do not have access to refunds for this invoice.</p>
                <p v-else-if="state === 'error'" class="text-sm text-destructive">Refunds could not be loaded. Try Refresh.</p>
                <p
                    v-if="notice"
                    class="rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100"
                >
                    {{ notice }}
                </p>
            </div>
            <p
                v-if="failure"
                role="alert"
                class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900 dark:bg-red-950 dark:text-red-100"
            >
                {{ failure }}
            </p>

            <template v-if="data && state !== 'forbidden'">
                <p v-if="!data.invoice.accepts_refunds" class="text-sm text-muted-foreground">Refunds can only be requested on an issued invoice.</p>

                <section aria-labelledby="refund-payments-heading" class="grid gap-2">
                    <h3 id="refund-payments-heading" class="text-sm font-semibold">Payments</h3>
                    <p v-if="!data.payments.length" class="text-sm text-muted-foreground">No payments on this invoice.</p>
                    <div v-else class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <caption class="sr-only">
                                Payments and refundable amounts
                            </caption>
                            <thead class="text-left text-muted-foreground">
                                <tr>
                                    <th scope="col" class="px-2 py-1">Receipt</th>
                                    <th scope="col" class="px-2 py-1 text-right">Paid</th>
                                    <th scope="col" class="px-2 py-1 text-right">Refunded</th>
                                    <th scope="col" class="px-2 py-1 text-right">Awaiting approval</th>
                                    <th scope="col" class="px-2 py-1 text-right">Can still refund</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="p in data.payments" :key="p.id" class="border-t">
                                    <th scope="row" class="px-2 py-1 text-left font-medium">
                                        {{ p.receipt_no }}
                                        <span class="block text-xs font-normal text-muted-foreground"
                                            >{{ refundMethodLabel[p.method] ?? p.method }} · {{ when(p.received_at) }}</span
                                        >
                                    </th>
                                    <td class="px-2 py-1 text-right tabular-nums">{{ formatRupees(p.amount_paise) }}</td>
                                    <td class="px-2 py-1 text-right tabular-nums">{{ formatRupees(p.approved_refunds_paise) }}</td>
                                    <td class="px-2 py-1 text-right tabular-nums">{{ formatRupees(p.requested_refunds_paise) }}</td>
                                    <td class="px-2 py-1 text-right font-semibold tabular-nums">{{ formatRupees(p.refundable_paise) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <form
                    v-if="requestable.length"
                    class="grid gap-3 rounded-md border p-3"
                    :aria-labelledby="`${uid}-title`"
                    @submit.prevent="submitRequest"
                >
                    <h3 :id="`${uid}-title`" class="text-sm font-semibold">Request a refund</h3>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <FormField :id="`${uid}-payment`" label="Payment" required :error="formErrors.payment">
                            <template #default="{ id, aria }">
                                <select :id="id" v-model="paymentId" v-bind="aria" :class="selectClass">
                                    <option v-for="p in requestable" :key="p.id" :value="p.id">
                                        {{ p.receipt_no }} (up to {{ formatRupees(p.refundable_paise) }})
                                    </option>
                                </select>
                            </template>
                        </FormField>
                        <FormField
                            :id="`${uid}-amount`"
                            label="Amount in rupees"
                            required
                            :hint="selected ? `Up to ${formatRupees(selected.refundable_paise)}.` : undefined"
                            :error="formErrors.amount_paise"
                        >
                            <template #default="{ id, aria }">
                                <div class="flex gap-2">
                                    <Input
                                        :id="id"
                                        v-model="amount"
                                        v-bind="aria"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        placeholder="0.00"
                                        :class="touchInput"
                                    />
                                    <Button
                                        v-if="selected"
                                        type="button"
                                        variant="outline"
                                        class="min-h-11"
                                        @click="amount = paiseToInput(selected.refundable_paise)"
                                        >Full</Button
                                    >
                                </div>
                            </template>
                        </FormField>
                    </div>
                    <FormField
                        :id="`${uid}-reason`"
                        label="Reason"
                        required
                        hint="At least 5 characters. Saved in the audit log."
                        :error="formErrors.reason"
                    >
                        <template #default="{ id, aria }">
                            <textarea :id="id" v-model="reason" v-bind="aria" rows="2" maxlength="255" :class="textareaClass" />
                        </template>
                    </FormField>
                    <div>
                        <Button type="submit" :class="touchButton" :disabled="busy">Request refund</Button>
                    </div>
                </form>

                <section aria-labelledby="refund-history-heading" class="grid gap-2">
                    <h3 id="refund-history-heading" class="text-sm font-semibold">Refund history</h3>
                    <p v-if="!data.refunds.length" class="text-sm text-muted-foreground">No refunds on this invoice.</p>
                    <ul v-else class="divide-y rounded-md border">
                        <li v-for="r in data.refunds" :key="r.id" class="grid gap-1 p-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="font-semibold tabular-nums">
                                    {{ formatRupees(r.amount_paise) }}
                                    <span class="font-normal text-muted-foreground">on receipt {{ r.payment.receipt_no }}</span>
                                </p>
                                <RefundStatusPill :status="r.status" />
                            </div>
                            <p class="text-sm">Reason: {{ r.reason }}</p>
                            <p class="text-xs text-muted-foreground">
                                Requested by {{ r.requested_by }}<span v-if="r.requested_by_me"> (you)</span> on {{ when(r.requested_at) }}
                            </p>
                            <p v-if="r.decided_by" class="text-xs text-muted-foreground">
                                {{ r.status === 'approved' ? 'Approved' : 'Rejected' }} by {{ r.decided_by }} on {{ when(r.decided_at) }}
                                <span v-if="r.refund_method"> · refunded by {{ refundMethodLabel[r.refund_method] ?? r.refund_method }}</span>
                                <span v-if="r.decision_note"> · note: {{ r.decision_note }}</span>
                            </p>
                            <div v-if="r.can_decide" class="flex flex-wrap gap-2 pt-1">
                                <Button type="button" size="sm" class="min-h-11" :disabled="busy" @click="approving = r">Approve</Button>
                                <Button type="button" size="sm" variant="outline" class="min-h-11" :disabled="busy" @click="rejecting = r"
                                    >Reject</Button
                                >
                            </div>
                            <p
                                v-else-if="r.status === 'requested' && r.requested_by_me"
                                class="flex items-center gap-1 text-xs text-muted-foreground"
                            >
                                <UserX class="size-4 shrink-0" aria-hidden="true" /> Waiting for another person to approve.
                            </p>
                        </li>
                    </ul>
                </section>
            </template>
        </CardContent>

        <ApproveRefundDialog
            :open="approving !== null"
            :amount-paise="approving?.amount_paise ?? 0"
            :requested-by="approving?.requested_by ?? null"
            :reason="approving?.reason ?? ''"
            @update:open="(v: boolean) => (approving = v ? approving : null)"
            @confirm="approve"
        />
        <ReasonDialog
            :open="rejecting !== null"
            title="Reject refund"
            description="No money is returned and the amount becomes refundable again."
            confirm-label="Reject refund"
            reason-label="Note"
            destructive
            :min-length="5"
            :suggestions="['Duplicate request', 'Service was provided', 'Amount does not match the receipt']"
            @update:open="(v: boolean) => (rejecting = v ? rejecting : null)"
            @confirm="reject"
        />
    </Card>
</template>
