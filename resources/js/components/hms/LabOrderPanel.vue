<script setup lang="ts">
import { jsonRequest } from '@/components/hms/consultation/api';
import StatusPill from '@/components/hms/StatusPill.vue';
import { selectClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { computed, ref, watch } from 'vue';
const props = defineProps<{ encounterId: string; editable: boolean }>();
type Test = { id: number; name: string; code: string };
type Item = { id: number; test_name: string; test_code: string; status: string; accession_no: string | null; specimen: string | null };
type Order = { id: number; status: string; priority: string; clinical_note?: string; items: Item[] };
const base = computed(() => '/encounters/' + encodeURIComponent(props.encounterId) + '/lab');
const orders = ref<Order[]>([]),
    selected = ref<Test[]>([]),
    matches = ref<Test[]>([]);
const canCancel = ref(false),
    query = ref(''),
    priority = ref('routine'),
    note = ref(''),
    notice = ref(''),
    busy = ref(false),
    reasons = ref<Record<number, string>>({});
async function load() {
    const url = base.value;
    try {
        const response = await fetch(url + '/orders', { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (base.value === url) {
            orders.value = data.orders;
            canCancel.value = data.can_cancel;
        }
    } catch {
        if (base.value === url) notice.value = 'Could not load lab orders.';
    }
}
watch(
    base,
    () => {
        orders.value = [];
        selected.value = [];
        matches.value = [];
        canCancel.value = false;
        query.value = '';
        priority.value = 'routine';
        note.value = '';
        notice.value = '';
        reasons.value = {};
        void load();
    },
    { immediate: true },
);
watch([query, base, () => props.editable], ([term, url, editable], _, cleanup) => {
    matches.value = [];
    if (!term.trim() || !editable) return;
    const controller = new AbortController();
    const timer = setTimeout(async () => {
        try {
            const response = await fetch(url + '/tests?q=' + encodeURIComponent(term.trim()), {
                signal: controller.signal,
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (!controller.signal.aborted) matches.value = data;
        } catch {
            if (!controller.signal.aborted) notice.value = 'Test search failed.';
        }
    }, 200);
    cleanup(() => {
        clearTimeout(timer);
        controller.abort();
    });
});
async function submit(item?: Item) {
    if (busy.value) return;
    const url = base.value;
    busy.value = true;
    notice.value = '';
    try {
        const result = await jsonRequest(
            'POST',
            item ? '/lab/items/' + item.id + '/cancel' : url + '/orders',
            item
                ? { reason: reasons.value[item.id] }
                : { test_ids: selected.value.map((t) => t.id), priority: priority.value, clinical_note: note.value },
        );
        if (base.value !== url) return;
        if (!result.ok) {
            notice.value = result.data?.message ?? 'Could not save the change.';
            return;
        }
        if (item) delete reasons.value[item.id];
        else {
            selected.value = [];
            query.value = '';
            priority.value = 'routine';
            note.value = '';
        }
        notice.value = item ? 'Item cancelled.' : 'Order placed.';
        await load();
    } catch {
        if (base.value === url) notice.value = 'Connection failed. Reload orders to check the change.';
    } finally {
        busy.value = false;
    }
}
</script>
<template>
    <section class="space-y-4 rounded-lg border bg-card p-4">
        <h2 class="text-lg font-semibold">Lab orders</h2>
        <p v-if="notice" role="status">{{ notice }}</p>
        <form v-if="editable" class="space-y-3" @submit.prevent="submit()">
            <label class="block">Find a test<Input v-model="query" maxlength="100" placeholder="Search by name or code" /></label>
            <ul v-if="matches.length" class="rounded border">
                <li v-for="test in matches" :key="test.id">
                    <Button
                        type="button"
                        variant="ghost"
                        class="h-11 w-full justify-start"
                        :disabled="selected.some((t) => t.id === test.id) || selected.length >= 30"
                        @click="
                            selected.push(test);
                            query = '';
                        "
                        >{{ test.code }} · {{ test.name }}</Button
                    >
                </li>
            </ul>
            <ul>
                <li v-for="test in selected" :key="test.id">
                    {{ test.name }}
                    <Button type="button" variant="ghost" class="h-10" @click="selected = selected.filter((t) => t.id !== test.id)">Remove</Button>
                </li>
            </ul>
            <label class="block"
                >Priority<select v-model="priority" :class="selectClass">
                    <option value="routine">Routine</option>
                    <option value="urgent">Urgent</option>
                </select></label
            >
            <label class="block">Clinical note (optional)<Input v-model="note" maxlength="255" /></label>
            <Button type="submit" :disabled="busy || !selected.length">Place order</Button>
        </form>
        <p v-if="!orders.length" class="text-sm text-muted-foreground">No orders listed.</p>
        <article v-for="order in orders" :key="order.id" class="border-t pt-3">
            <h3 class="font-medium">Order #{{ order.id }} · {{ order.priority }} · {{ order.status }}</h3>
            <p v-if="order.clinical_note">{{ order.clinical_note }}</p>
            <div v-for="item in order.items" :key="item.id" class="mt-2 flex flex-wrap items-center gap-2">
                <span>{{ item.test_code }} · {{ item.test_name }} · {{ item.specimen }}</span
                ><StatusPill>{{ item.status }}</StatusPill
                ><span v-if="item.accession_no" class="font-mono">{{ item.accession_no }}</span>
                <template v-if="canCancel && item.status === 'ordered'"
                    ><Input
                        v-model="reasons[item.id]"
                        class="w-52"
                        maxlength="255"
                        :aria-label="'Cancellation reason for ' + item.test_name"
                        placeholder="Cancellation reason"
                    /><Button variant="outline" :disabled="busy || !reasons[item.id]?.trim()" @click="submit(item)">Cancel item</Button></template
                >
            </div>
        </article>
    </section>
</template>
