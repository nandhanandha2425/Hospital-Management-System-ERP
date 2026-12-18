<script setup lang="ts">
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { formatDate } from '@/components/hms/format';
import { formatPaise } from '@/components/hms/pharmacyMoney';
import { Button } from '@/components/ui/button';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

type Row = {
    id: number;
    medicine: string | null;
    strength: string | null;
    batch_no: string;
    expiry_date: string;
    days_left: number;
    quantity_on_hand: number;
    unit_price_paise: number;
    is_active: boolean;
};

const props = defineProps<{
    today: string;
    expired: Row[];
    within30: Row[];
    within60: Row[];
    within90: Row[];
    canWriteOff: boolean;
    notice: string | null;
}>();

const sections = [
    { key: 'expired', label: 'Already expired, still holding stock', tone: 'danger' as const },
    { key: 'within30', label: 'Expiring within 30 days', tone: 'warning' as const },
    { key: 'within60', label: 'Expiring in 31 to 60 days', tone: 'neutral' as const },
    { key: 'within90', label: 'Expiring in 61 to 90 days', tone: 'neutral' as const },
];

const target = ref<Row | null>(null);
const open = ref(false);
function ask(row: Row) {
    target.value = row;
    open.value = true;
}
function writeOff(reason: string) {
    if (!target.value) return;
    router.post(`/pharmacy/stock/batches/${target.value.id}/write-off`, { reason, return: 'expiry' }, { preserveScroll: true });
}
const rows = (key: string): Row[] => (props as unknown as Record<string, Row[]>)[key];
</script>

<template>
    <HmsPage
        title="Expiry report"
        :description="`Batches with stock, as of ${formatDate(today)}. A batch expiring today counts as expired.`"
        :notice="notice"
        :breadcrumbs="[
            { title: 'Pharmacy', href: '/dashboards/pharmacy' },
            { title: 'Expiry report', href: '/pharmacy/stock/expiry' },
        ]"
    >
        <template #actions>
            <Button as-child variant="outline"><Link href="/pharmacy/stock">Back to stock</Link></Button>
        </template>

        <section v-for="s in sections" :key="s.key" class="rounded-lg border bg-card p-4">
            <h2 class="font-semibold">
                {{ s.label }} <StatusPill :tone="rows(s.key).length ? s.tone : 'neutral'">{{ rows(s.key).length }}</StatusPill>
            </h2>
            <p v-if="!rows(s.key).length" class="mt-2 text-sm text-muted-foreground">Nothing here.</p>
            <div v-else class="mt-2 overflow-x-auto">
                <table class="w-full text-sm">
                    <caption class="sr-only">
                        {{
                            s.label
                        }}
                    </caption>
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2">Medicine</th>
                            <th scope="col" class="px-3 py-2">Batch</th>
                            <th scope="col" class="px-3 py-2">Expiry</th>
                            <th scope="col" class="px-3 py-2 text-right">On hand</th>
                            <th scope="col" class="px-3 py-2 text-right">Unit price</th>
                            <th scope="col" class="px-3 py-2"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows(s.key)" :key="r.id" class="border-t">
                            <th scope="row" class="px-3 py-2 text-left font-medium">{{ r.medicine }} {{ r.strength }}</th>
                            <td class="px-3 py-2">
                                <Link :href="`/pharmacy/stock/batches/${r.id}`" class="underline">{{ r.batch_no }}</Link>
                            </td>
                            <td class="px-3 py-2">
                                {{ formatDate(r.expiry_date) }}
                                <span class="text-muted-foreground">({{ r.days_left <= 0 ? 'expired' : r.days_left + ' days' }})</span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ r.quantity_on_hand }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ formatPaise(r.unit_price_paise) }}</td>
                            <td class="px-3 py-2 text-right">
                                <Button v-if="canWriteOff" size="sm" variant="outline" @click="ask(r)">Write off</Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <ReasonDialog
            v-model:open="open"
            title="Write off this batch"
            :description="`Removes all ${target?.quantity_on_hand ?? 0} remaining units of batch ${target?.batch_no ?? ''} and takes it out of use.`"
            confirm-label="Write off"
            destructive
            :min-length="5"
            :suggestions="['Expired', 'Damaged', 'Recalled by supplier']"
            @confirm="writeOff"
        />
    </HmsPage>
</template>
