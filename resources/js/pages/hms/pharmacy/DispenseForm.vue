<script setup lang="ts">
import { formatPaise } from '@/components/hms/pharmacyMoney';
import { Button } from '@/components/ui/button';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

type Medicine = { id: number; name: string; strength: string | null; form: string | null };
type Batch = { id: number; batch_no: string; expiry_date: string; near_expiry: boolean; unit_price_paise: number; quantity_on_hand: number };
type Line = {
    id: number;
    medicine_name: string;
    strength: string | null;
    form: string | null;
    medicine: Medicine | null;
    dose: string;
    frequency: string;
    route: string;
    duration_days: number;
    instructions: string | null;
    prescribed: number | null;
    dispensed: number;
    remaining: number | null;
    available: number;
    expired_on_hand: number;
    batches: Batch[];
};
const props = defineProps<{
    prescription: { id: number; patient: { name: string; uhid: string }; doctor: string; blocked_reason: string | null; advice: string | null };
    items: Line[];
    catalogue: Medicine[];
    maxQuantity: number;
}>();
const form = useForm({
    // One key per open form: a repeated click can never dispense twice.
    idempotency_key: crypto.randomUUID(),
    items: props.items.map((item) => ({
        prescription_item_id: item.id,
        medicine_id: item.medicine?.id,
        quantity: 0,
        prescribed_quantity: null as number | null,
    })),
});
const mapping = useForm({ medicine_id: 0 });
const choices = ref<Record<number, number>>({});
function map(id: number) {
    mapping.medicine_id = choices.value[id];
    mapping.post('/pharmacy/prescription-items/' + id + '/map', {
        preserveScroll: true,
        onSuccess: () => {
            const i = props.items.findIndex((line) => line.id === id);
            form.items[i].medicine_id = props.items[i].medicine?.id;
        },
    });
}
</script>
<template>
    <HmsPage
        :title="'Dispense prescription #' + prescription.id"
        :description="prescription.patient.name + ' · ' + prescription.patient.uhid + ' · ' + prescription.doctor"
    >
        <template #actions><Link href="/pharmacy/queue" class="underline">Dispense queue</Link></template>
        <p v-if="prescription.blocked_reason" role="status">{{ prescription.blocked_reason }}</p>
        <p v-if="prescription.advice">Prescriber advice: {{ prescription.advice }}</p>
        <form class="space-y-4" @submit.prevent="form.post('/pharmacy/prescriptions/' + prescription.id + '/dispense')">
            <fieldset
                v-for="(item, i) in items"
                :key="item.id"
                :disabled="!!prescription.blocked_reason || form.processing || mapping.processing"
                class="space-y-2 rounded-lg border bg-card p-4"
            >
                <legend class="px-1 font-semibold">{{ item.medicine_name }} {{ item.strength }} {{ item.form }}</legend>
                <p>{{ item.dose }} · {{ item.frequency }} · {{ item.duration_days }} days · {{ item.route }} {{ item.instructions }}</p>
                <div v-if="!item.medicine" class="flex flex-wrap items-center gap-2">
                    <label
                        >Catalogue medicine
                        <select v-model="choices[item.id]" class="rounded border p-2">
                            <option disabled value="">Choose medicine</option>
                            <option v-for="m in catalogue" :key="m.id" :value="m.id">{{ m.name }} {{ m.strength }} {{ m.form }}</option>
                        </select></label
                    >
                    <Button variant="outline" type="button" :disabled="!choices[item.id]" @click="map(item.id)">Map medicine</Button>
                </div>
                <template v-else>
                    <p>
                        Dispense as <strong>{{ item.medicine.name }} {{ item.medicine.strength }} {{ item.medicine.form }}</strong>
                    </p>
                    <p>
                        Prescribed {{ item.prescribed ?? 'unconfirmed' }} · Already dispensed {{ item.dispensed }} · Remaining
                        {{ item.remaining ?? 'unconfirmed' }}
                    </p>
                    <p>{{ item.available ? item.available + ' unexpired units available' : 'Out of stock' }}</p>
                    <p v-if="item.expired_on_hand">{{ item.expired_on_hand }} expired units excluded.</p>
                    <ul aria-label="Batches in dispensing order">
                        <li v-for="(batch, b) in item.batches" :key="batch.id">
                            {{ b === 0 ? 'First batch' : 'Next batch' }} {{ batch.batch_no }} · {{ batch.quantity_on_hand }} units · Expires
                            {{ batch.expiry_date }} {{ batch.near_expiry ? '(near expiry)' : '' }} · {{ formatPaise(batch.unit_price_paise) }} each
                        </li>
                    </ul>
                    <div class="flex flex-wrap gap-4">
                        <label v-if="item.prescribed === null"
                            >Confirmed prescribed total
                            <input
                                v-model.number="form.items[i].prescribed_quantity"
                                class="w-24 rounded border p-1"
                                type="number"
                                min="1"
                                :max="maxQuantity"
                                :required="form.items[i].quantity > 0"
                        /></label>
                        <label
                            >Units to dispense
                            <input
                                v-model.number="form.items[i].quantity"
                                class="w-24 rounded border p-1"
                                type="number"
                                min="0"
                                :max="Math.min(item.available, item.remaining ?? form.items[i].prescribed_quantity ?? maxQuantity, maxQuantity)"
                                :disabled="!item.available || item.remaining === 0"
                        /></label></div
                ></template>
            </fieldset>
            <ul role="alert">
                <li v-for="(error, key) in { ...form.errors, ...mapping.errors }" :key="key">{{ error }}</li>
            </ul>
            <Button
                type="submit"
                :disabled="!!prescription.blocked_reason || mapping.processing || form.processing || !form.items.some((line) => line.quantity > 0)"
                >Record dispensing</Button
            >
        </form></HmsPage
    >
</template>
