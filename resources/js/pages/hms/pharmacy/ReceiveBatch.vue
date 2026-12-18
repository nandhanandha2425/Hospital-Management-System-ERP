<script setup lang="ts">
import FormField from '@/components/hms/FormField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

type Medicine = { id: number; name: string; generic_name: string | null; strength: string | null; form: string | null };

defineProps<{ today: string }>();

const form = useForm({ medicine_id: null as number | null, batch_no: '', expiry_date: '', unit_price: '', quantity: '', supplier_name: '' });
const query = ref('');
const picked = ref<Medicine | null>(null);
const options = ref<Medicine[]>([]);
const searchError = ref('');
let timer: ReturnType<typeof setTimeout> | undefined;

function typed() {
    picked.value = null;
    form.medicine_id = null;
    clearTimeout(timer);
    if (query.value.trim().length < 2) {
        options.value = [];
        return;
    }
    timer = setTimeout(async () => {
        try {
            const response = await fetch('/pharmacy/stock/medicines?q=' + encodeURIComponent(query.value.trim()), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error('search');
            options.value = await response.json();
            searchError.value = '';
        } catch {
            searchError.value = 'Could not search medicines. Try again.';
        }
    }, 250);
}

function pick(medicine: Medicine) {
    picked.value = medicine;
    form.medicine_id = medicine.id;
    query.value = [medicine.name, medicine.strength, medicine.form].filter(Boolean).join(' ');
    options.value = [];
}

function submit() {
    form.post('/pharmacy/stock/receive');
}
</script>

<template>
    <HmsPage
        title="Receive a batch"
        description="Add a delivered batch to stock. The price is the selling price per unit in rupees."
        :breadcrumbs="[
            { title: 'Pharmacy', href: '/dashboards/pharmacy' },
            { title: 'Stock', href: '/pharmacy/stock' },
            { title: 'Receive', href: '/pharmacy/stock/receive' },
        ]"
    >
        <form class="grid max-w-xl gap-4 rounded-lg border bg-card p-4" novalidate @submit.prevent="submit">
            <FormField
                id="medicine"
                label="Medicine"
                required
                :error="form.errors.medicine_id ?? searchError"
                hint="Type at least 2 letters, then pick one."
            >
                <template #default="{ id, aria }">
                    <Input
                        :id="id"
                        v-model="query"
                        v-bind="aria"
                        autocomplete="off"
                        role="combobox"
                        :aria-expanded="options.length > 0"
                        @input="typed"
                    />
                    <ul
                        v-if="options.length"
                        class="max-h-56 overflow-auto rounded-md border bg-popover text-sm shadow"
                        role="listbox"
                        aria-label="Matching medicines"
                    >
                        <li v-for="m in options" :key="m.id" role="option" :aria-selected="picked?.id === m.id">
                            <button type="button" class="w-full px-3 py-2 text-left hover:bg-accent" @click="pick(m)">
                                {{ m.name }}
                                <span class="text-muted-foreground">{{ [m.strength, m.form].filter(Boolean).join(' · ') }}</span>
                            </button>
                        </li>
                    </ul>
                </template>
            </FormField>

            <FormField id="batch_no" label="Batch number" required :error="form.errors.batch_no">
                <template #default="{ id, aria }"><Input :id="id" v-model="form.batch_no" v-bind="aria" maxlength="50" /></template>
            </FormField>

            <FormField id="expiry_date" label="Expiry date" required :error="form.errors.expiry_date" :hint="`Must be after ${today}.`">
                <template #default="{ id, aria }"><Input :id="id" v-model="form.expiry_date" v-bind="aria" type="date" :min="today" /></template>
            </FormField>

            <FormField
                id="unit_price"
                label="Unit price (Rs)"
                required
                :error="form.errors.unit_price"
                hint="Rupees, up to 2 decimals, for example 12.50."
            >
                <template #default="{ id, aria }"
                    ><Input :id="id" v-model="form.unit_price" v-bind="aria" inputmode="decimal" autocomplete="off"
                /></template>
            </FormField>

            <FormField id="quantity" label="Quantity received" required :error="form.errors.quantity">
                <template #default="{ id, aria }"><Input :id="id" v-model="form.quantity" v-bind="aria" type="number" min="1" step="1" /></template>
            </FormField>

            <FormField id="supplier_name" label="Supplier" :error="form.errors.supplier_name">
                <template #default="{ id, aria }"><Input :id="id" v-model="form.supplier_name" v-bind="aria" maxlength="150" /></template>
            </FormField>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing || !form.medicine_id">Receive batch</Button>
            </div>
        </form>
    </HmsPage>
</template>
