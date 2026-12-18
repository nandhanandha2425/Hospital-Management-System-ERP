<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';

const props = defineProps<{ encounterId: string; editable: boolean }>();
type Item = {
    medicine_id: number | null;
    medicine_name: string;
    strength: string | null;
    form: string | null;
    dose: string;
    frequency: string;
    duration_days: number;
    route: string;
    instructions: string | null;
};
type Prescription = { id: number; status: string; signed_at: string | null; advice: string | null; items: Item[] };
type Medicine = { id: number; name: string; strength: string | null; form: string | null };
const blank = (): Item => ({
    medicine_id: null,
    medicine_name: '',
    strength: '',
    form: '',
    dose: '',
    frequency: '',
    duration_days: 1,
    route: 'oral',
    instructions: '',
});
const prescriptions = ref<Prescription[]>([]);
const items = ref<Item[]>([blank()]);
const advice = ref('');
const editing = ref<number | null>(null);
const error = ref('');
const busy = ref(false);
const suggestions = ref<Medicine[]>([]);
const searchIndex = ref<number | null>(null);
const reasons = ref<Record<number, string>>({});
const page = usePage<{ auth: { permissions: string[] } }>();
const canCancel = () => page.props.auth.permissions.includes('prescriptions.cancel');
const csrf = () => decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
async function request(url: string, method = 'GET', body?: unknown) {
    const response = await fetch(url, {
        method,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrf() },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    if (!response.ok) {
        const data = await response.json().catch(() => ({}));
        throw new Error(
            Object.values(data.errors ?? {})
                .flat()
                .join(' ') ||
                data.message ||
                'Request failed.',
        );
    }
    return response.json();
}
async function load() {
    try {
        prescriptions.value = (await request(`/encounters/${props.encounterId}/prescriptions`)).prescriptions;
    } catch (e) {
        error.value = String(e);
    }
}
async function search(index: number) {
    const item = items.value[index];
    item.medicine_id = null;
    searchIndex.value = index;
    if (!item.medicine_name.trim()) {
        suggestions.value = [];
        return;
    }
    try {
        suggestions.value = (await request(`/medicines/search?q=${encodeURIComponent(item.medicine_name)}`)).medicines;
    } catch {
        suggestions.value = [];
    }
}
function select(index: number, medicine: Medicine) {
    Object.assign(items.value[index], { medicine_id: medicine.id, medicine_name: medicine.name, strength: medicine.strength, form: medicine.form });
    suggestions.value = [];
}
function edit(p: Prescription) {
    editing.value = p.id;
    advice.value = p.advice ?? '';
    items.value = p.items.map(({ medicine_id, medicine_name, strength, form, dose, frequency, duration_days, route, instructions }) => ({
        medicine_id,
        medicine_name,
        strength,
        form,
        dose,
        frequency,
        duration_days,
        route,
        instructions,
    }));
}
function reset() {
    editing.value = null;
    advice.value = '';
    items.value = [blank()];
}
async function save() {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        await request(
            editing.value ? `/prescriptions/${editing.value}` : `/encounters/${props.encounterId}/prescriptions`,
            editing.value ? 'PUT' : 'POST',
            { items: items.value, advice: advice.value },
        );
        reset();
        await load();
    } catch (e) {
        error.value = String(e);
    } finally {
        busy.value = false;
    }
}
async function sign(id: number) {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        await request(`/prescriptions/${id}/sign`, 'POST');
        await load();
    } catch (e) {
        error.value = String(e);
    } finally {
        busy.value = false;
    }
}
async function cancel(id: number) {
    error.value = '';
    try {
        await request(`/prescriptions/${id}/cancel`, 'POST', { reason: reasons.value[id] });
        await load();
    } catch (e) {
        error.value = String(e);
    }
}
onMounted(load);
</script>

<template>
    <section class="grid gap-4 rounded-xl border bg-card p-4" aria-labelledby="prescriptions-heading">
        <h2 id="prescriptions-heading" class="text-lg font-semibold">Prescriptions</h2>
        <p v-if="error" role="alert" class="text-destructive">{{ error }}</p>
        <p v-if="!prescriptions.length" class="text-muted-foreground">No prescriptions yet.</p>
        <article v-for="p in prescriptions" :key="p.id" class="grid gap-2 rounded border p-3">
            <div class="flex gap-3">
                <strong>{{
                    p.status === 'cancelled' ? 'Cancelled' : p.signed_at ? 'Signed: ready for the pharmacy' : 'Draft: not sent to the pharmacy yet'
                }}</strong
                ><a class="underline" :href="`/prescriptions/${p.id}/print`" target="_blank" rel="noopener">Print</a
                ><button v-if="editable && p.status === 'active' && !p.signed_at" type="button" class="underline" @click="edit(p)">Edit</button
                ><button
                    v-if="editable && p.status === 'active' && !p.signed_at"
                    type="button"
                    class="rounded bg-primary px-3 text-primary-foreground"
                    :disabled="busy"
                    @click="sign(p.id)"
                >
                    Sign prescription
                </button>
            </div>
            <ul class="list-inside list-disc">
                <li v-for="(item, i) in p.items" :key="i">
                    {{ item.medicine_name }} {{ item.strength }} {{ item.form }} — {{ item.dose }}, {{ item.frequency }},
                    {{ item.duration_days }} days, {{ item.route }} {{ item.instructions }}
                </li>
            </ul>
            <p v-if="p.advice">{{ p.advice }}</p>
            <form v-if="canCancel() && p.status === 'active'" class="flex flex-wrap gap-2" @submit.prevent="cancel(p.id)">
                <label :for="`cancel-${p.id}`">Cancellation reason</label
                ><input :id="`cancel-${p.id}`" v-model="reasons[p.id]" required maxlength="255" class="rounded border p-1" /><button
                    class="rounded border px-3"
                    type="submit"
                >
                    Cancel prescription
                </button>
            </form>
        </article>
        <form v-if="editable" class="grid gap-3" @submit.prevent="save">
            <h3 class="font-semibold">{{ editing ? 'Edit prescription' : 'New prescription' }}</h3>
            <fieldset v-for="(item, index) in items" :key="index" class="grid gap-2 rounded border p-3 sm:grid-cols-2">
                <legend>Medicine {{ index + 1 }}</legend>
                <label
                    >Medicine name
                    <input
                        v-model="item.medicine_name"
                        required
                        maxlength="150"
                        class="block w-full rounded border p-2"
                        autocomplete="off"
                        @input="search(index)"
                /></label>
                <ul v-if="searchIndex === index && suggestions.length" class="rounded border">
                    <li v-for="m in suggestions" :key="m.id">
                        <button type="button" class="w-full p-2 text-left" @click="select(index, m)">
                            {{ m.name }} {{ m.strength }} {{ m.form }}
                        </button>
                    </li>
                </ul>
                <label>Strength <input v-model="item.strength" maxlength="50" class="block w-full rounded border p-2" /></label
                ><label>Form <input v-model="item.form" maxlength="30" class="block w-full rounded border p-2" /></label>
                <label>Dose <input v-model="item.dose" required maxlength="50" class="block w-full rounded border p-2" /></label
                ><label>Frequency <input v-model="item.frequency" required maxlength="50" class="block w-full rounded border p-2" /></label>
                <label
                    >Duration (days)
                    <input
                        v-model.number="item.duration_days"
                        type="number"
                        min="1"
                        max="365"
                        required
                        class="block w-full rounded border p-2" /></label
                ><label>Route <input v-model="item.route" required maxlength="30" class="block w-full rounded border p-2" /></label
                ><label>Instructions <input v-model="item.instructions" maxlength="255" class="block w-full rounded border p-2" /></label>
                <button v-if="items.length > 1" type="button" class="underline" @click="items.splice(index, 1)">
                    Remove medicine {{ index + 1 }}
                </button>
            </fieldset>
            <button v-if="items.length < 20" type="button" class="justify-self-start underline" @click="items.push(blank())">Add medicine</button>
            <label>Advice <textarea v-model="advice" maxlength="500" class="block w-full rounded border p-2" /></label>
            <div class="flex gap-3">
                <button type="submit" class="rounded border px-4 py-2" :disabled="busy">Save prescription</button
                ><button v-if="editing" type="button" class="underline" @click="reset">Discard edits</button>
            </div>
        </form>
    </section>
</template>
