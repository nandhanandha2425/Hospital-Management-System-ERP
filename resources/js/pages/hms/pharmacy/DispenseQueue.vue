<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

type Row = { id: number; uhid: string; token_no: number | null; age: string; sex: string; doctor: string; item_count: number; status: string };
const props = defineProps<{ prescriptions: Row[]; search: string }>();
const q = ref(props.search);
</script>
<template>
    <HmsPage title="Dispense queue" description="Active prescriptions awaiting medicines, oldest first.">
        <form role="search" class="flex gap-2" @submit.prevent="router.get('/pharmacy/queue', { q })">
            <Input
                v-model="q"
                class="max-w-sm"
                type="search"
                maxlength="30"
                aria-label="UHID or token number"
                placeholder="UHID or token number"
            /><Button type="submit">Search</Button>
        </form>
        <p v-if="!prescriptions.length">No prescriptions waiting for this search.</p>
        <article v-for="row in prescriptions" :key="row.id" class="flex flex-wrap justify-between gap-4 rounded-lg border bg-card p-4">
            <div>
                <h2 class="font-semibold">{{ row.uhid }} · Token {{ row.token_no ?? '—' }}</h2>
                <p>{{ row.age }} · {{ row.sex }} · {{ row.doctor }}</p>
                <p>{{ row.item_count }} prescription lines · {{ row.status === 'partial' ? 'Partially dispensed' : 'Awaiting first dispensing' }}</p>
            </div>
            <Button as-child variant="outline"
                ><Link :href="'/pharmacy/prescriptions/' + row.id">Open prescription #{{ row.id }}</Link></Button
            >
        </article>
    </HmsPage>
</template>
