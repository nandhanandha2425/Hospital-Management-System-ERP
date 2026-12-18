<script setup lang="ts">
import FormField from '@/components/hms/FormField.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { formatDate, formatTime } from '@/components/hms/format';
import { formatPaise } from '@/components/hms/pharmacyMoney';
import { textareaClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, useForm } from '@inertiajs/vue3';

type Movement = { id: number; type: string; quantity: number; balance_after: number; reason: string | null; by: string | null; occurred_at: string };

const props = defineProps<{
    batch: {
        id: number;
        medicine: { name: string; generic_name: string | null; strength: string | null; form: string | null } | null;
        batch_no: string;
        expiry_date: string;
        expired: boolean;
        unit_price_paise: number;
        received_quantity: number;
        quantity_on_hand: number;
        supplier_name: string | null;
        received_at: string;
        received_by: string | null;
        is_active: boolean;
    };
    ledger: { data: Movement[]; links: { url: string | null; label: string; active: boolean }[] };
    canAdjust: boolean;
    notice: string | null;
}>();

const typeLabel: Record<string, string> = { receipt: 'Received', dispense: 'Dispensed', adjustment: 'Adjustment', write_off: 'Write-off' };
const adjust = useForm({ delta: '', reason: '' });
const writeOff = useForm({ reason: '' });
const base = `/pharmacy/stock/batches/${props.batch.id}`;
const submitAdjust = () => adjust.post(`${base}/adjust`, { preserveScroll: true, onSuccess: () => adjust.reset() });
const submitWriteOff = () => writeOff.post(`${base}/write-off`, { preserveScroll: true, onSuccess: () => writeOff.reset() });
</script>

<template>
    <HmsPage
        :title="`Batch ${batch.batch_no}`"
        :description="batch.medicine ? [batch.medicine.name, batch.medicine.strength, batch.medicine.form].filter(Boolean).join(' · ') : undefined"
        :notice="notice"
        :breadcrumbs="[
            { title: 'Pharmacy', href: '/dashboards/pharmacy' },
            { title: 'Stock', href: '/pharmacy/stock' },
            { title: `Batch ${batch.batch_no}`, href: base },
        ]"
    >
        <template #actions>
            <Button as-child variant="outline"><Link href="/pharmacy/stock">Back to stock</Link></Button>
        </template>

        <section class="grid gap-3 rounded-lg border bg-card p-4 sm:grid-cols-2 lg:grid-cols-4" aria-label="Batch summary">
            <div>
                <p class="text-sm text-muted-foreground">On hand</p>
                <p class="text-3xl font-semibold tabular-nums">{{ batch.quantity_on_hand }}</p>
            </div>
            <div>
                <p class="text-sm text-muted-foreground">Expiry</p>
                <p class="font-medium">
                    {{ formatDate(batch.expiry_date) }}
                    <StatusPill v-if="batch.expired" tone="danger">Expired</StatusPill>
                </p>
            </div>
            <div>
                <p class="text-sm text-muted-foreground">Unit price</p>
                <p class="font-medium tabular-nums">{{ formatPaise(batch.unit_price_paise) }}</p>
            </div>
            <div>
                <p class="text-sm text-muted-foreground">Status</p>
                <StatusPill v-if="batch.is_active" tone="success">Active</StatusPill>
                <StatusPill v-else tone="neutral">Written off / inactive</StatusPill>
            </div>
            <div>
                <p class="text-sm text-muted-foreground">Received</p>
                <p>{{ batch.received_quantity }} units on {{ formatDate(batch.received_at) }} by {{ batch.received_by ?? 'unknown' }}</p>
            </div>
            <div>
                <p class="text-sm text-muted-foreground">Supplier</p>
                <p>{{ batch.supplier_name ?? 'Not recorded' }}</p>
            </div>
        </section>

        <section v-if="canAdjust && batch.is_active" class="grid gap-4 lg:grid-cols-2" aria-label="Adjust or write off">
            <form class="grid gap-3 rounded-lg border bg-card p-4" novalidate @submit.prevent="submitAdjust">
                <h2 class="font-semibold">Adjust stock</h2>
                <FormField
                    id="delta"
                    label="Change (+ or - units)"
                    required
                    :error="adjust.errors.delta"
                    hint="For example -3 for 3 damaged units, 5 to add a count correction."
                >
                    <template #default="{ id, aria }"><Input :id="id" v-model="adjust.delta" v-bind="aria" type="number" step="1" /></template>
                </FormField>
                <FormField id="adjust_reason" label="Reason" required :error="adjust.errors.reason">
                    <template #default="{ id, aria }">
                        <textarea :id="id" v-model="adjust.reason" v-bind="aria" rows="2" maxlength="255" :class="textareaClass" />
                    </template>
                </FormField>
                <Button type="submit" class="justify-self-start" :disabled="adjust.processing || !adjust.delta || adjust.reason.trim().length < 5"
                    >Save adjustment</Button
                >
            </form>

            <form class="grid gap-3 rounded-lg border bg-card p-4" novalidate @submit.prevent="submitWriteOff">
                <h2 class="font-semibold">Write off the whole batch</h2>
                <p class="text-sm text-muted-foreground">
                    Removes all {{ batch.quantity_on_hand }} remaining units and takes the batch out of use. This cannot be undone.
                </p>
                <FormField id="writeoff_reason" label="Reason" required :error="writeOff.errors.reason">
                    <template #default="{ id, aria }">
                        <textarea :id="id" v-model="writeOff.reason" v-bind="aria" rows="2" maxlength="255" :class="textareaClass" />
                    </template>
                </FormField>
                <Button
                    type="submit"
                    variant="destructive"
                    class="justify-self-start"
                    :disabled="writeOff.processing || batch.quantity_on_hand < 1 || writeOff.reason.trim().length < 5"
                    >Write off batch</Button
                >
            </form>
        </section>

        <section class="rounded-lg border bg-card">
            <h2 class="px-4 pt-4 font-semibold">Movement ledger</h2>
            <div class="overflow-x-auto p-2">
                <table class="w-full text-sm">
                    <caption class="sr-only">
                        Every stock change for this batch, newest first
                    </caption>
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2">When</th>
                            <th scope="col" class="px-3 py-2">Type</th>
                            <th scope="col" class="px-3 py-2 text-right">Change</th>
                            <th scope="col" class="px-3 py-2 text-right">Balance</th>
                            <th scope="col" class="px-3 py-2">By</th>
                            <th scope="col" class="px-3 py-2">Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="m in ledger.data" :key="m.id" class="border-t">
                            <td class="px-3 py-2">{{ formatDate(m.occurred_at) }} {{ formatTime(m.occurred_at) }}</td>
                            <td class="px-3 py-2">{{ typeLabel[m.type] ?? m.type }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ m.quantity > 0 ? '+' : '' }}{{ m.quantity }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ m.balance_after }}</td>
                            <td class="px-3 py-2">{{ m.by ?? '' }}</td>
                            <td class="px-3 py-2">{{ m.reason ?? '' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <nav v-if="ledger.links.length > 3" class="flex flex-wrap gap-1 p-3" aria-label="Ledger pages">
                <template v-for="(link, i) in ledger.links" :key="i">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        class="rounded border px-3 py-1 text-sm"
                        :class="link.active ? 'bg-primary text-primary-foreground' : ''"
                        ><span v-html="link.label"
                    /></Link>
                </template>
            </nav>
        </section>
    </HmsPage>
</template>
