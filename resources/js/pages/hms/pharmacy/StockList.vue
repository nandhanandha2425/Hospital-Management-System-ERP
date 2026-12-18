<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

type Row = {
    id: number;
    name: string;
    generic_name: string | null;
    strength: string | null;
    form: string | null;
    on_hand: number;
    stocked: boolean;
    low: boolean;
};
type Page = { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };

const props = defineProps<{
    medicines: Page;
    filters: { q: string; low: boolean };
    threshold: number;
    can: { receive: boolean; adjust: boolean };
}>();

const q = ref(props.filters.q);
const low = ref(props.filters.low);

function search() {
    router.get('/pharmacy/stock', { q: q.value || undefined, low: low.value ? 1 : undefined }, { preserveState: true, replace: true });
}
</script>

<template>
    <HmsPage
        title="Pharmacy stock"
        :description="`Unexpired quantity on hand. Flagged low below ${threshold} units.`"
        :breadcrumbs="[
            { title: 'Pharmacy', href: '/dashboards/pharmacy' },
            { title: 'Stock', href: '/pharmacy/stock' },
        ]"
    >
        <template #actions>
            <Button as-child variant="outline"><Link href="/pharmacy/stock/expiry">Expiry report</Link></Button>
            <Button v-if="can.receive" as-child><Link href="/pharmacy/stock/receive">Receive a batch</Link></Button>
        </template>

        <form class="flex flex-wrap items-center gap-3" role="search" @submit.prevent="search">
            <Input
                v-model="q"
                type="search"
                class="w-72"
                maxlength="100"
                aria-label="Search medicines"
                placeholder="Search medicine or generic name"
            />
            <label class="flex items-center gap-2 text-sm">
                <input v-model="low" type="checkbox" class="size-4" @change="search" />
                Low stock only
            </label>
            <Button type="submit" variant="outline">Search</Button>
        </form>

        <div class="overflow-x-auto rounded-lg border bg-card">
            <table class="w-full text-sm">
                <caption class="sr-only">
                    Medicines with unexpired quantity on hand
                </caption>
                <thead class="bg-muted text-left">
                    <tr>
                        <th scope="col" class="px-3 py-2">Medicine</th>
                        <th scope="col" class="px-3 py-2">Strength</th>
                        <th scope="col" class="px-3 py-2">Form</th>
                        <th scope="col" class="px-3 py-2 text-right">On hand (unexpired)</th>
                        <th scope="col" class="px-3 py-2">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!medicines.data.length">
                        <td colspan="5" class="px-3 py-6 text-center text-muted-foreground">No medicines match.</td>
                    </tr>
                    <tr v-for="m in medicines.data" :key="m.id" class="border-t">
                        <th scope="row" class="px-3 py-2 text-left font-medium">
                            {{ m.name }}
                            <span v-if="m.generic_name" class="block text-xs font-normal text-muted-foreground">{{ m.generic_name }}</span>
                        </th>
                        <td class="px-3 py-2">{{ m.strength ?? '' }}</td>
                        <td class="px-3 py-2">{{ m.form ?? '' }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ m.on_hand }}</td>
                        <td class="px-3 py-2">
                            <StatusPill v-if="m.low" tone="warning">Low stock</StatusPill>
                            <StatusPill v-else-if="!m.stocked" tone="neutral">Not stocked</StatusPill>
                            <StatusPill v-else tone="success">In stock</StatusPill>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <nav v-if="medicines.links.length > 3" class="flex flex-wrap gap-1" aria-label="Pages">
            <template v-for="(link, i) in medicines.links" :key="i">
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
