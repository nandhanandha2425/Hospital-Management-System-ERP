<script setup lang="ts">
import ErrorSummary from '@/components/hms/billing/ErrorSummary.vue';
import { formatRupees, paiseToRupeeInput, rupeesToPaise } from '@/components/hms/money';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router } from '@inertiajs/vue3';
import { reactive, ref, watch } from 'vue';

type Row = {
    kind: 'consultation' | 'lab_test' | 'other';
    ref_id: number | null;
    id: number | null;
    name: string;
    label: string | null;
    price_paise: number | null;
    is_active: boolean;
};

const props = defineProps<{ branch_id: number; consultation: Row[]; lab: Row[]; other: Row[]; notice?: string | null }>();

/* One editable draft per row, keyed by kind/ref/id; reset whenever the server sends fresh rows. */
type Draft = { price: string; label: string; is_active: boolean };
const drafts = reactive<Record<string, Draft>>({});
const keyOf = (r: Row) => `${r.kind}:${r.ref_id ?? ''}:${r.id ?? ''}`;
watch(
    () => [props.consultation, props.lab, props.other],
    () => {
        for (const row of [...props.consultation, ...props.lab, ...props.other]) {
            drafts[keyOf(row)] = {
                price: row.price_paise === null ? '' : paiseToRupeeInput(row.price_paise),
                label: row.label ?? '',
                is_active: row.is_active,
            };
        }
    },
    { immediate: true },
);
const busy = ref(false);

function invalid(price: string) {
    return rupeesToPaise(price) === null;
}

function save(row: Row) {
    const d = drafts[keyOf(row)];
    if (invalid(d.price)) return;
    router.put(
        '/billing/prices',
        { kind: row.kind, ref_id: row.ref_id, id: row.id, label: d.label || null, price: d.price, is_active: d.is_active },
        { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) },
    );
}

const extra = reactive({ label: '', price: '' });
function addOther() {
    if (!extra.label.trim() || invalid(extra.price)) return;
    router.put(
        '/billing/prices',
        { kind: 'other', label: extra.label.trim(), price: extra.price, is_active: true },
        {
            preserveScroll: true,
            onSuccess: () => {
                extra.label = '';
                extra.price = '';
            },
        },
    );
}

const sections = [
    { key: 'consultation', title: 'Consultation fees', hint: 'A doctor without a price of their own uses the default fee.' },
    { key: 'lab', title: 'Lab tests', hint: 'A test without a price cannot be billed until one is set.' },
    { key: 'other', title: 'Other charges', hint: 'Presets for charges billing staff add by hand.' },
] as const;
</script>

<template>
    <HmsPage
        title="Price list"
        description="Prices for this branch, in rupees. Changes apply to lines added from now on; issued invoices keep their prices."
        :notice="notice"
        :breadcrumbs="[{ title: 'Price list', href: '/billing/prices' }]"
    >
        <ErrorSummary />

        <section v-for="section in sections" :key="section.key" :aria-labelledby="`${section.key}-heading`" class="rounded-lg border bg-card p-4">
            <h2 :id="`${section.key}-heading`" class="font-semibold">{{ section.title }}</h2>
            <p class="text-sm text-muted-foreground">{{ section.hint }}</p>
            <div class="mt-2 overflow-x-auto">
                <table class="w-full text-sm">
                    <caption class="sr-only">
                        {{
                            section.title
                        }}
                    </caption>
                    <thead class="text-left">
                        <tr>
                            <th scope="col" class="px-2 py-1">Item</th>
                            <th scope="col" class="px-2 py-1">Current</th>
                            <th scope="col" class="px-2 py-1">New price (Rs)</th>
                            <th scope="col" class="px-2 py-1">Active</th>
                            <th scope="col" class="px-2 py-1"><span class="sr-only">Save</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!props[section.key].length">
                            <td colspan="5" class="px-2 py-3 text-muted-foreground">Nothing here yet.</td>
                        </tr>
                        <tr v-for="row in props[section.key]" :key="keyOf(row)" class="border-t">
                            <th scope="row" class="px-2 py-1 text-left font-normal">{{ row.name }}</th>
                            <td class="px-2 py-1 tabular-nums">{{ row.price_paise === null ? 'Not set' : formatRupees(row.price_paise) }}</td>
                            <td class="px-2 py-1">
                                <Input
                                    v-model="drafts[keyOf(row)].price"
                                    class="w-32"
                                    inputmode="decimal"
                                    :aria-label="`New price for ${row.name}, in rupees`"
                                    :aria-invalid="drafts[keyOf(row)].price !== '' && invalid(drafts[keyOf(row)].price) ? true : undefined"
                                    @keydown.enter.prevent="save(row)"
                                />
                            </td>
                            <td class="px-2 py-1">
                                <input v-model="drafts[keyOf(row)].is_active" type="checkbox" class="size-4" :aria-label="`${row.name} active`" />
                            </td>
                            <td class="px-2 py-1 text-right">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    :disabled="busy || invalid(drafts[keyOf(row)].price)"
                                    :aria-label="`Save price for ${row.name}`"
                                    @click="save(row)"
                                >
                                    Save
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <form v-if="section.key === 'other'" class="mt-3 flex flex-wrap items-end gap-3" @submit.prevent="addOther">
                <div class="grid gap-1">
                    <label for="other-label" class="text-sm font-medium">New charge name</label>
                    <Input id="other-label" v-model="extra.label" class="w-64" maxlength="150" />
                </div>
                <div class="grid gap-1">
                    <label for="other-price" class="text-sm font-medium">Price (Rs)</label>
                    <Input id="other-price" v-model="extra.price" class="w-32" inputmode="decimal" />
                </div>
                <Button type="submit" variant="outline" :disabled="!extra.label.trim() || invalid(extra.price)">Add charge</Button>
            </form>
        </section>
    </HmsPage>
</template>
