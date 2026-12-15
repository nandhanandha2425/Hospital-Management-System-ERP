<script setup lang="ts">
import FormField from '@/components/hms/FormField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Check, UserRound } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { getJson } from './api';
import type { PatientOption } from './types';

/**
 * Patient picker over GET {endpoint}?q= (minimum 3 characters, debounced). The query is typed by staff and sent as is;
 * nothing is logged. Results show masked mobile numbers only (the server masks them).
 */
const props = defineProps<{
    endpoint: string;
    modelValue: PatientOption | null;
    error?: string | null;
    /** Locks the choice (rescheduling keeps the same patient). */
    locked?: boolean;
}>();

const emit = defineEmits<{ (e: 'update:modelValue', value: PatientOption | null): void }>();

const query = ref('');
const results = ref<PatientOption[]>([]);
const searched = ref(false);
const loading = ref(false);
const failed = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
let controller: AbortController | undefined;

const tooShort = computed(() => query.value.trim().length > 0 && query.value.trim().length < 3);

function onInput() {
    clearTimeout(timer);
    controller?.abort();
    searched.value = false;
    failed.value = false;

    if (query.value.trim().length < 3) {
        results.value = [];
        loading.value = false;
        return;
    }

    loading.value = true;
    timer = setTimeout(search, 300);
}

watch(query, onInput);

async function search() {
    controller = new AbortController();
    try {
        const body = await getJson<PatientOption[] | { data?: PatientOption[]; results?: PatientOption[] }>(
            props.endpoint,
            { q: query.value.trim() },
            controller.signal,
        );
        results.value = Array.isArray(body) ? body : (body.data ?? body.results ?? []);
        searched.value = true;
        loading.value = false;
    } catch (e) {
        if ((e as Error).name === 'AbortError') return;
        failed.value = true;
        loading.value = false;
    }
}

function choose(patient: PatientOption) {
    emit('update:modelValue', patient);
    query.value = '';
    results.value = [];
    searched.value = false;
}

function describe(p: PatientOption): string {
    return [p.uhid, p.gender, p.age !== null && p.age !== undefined && p.age !== '' ? `${p.age}` : null, p.mobile_masked].filter(Boolean).join(' · ');
}

onBeforeUnmount(() => {
    clearTimeout(timer);
    controller?.abort();
});
</script>

<template>
    <div>
        <div v-if="modelValue" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-muted/40 p-3">
            <div class="flex min-w-0 items-center gap-3">
                <UserRound class="size-5 shrink-0 text-muted-foreground" aria-hidden="true" />
                <div class="min-w-0">
                    <p class="truncate font-medium">{{ modelValue.name }}</p>
                    <p class="text-xs text-muted-foreground">{{ describe(modelValue) }}</p>
                </div>
            </div>
            <Button v-if="!locked" type="button" variant="outline" class="h-10" @click="emit('update:modelValue', null)">Change patient</Button>
            <p v-if="error" class="w-full text-sm font-medium text-destructive" role="alert">{{ error }}</p>
        </div>

        <div v-else class="grid gap-2">
            <FormField
                id="patient-search"
                label="Find patient"
                required
                hint="Type at least 3 characters of the name, UHID or mobile number."
                :error="error ?? (tooShort ? 'Type at least 3 characters.' : null)"
            >
                <template #default="{ id, aria }">
                    <Input :id="id" v-model="query" v-bind="aria" type="search" autocomplete="off" class="h-11 text-base" />
                </template>
            </FormField>

            <p class="text-sm text-muted-foreground" role="status" aria-live="polite">
                <template v-if="loading">Searching...</template>
                <template v-else-if="failed">The search failed. Try again.</template>
                <template v-else-if="searched">{{ results.length }} {{ results.length === 1 ? 'patient' : 'patients' }} found.</template>
            </p>

            <ul v-if="results.length" class="grid gap-2" aria-label="Matching patients">
                <li v-for="p in results" :key="String(p.id)">
                    <button
                        type="button"
                        class="flex min-h-11 w-full items-center justify-between gap-3 rounded-lg border bg-card p-3 text-left hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        @click="choose(p)"
                    >
                        <span class="min-w-0">
                            <span class="block truncate font-medium">{{ p.name }}</span>
                            <span class="block text-xs text-muted-foreground">{{ describe(p) }}</span>
                        </span>
                        <span class="inline-flex shrink-0 items-center gap-1 text-sm font-medium"
                            ><Check class="size-4" aria-hidden="true" />Select</span
                        >
                    </button>
                </li>
            </ul>
        </div>
    </div>
</template>
