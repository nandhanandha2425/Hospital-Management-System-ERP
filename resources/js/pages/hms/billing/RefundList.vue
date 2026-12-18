<script setup lang="ts">
import { formatDate, formatTime } from '@/components/hms/format';
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import { formatRupees, refundMethodLabel } from '@/components/hms/refundMoney';
import ApproveRefundDialog from '@/components/hms/refunds/ApproveRefundDialog.vue';
import RefundStatusPill from '@/components/hms/refunds/RefundStatusPill.vue';
import type { ApproveDecision, RefundListRow } from '@/components/hms/refunds/types';
import { touchButton } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { UserX } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/**
 * Refund requests. Billing staff see the requests they made; approvers (billing.refunds.approve) see every
 * request in their branches. Approve / reject buttons appear only when the server says `can_decide`
 * (never on your own request); the server re-checks on the locked row anyway.
 */
const props = defineProps<{
    status: 'requested' | 'approved' | 'rejected' | 'all';
    sees_all: boolean;
    can_approve: boolean;
    counts: { requested: number; approved: number; rejected: number };
    refunds: RefundListRow[];
    limit: number;
    breadcrumbs?: Array<{ title: string; href: string }>;
}>();

const page = usePage();
const errors = computed(() => (page.props.errors ?? {}) as Record<string, string>);
const notice = ref<string | null>(null);
const busyId = ref<string | null>(null);
const approving = ref<RefundListRow | null>(null);
const rejecting = ref<RefundListRow | null>(null);

const tabs = computed(() => [
    { key: 'requested', label: 'Awaiting approval', count: props.counts.requested },
    { key: 'approved', label: 'Approved', count: props.counts.approved },
    { key: 'rejected', label: 'Rejected', count: props.counts.rejected },
    { key: 'all', label: 'All', count: props.counts.requested + props.counts.approved + props.counts.rejected },
]);

const when = (iso: string | null) => (iso ? `${formatDate(iso)}, ${formatTime(iso)}` : '');

function decide(row: RefundListRow, url: string | null, data: Record<string, string | null>, done: string) {
    if (!url) return;
    router.post(url, data, {
        preserveScroll: true,
        onStart: () => (busyId.value = row.id),
        onFinish: () => (busyId.value = null),
        onSuccess: () => {
            if (!Object.keys(errors.value).length) notice.value = done;
        },
    });
}

function approve(decision: ApproveDecision) {
    const row = approving.value;
    if (!row) return;
    decide(row, row.approve_url, decision, `Refund of ${formatRupees(row.amount_paise)} on ${row.invoice.invoice_no ?? 'the invoice'} approved.`);
}

function reject(note: string) {
    const row = rejecting.value;
    if (!row) return;
    decide(
        row,
        row.reject_url,
        { decision_note: note },
        `Refund of ${formatRupees(row.amount_paise)} on ${row.invoice.invoice_no ?? 'the invoice'} rejected.`,
    );
}
</script>

<template>
    <HmsPage
        title="Refunds"
        :description="
            props.sees_all
                ? 'Refund requests in your branch. A refund must be approved by someone other than the person who requested it.'
                : 'Refunds you have requested. Another person with approval rights decides each one.'
        "
        :breadcrumbs="props.breadcrumbs"
        :notice="notice"
    >
        <p
            v-if="errors.conflict || errors.refund_method || errors.decision_note"
            role="alert"
            class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900 dark:bg-red-950 dark:text-red-100"
        >
            {{ errors.conflict ?? errors.refund_method ?? errors.decision_note }}
        </p>

        <nav aria-label="Filter refunds by status">
            <ul class="flex flex-wrap gap-2">
                <li v-for="tab in tabs" :key="tab.key">
                    <Link
                        :href="route('billing.refunds.index', { status: tab.key })"
                        preserve-scroll
                        :aria-current="props.status === tab.key ? 'page' : undefined"
                        class="inline-flex min-h-11 items-center gap-2 rounded-md border px-4 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        :class="props.status === tab.key ? 'border-primary bg-primary text-primary-foreground' : 'bg-background hover:bg-muted'"
                    >
                        {{ tab.label }} <span class="tabular-nums">({{ tab.count }})</span>
                    </Link>
                </li>
            </ul>
        </nav>

        <p v-if="!props.refunds.length" class="rounded-md border p-6 text-center text-muted-foreground">No refunds in this view.</p>
        <p v-else-if="props.refunds.length >= props.limit" class="text-sm text-muted-foreground">
            Showing the latest {{ props.limit }} refunds. Use the status filters to narrow the list.
        </p>

        <div v-if="props.refunds.length" class="overflow-x-auto rounded-lg border bg-card">
            <table class="w-full text-sm">
                <caption class="sr-only">
                    Refund requests
                </caption>
                <thead class="text-left text-muted-foreground">
                    <tr>
                        <th scope="col" class="px-3 py-2">Invoice and patient</th>
                        <th scope="col" class="px-3 py-2 text-right">Amount</th>
                        <th scope="col" class="px-3 py-2">Reason</th>
                        <th scope="col" class="px-3 py-2">Status</th>
                        <th scope="col" class="px-3 py-2">Requested</th>
                        <th scope="col" class="px-3 py-2">Decision</th>
                        <th scope="col" class="px-3 py-2"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in props.refunds" :key="row.id" class="border-t align-top">
                        <th scope="row" class="px-3 py-2 text-left font-normal">
                            <Link v-if="row.invoice.show_url" :href="row.invoice.show_url" class="font-medium underline underline-offset-4">{{
                                row.invoice.invoice_no
                            }}</Link>
                            <span v-else class="font-medium">{{ row.invoice.invoice_no }}</span>
                            <span class="block font-mono text-xs">{{ row.patient.uhid }}</span>
                            <span class="block text-muted-foreground">{{ row.patient.name }}</span>
                            <span class="block text-xs text-muted-foreground"
                                >Receipt {{ row.payment.receipt_no }} ({{ formatRupees(row.payment.amount_paise) }})</span
                            >
                        </th>
                        <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ formatRupees(row.amount_paise) }}</td>
                        <td class="max-w-64 px-3 py-2">{{ row.reason }}</td>
                        <td class="px-3 py-2"><RefundStatusPill :status="row.status" /></td>
                        <td class="px-3 py-2">
                            {{ row.requested_by }}<span v-if="row.requested_by_me"> (you)</span>
                            <span class="block text-xs text-muted-foreground">{{ when(row.requested_at) }}</span>
                        </td>
                        <td class="px-3 py-2">
                            <template v-if="row.decided_by">
                                {{ row.decided_by }}
                                <span class="block text-xs text-muted-foreground">{{ when(row.decided_at) }}</span>
                                <span v-if="row.refund_method" class="block text-xs"
                                    >Refunded by {{ refundMethodLabel[row.refund_method] ?? row.refund_method }}</span
                                >
                                <span v-if="row.decision_note" class="block text-xs">Note: {{ row.decision_note }}</span>
                            </template>
                            <span v-else class="text-muted-foreground">Not decided</span>
                        </td>
                        <td class="px-3 py-2">
                            <div v-if="row.can_decide" class="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    :class="touchButton"
                                    :disabled="busyId === row.id"
                                    :aria-label="`Approve refund of ${formatRupees(row.amount_paise)} on ${row.invoice.invoice_no}`"
                                    @click="approving = row"
                                    >Approve</Button
                                >
                                <Button
                                    type="button"
                                    variant="outline"
                                    :class="touchButton"
                                    :disabled="busyId === row.id"
                                    :aria-label="`Reject refund of ${formatRupees(row.amount_paise)} on ${row.invoice.invoice_no}`"
                                    @click="rejecting = row"
                                    >Reject</Button
                                >
                            </div>
                            <p
                                v-else-if="row.status === 'requested' && row.requested_by_me && props.can_approve"
                                class="flex items-center gap-1 text-xs text-muted-foreground"
                            >
                                <UserX class="size-4 shrink-0" aria-hidden="true" /> You requested this, so someone else must decide it.
                            </p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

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
            description="The requester sees your note. No money is returned and the amount becomes refundable again."
            confirm-label="Reject refund"
            reason-label="Note"
            destructive
            :min-length="5"
            :suggestions="['Duplicate request', 'Service was provided', 'Amount does not match the receipt']"
            @update:open="(v: boolean) => (rejecting = v ? rejecting : null)"
            @confirm="reject"
        />
    </HmsPage>
</template>
