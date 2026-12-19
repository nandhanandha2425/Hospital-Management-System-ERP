<script setup lang="ts">
import FormField from '@/components/hms/FormField.vue';
import { formatRupees } from '@/components/hms/money';
import { selectClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';

interface DayRow {
    date: string;
    [key: string]: number | string | null;
}
interface Section {
    rows: DayRow[];
    totals: Record<string, number>;
}
interface Report {
    days: string[];
    // Only the sections the user may see are sent (billing gets payments only).
    opd?: Section;
    admissions?: Section;
    occupancy?: { rows: DayRow[]; beds_in_service: number; occupied_now: number; peak: number; average_percent: number | null };
    payments?: Section & { refunds_awaiting_approval: number };
}

const props = defineProps<{
    filters: { from: string; to: string; branch_id: number | null };
    filter_errors: Record<string, string>;
    branches: Array<{ id: number; name: string; code: string }>;
    max_days: number;
    today: string;
    report: Report;
}>();

const page = usePage<SharedData>();
const canSeeOutstanding = computed(() => page.props.auth.permissions?.includes('billing.invoices.view') ?? false);

const form = reactive({ from: props.filters.from, to: props.filters.to, branch_id: props.filters.branch_id ?? '' });

function apply(range?: { from: string; to: string }) {
    if (range) Object.assign(form, range);
    router.get('/reports', { from: form.from, to: form.to, branch_id: form.branch_id || undefined }, { preserveScroll: true });
}

const shift = (days: number) => {
    const d = new Date(`${props.today}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() - days);
    return d.toISOString().slice(0, 10);
};
const dayLabel = (iso: string) =>
    new Intl.DateTimeFormat('en-IN', { weekday: 'short', day: '2-digit', month: 'short', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`));
const num = (row: DayRow, key: string) => Number(row[key] ?? 0);
const percent = (value: number | null | undefined) => (value === null || value === undefined ? 'n/a' : `${value}%`);
const branchName = computed(() => props.branches.find((b) => b.id === props.filters.branch_id)?.name ?? 'All my branches');

const th = 'py-2 pr-4 text-right font-medium';
const td = 'py-2 pr-4 text-right tabular-nums';
</script>

<template>
    <HmsPage
        title="Daily reports"
        description="Counts and totals by day. No patient names or IDs appear here."
        :breadcrumbs="[{ title: 'Daily reports', href: '/reports' }]"
    >
        <Card aria-labelledby="filters-heading">
            <CardHeader class="pb-3">
                <CardTitle id="filters-heading" class="text-lg">Filters</CardTitle>
                <CardDescription
                    >Showing {{ filters.from }} to {{ filters.to }} · {{ branchName }}. Days are hospital days (India time).</CardDescription
                >
            </CardHeader>
            <CardContent>
                <form class="grid items-start gap-4 md:grid-cols-[repeat(3,minmax(0,1fr))_auto]" @submit.prevent="apply()">
                    <FormField id="report-from" label="From" :error="filter_errors.from">
                        <template #default="{ id, aria }">
                            <Input :id="id" v-model="form.from" v-bind="aria" type="date" :max="today" class="h-11" />
                        </template>
                    </FormField>
                    <FormField id="report-to" label="To" :hint="`Up to ${max_days} days`" :error="filter_errors.to">
                        <template #default="{ id, aria }">
                            <Input :id="id" v-model="form.to" v-bind="aria" type="date" :max="today" class="h-11" />
                        </template>
                    </FormField>
                    <FormField id="report-branch" label="Branch" :error="filter_errors.branch_id">
                        <template #default="{ id, aria }">
                            <select :id="id" v-model="form.branch_id" v-bind="aria" :class="[selectClass, 'h-11']">
                                <option value="">All my branches</option>
                                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }} ({{ b.code }})</option>
                            </select>
                        </template>
                    </FormField>
                    <div class="flex items-end gap-2 md:pt-6">
                        <Button type="submit" class="h-11">Show report</Button>
                    </div>
                </form>
                <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="Quick ranges">
                    <Button type="button" variant="outline" size="sm" class="h-9" @click="apply({ from: today, to: today })">Today</Button>
                    <Button type="button" variant="outline" size="sm" class="h-9" @click="apply({ from: shift(1), to: shift(1) })">Yesterday</Button>
                    <Button type="button" variant="outline" size="sm" class="h-9" @click="apply({ from: shift(6), to: today })">Last 7 days</Button>
                    <Button type="button" variant="outline" size="sm" class="h-9" @click="apply({ from: shift(29), to: today })">Last 30 days</Button>
                </div>
            </CardContent>
        </Card>

        <Card v-if="report.opd" aria-labelledby="opd-heading">
            <CardHeader class="pb-3">
                <CardTitle id="opd-heading" class="text-lg">OPD visits</CardTitle>
                <CardDescription>Patients checked in each day. Cancelled check-ins are not counted as visits.</CardDescription>
            </CardHeader>
            <CardContent class="overflow-x-auto">
                <table class="w-full text-sm" data-testid="report-opd">
                    <thead class="text-xs text-muted-foreground">
                        <tr>
                            <th scope="col" class="sticky left-0 bg-card py-2 pr-4 text-left font-medium">Day</th>
                            <th scope="col" :class="th">Visits</th>
                            <th scope="col" :class="th">Booked</th>
                            <th scope="col" :class="th">Walk-ins</th>
                            <th scope="col" :class="th">Completed</th>
                            <th scope="col" :class="th">Cancelled</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in report.opd.rows" :key="row.date" class="border-t">
                            <th scope="row" class="sticky left-0 whitespace-nowrap bg-card py-2 pr-4 text-left font-normal">
                                {{ dayLabel(row.date) }}
                            </th>
                            <td :class="td">{{ row.visits }}</td>
                            <td :class="td">{{ row.appointments }}</td>
                            <td :class="td">{{ row.walk_ins }}</td>
                            <td :class="td">{{ row.completed }}</td>
                            <td :class="td">{{ row.cancelled }}</td>
                        </tr>
                    </tbody>
                    <tfoot class="border-t-2 font-semibold">
                        <tr>
                            <th scope="row" class="sticky left-0 bg-card py-2 pr-4 text-left">Total</th>
                            <td :class="td" data-testid="opd-total-visits">{{ report.opd.totals.visits }}</td>
                            <td :class="td">{{ report.opd.totals.appointments }}</td>
                            <td :class="td">{{ report.opd.totals.walk_ins }}</td>
                            <td :class="td">{{ report.opd.totals.completed }}</td>
                            <td :class="td">{{ report.opd.totals.cancelled }}</td>
                        </tr>
                    </tfoot>
                </table>
            </CardContent>
        </Card>

        <Card v-if="report.admissions" aria-labelledby="adm-heading">
            <CardHeader class="pb-3">
                <CardTitle id="adm-heading" class="text-lg">Admissions and discharges</CardTitle>
                <CardDescription>
                    By the day each happened. A bed move is counted as a transfer. See the <Link href="/ward" class="underline">ward screen</Link> for
                    who is in which bed.
                </CardDescription>
            </CardHeader>
            <CardContent class="overflow-x-auto">
                <table class="w-full text-sm" data-testid="report-admissions">
                    <thead class="text-xs text-muted-foreground">
                        <tr>
                            <th scope="col" class="sticky left-0 bg-card py-2 pr-4 text-left font-medium">Day</th>
                            <th scope="col" :class="th">Admitted</th>
                            <th scope="col" :class="th">Bed moves</th>
                            <th scope="col" :class="th">Discharged</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in report.admissions.rows" :key="row.date" class="border-t">
                            <th scope="row" class="sticky left-0 whitespace-nowrap bg-card py-2 pr-4 text-left font-normal">
                                {{ dayLabel(row.date) }}
                            </th>
                            <td :class="td">{{ row.admitted }}</td>
                            <td :class="td">{{ row.transferred }}</td>
                            <td :class="td">{{ row.discharged }}</td>
                        </tr>
                    </tbody>
                    <tfoot class="border-t-2 font-semibold">
                        <tr>
                            <th scope="row" class="sticky left-0 bg-card py-2 pr-4 text-left">Total</th>
                            <td :class="td" data-testid="adm-total-admitted">{{ report.admissions.totals.admitted }}</td>
                            <td :class="td">{{ report.admissions.totals.transferred }}</td>
                            <td :class="td" data-testid="adm-total-discharged">{{ report.admissions.totals.discharged }}</td>
                        </tr>
                    </tfoot>
                </table>
            </CardContent>
        </Card>

        <Card v-if="report.occupancy" aria-labelledby="occ-heading">
            <CardHeader class="pb-3">
                <CardTitle id="occ-heading" class="text-lg">Bed occupancy</CardTitle>
                <CardDescription>
                    Beds occupied at the end of each day (today: right now) out of {{ report.occupancy.beds_in_service }} beds in service. Beds out of
                    service are not counted. Right now {{ report.occupancy.occupied_now }} are occupied. Peak in this range:
                    {{ report.occupancy.peak }}. Average: {{ percent(report.occupancy.average_percent) }}.
                </CardDescription>
            </CardHeader>
            <CardContent class="overflow-x-auto">
                <table class="w-full text-sm" data-testid="report-occupancy">
                    <thead class="text-xs text-muted-foreground">
                        <tr>
                            <th scope="col" class="sticky left-0 bg-card py-2 pr-4 text-left font-medium">Day</th>
                            <th scope="col" :class="th">Occupied</th>
                            <th scope="col" :class="th">Beds in service</th>
                            <th scope="col" :class="th">Occupancy</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in report.occupancy.rows" :key="row.date" class="border-t">
                            <th scope="row" class="sticky left-0 whitespace-nowrap bg-card py-2 pr-4 text-left font-normal">
                                {{ dayLabel(row.date) }}
                            </th>
                            <td :class="td">{{ row.occupied }}</td>
                            <td :class="td">{{ row.beds }}</td>
                            <td :class="td">{{ percent(row.percent as number | null) }}</td>
                        </tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>

        <Card v-if="report.payments" aria-labelledby="pay-heading">
            <CardHeader class="pb-3">
                <CardTitle id="pay-heading" class="text-lg">Payments and refunds</CardTitle>
                <CardDescription>
                    Payments by the day received; refunds by the day they were approved. Refunds still waiting for approval ({{
                        report.payments.refunds_awaiting_approval
                    }}) are not in the totals.
                    <template v-if="canSeeOutstanding"
                        >For unpaid balances see <Link href="/billing/outstanding" class="underline">Outstanding balances</Link>.</template
                    >
                </CardDescription>
            </CardHeader>
            <CardContent class="overflow-x-auto">
                <table class="w-full text-sm" data-testid="report-payments">
                    <thead class="text-xs text-muted-foreground">
                        <tr>
                            <th scope="col" class="sticky left-0 bg-card py-2 pr-4 text-left font-medium">Day</th>
                            <th scope="col" :class="th">Payments</th>
                            <th scope="col" :class="th">Cash</th>
                            <th scope="col" :class="th">Card</th>
                            <th scope="col" :class="th">UPI</th>
                            <th scope="col" :class="th">Other</th>
                            <th scope="col" :class="th">Received</th>
                            <th scope="col" :class="th">Refunds</th>
                            <th scope="col" :class="th">Refunded</th>
                            <th scope="col" :class="th">Net</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in report.payments.rows" :key="row.date" class="border-t">
                            <th scope="row" class="sticky left-0 whitespace-nowrap bg-card py-2 pr-4 text-left font-normal">
                                {{ dayLabel(row.date) }}
                            </th>
                            <td :class="td">{{ row.payments }}</td>
                            <td :class="td">{{ formatRupees(num(row, 'cash_paise')) }}</td>
                            <td :class="td">{{ formatRupees(num(row, 'card_paise')) }}</td>
                            <td :class="td">{{ formatRupees(num(row, 'upi_paise')) }}</td>
                            <td :class="td">{{ formatRupees(num(row, 'other_paise')) }}</td>
                            <td :class="td">{{ formatRupees(num(row, 'received_paise')) }}</td>
                            <td :class="td">{{ row.refunds }}</td>
                            <td :class="td">{{ formatRupees(num(row, 'refunded_paise')) }}</td>
                            <td :class="td">{{ formatRupees(num(row, 'net_paise')) }}</td>
                        </tr>
                    </tbody>
                    <tfoot class="border-t-2 font-semibold">
                        <tr>
                            <th scope="row" class="sticky left-0 bg-card py-2 pr-4 text-left">Total</th>
                            <td :class="td">{{ report.payments.totals.payments }}</td>
                            <td :class="td">{{ formatRupees(report.payments.totals.cash_paise) }}</td>
                            <td :class="td">{{ formatRupees(report.payments.totals.card_paise) }}</td>
                            <td :class="td">{{ formatRupees(report.payments.totals.upi_paise) }}</td>
                            <td :class="td">{{ formatRupees(report.payments.totals.other_paise) }}</td>
                            <td :class="td" data-testid="pay-total-received">{{ formatRupees(report.payments.totals.received_paise) }}</td>
                            <td :class="td">{{ report.payments.totals.refunds }}</td>
                            <td :class="td" data-testid="pay-total-refunded">{{ formatRupees(report.payments.totals.refunded_paise) }}</td>
                            <td :class="td" data-testid="pay-total-net">{{ formatRupees(report.payments.totals.net_paise) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </CardContent>
        </Card>
    </HmsPage>
</template>
