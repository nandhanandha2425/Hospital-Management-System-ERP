<script setup lang="ts">
import ErrorSummary from '@/components/hms/billing/ErrorSummary.vue';
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

type Row = {
    id: number;
    token: string;
    date: string | null;
    uhid: string | null;
    patient: string | null;
    doctor: string | null;
    status: string;
    consultation_signed: boolean;
    fee_status: 'pending' | 'paid' | 'waived';
    billable: boolean;
    draft_invoice_id: number | null;
};

const props = defineProps<{ encounters: Row[]; filters: { q: string }; can: { waive: boolean }; notice?: string | null }>();

const q = ref(props.filters.q);
const busy = ref(false);
const waiving = ref<Row | null>(null);
const waiveOpen = ref(false);

function search() {
    router.get('/billing/invoices/new', { q: q.value.trim() || undefined }, { preserveState: true, replace: true });
}

function create(row: Row) {
    router.post('/billing/invoices', { encounter_id: row.id }, { onStart: () => (busy.value = true), onFinish: () => (busy.value = false) });
}

function askWaive(row: Row) {
    waiving.value = row;
    waiveOpen.value = true;
}

function waive(reason: string) {
    if (!waiving.value) return;
    router.post(`/billing/encounters/${waiving.value.id}/fee-waiver`, { reason }, { preserveScroll: true });
}

const feeLabel = { pending: 'Fee pending', paid: 'Fee paid', waived: 'Fee waived' } as const;
const feeTone = { pending: 'warning', paid: 'success', waived: 'neutral' } as const;
</script>

<template>
    <HmsPage
        title="New invoice"
        description="Find the visit to bill by UHID or today's token number. Visits with a signed consultation and the fee pending are listed first."
        :notice="notice"
        :breadcrumbs="[
            { title: 'Billing', href: '/dashboards/billing' },
            { title: 'Invoices', href: '/billing/invoices' },
            { title: 'New invoice', href: '/billing/invoices/new' },
        ]"
    >
        <ErrorSummary />

        <form class="flex flex-wrap items-end gap-3" role="search" @submit.prevent="search">
            <div class="grid gap-1">
                <label for="encounter-search" class="text-sm font-medium">UHID or token</label>
                <Input id="encounter-search" v-model="q" type="search" class="w-72" maxlength="40" placeholder="BR1-000123 or T-07" />
            </div>
            <Button type="submit" variant="outline">Search</Button>
        </form>

        <div class="overflow-x-auto rounded-lg border bg-card">
            <table class="w-full text-sm">
                <caption class="sr-only">
                    Visits to bill
                </caption>
                <thead class="bg-muted text-left">
                    <tr>
                        <th scope="col" class="px-3 py-2">Visit</th>
                        <th scope="col" class="px-3 py-2">Patient</th>
                        <th scope="col" class="px-3 py-2">Doctor</th>
                        <th scope="col" class="px-3 py-2">Consultation</th>
                        <th scope="col" class="px-3 py-2">Fee</th>
                        <th scope="col" class="px-3 py-2"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!encounters.length">
                        <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">
                            {{ filters.q ? 'No visit matches.' : 'No visits with a pending fee in the last week.' }}
                        </td>
                    </tr>
                    <tr v-for="row in encounters" :key="row.id" class="border-t">
                        <th scope="row" class="px-3 py-2 text-left font-medium">
                            {{ row.token }} <span class="block text-xs font-normal text-muted-foreground">{{ row.date }}</span>
                        </th>
                        <td class="px-3 py-2">
                            {{ row.patient }} <span class="block font-mono text-xs text-muted-foreground">{{ row.uhid }}</span>
                        </td>
                        <td class="px-3 py-2">{{ row.doctor }}</td>
                        <td class="px-3 py-2">
                            <StatusPill :tone="row.consultation_signed ? 'success' : 'neutral'">{{
                                row.consultation_signed ? 'Signed' : 'Not signed'
                            }}</StatusPill>
                        </td>
                        <td class="px-3 py-2">
                            <StatusPill :tone="feeTone[row.fee_status]">{{ feeLabel[row.fee_status] }}</StatusPill>
                        </td>
                        <td class="px-3 py-2">
                            <div class="flex flex-wrap justify-end gap-2">
                                <Button v-if="row.draft_invoice_id" as-child size="sm" variant="outline">
                                    <Link :href="`/billing/invoices/${row.draft_invoice_id}/edit`">Open draft</Link>
                                </Button>
                                <Button
                                    v-else
                                    size="sm"
                                    :disabled="busy"
                                    :aria-label="`Create invoice for ${row.token} ${row.uhid}`"
                                    @click="create(row)"
                                >
                                    Create invoice
                                </Button>
                                <Button
                                    v-if="can.waive && row.fee_status === 'pending'"
                                    size="sm"
                                    variant="outline"
                                    :aria-label="`Waive consultation fee for ${row.token} ${row.uhid}`"
                                    @click="askWaive(row)"
                                >
                                    Waive fee
                                </Button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <ReasonDialog
            v-model:open="waiveOpen"
            title="Waive consultation fee"
            description="The fee for this visit will not be charged. A fee already on an invoice cannot be waived."
            confirm-label="Waive fee"
            :min-length="3"
            @confirm="waive"
        />
    </HmsPage>
</template>
