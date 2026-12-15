<script setup lang="ts">
import { formatTime, formatWait, sexLabel } from '@/components/hms/format';
import { useAction } from '@/components/hms/useAction';
import VitalsEntryForm from '@/components/hms/VitalsEntryForm.vue';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import type { VitalsPayload, VitalsQueueEntry, VitalsQueueProps } from '@/types/hms';
import { CheckCircle2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

const props = defineProps<VitalsQueueProps>();

const { notice, busy, post } = useAction();

const clone = (v: VitalsQueueEntry[]) => JSON.parse(JSON.stringify(v)) as VitalsQueueEntry[];
const entries = ref<VitalsQueueEntry[]>(clone(props.queue));
const selectedId = ref<string | null>(entries.value[0]?.encounter_id ?? null);
const lastSaved = ref<string | null>(null);

watch(
    () => props.queue,
    (v) => {
        entries.value = clone(v);
        if (!entries.value.some((e) => e.encounter_id === selectedId.value)) selectedId.value = entries.value[0]?.encounter_id ?? null;
    },
);

const selected = computed(() => entries.value.find((e) => e.encounter_id === selectedId.value) ?? null);

function save(payload: VitalsPayload) {
    const who = selected.value;
    post(props.endpoints?.save_vitals, payload as unknown as Record<string, unknown>, 'Save vitals', () => remove(payload.encounter_id), {
        onSuccess: () => {
            lastSaved.value = who ? `Vitals saved for token ${who.token}.` : 'Vitals saved.';
        },
    });
    if (!props.endpoints && who) lastSaved.value = `Vitals saved for token ${who.token} (preview only).`;
}

function remove(encounterId: string) {
    const idx = entries.value.findIndex((e) => e.encounter_id === encounterId);
    if (idx < 0) return;
    entries.value.splice(idx, 1);
    selectedId.value = entries.value[Math.min(idx, entries.value.length - 1)]?.encounter_id ?? null;
}
</script>

<template>
    <HmsPage title="Vitals queue" description="Patients who have checked in and are waiting for vitals." :breadcrumbs="breadcrumbs" :notice="notice">
        <p
            v-if="lastSaved"
            role="status"
            class="flex items-center gap-2 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100"
        >
            <CheckCircle2 class="size-4" aria-hidden="true" />
            {{ lastSaved }}
        </p>

        <div class="grid items-start gap-4 md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
            <section aria-labelledby="waiting-heading">
                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle id="waiting-heading" class="text-lg">Waiting for vitals</CardTitle>
                        <CardDescription
                            >{{ entries.length }} {{ entries.length === 1 ? 'patient' : 'patients' }}, longest wait first.</CardDescription
                        >
                    </CardHeader>
                    <CardContent>
                        <p v-if="!entries.length" class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">
                            Nobody is waiting for vitals.
                        </p>
                        <ul v-else class="grid gap-2">
                            <li v-for="e in entries" :key="e.encounter_id">
                                <button
                                    type="button"
                                    :aria-current="e.encounter_id === selectedId ? 'true' : undefined"
                                    class="grid min-h-11 w-full gap-1 rounded-lg border bg-background p-3 text-left transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                    :class="e.encounter_id === selectedId ? 'border-primary bg-accent ring-1 ring-primary' : ''"
                                    @click="selectedId = e.encounter_id"
                                >
                                    <span class="flex items-center justify-between gap-2">
                                        <span class="font-semibold">{{ e.patient.full_name }}</span>
                                        <span class="rounded-md border bg-muted px-2 py-0.5 font-mono text-sm font-bold">{{ e.token }}</span>
                                    </span>
                                    <span class="text-sm text-muted-foreground">
                                        {{ sexLabel[e.patient.sex] }} · {{ e.patient.age_label }} ·
                                        <span class="font-mono">{{ e.patient.uhid }}</span>
                                    </span>
                                    <span class="text-xs text-muted-foreground">
                                        For {{ e.doctor_name }} · arrived {{ formatTime(e.arrived_at) }} · waiting {{ formatWait(e.waiting_minutes) }}
                                    </span>
                                    <span v-if="e.encounter_id === selectedId" class="text-xs font-semibold">Selected for entry</span>
                                </button>
                            </li>
                        </ul>
                    </CardContent>
                </Card>
            </section>

            <section aria-labelledby="entry-heading">
                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle id="entry-heading" class="text-lg">Quick vitals entry</CardTitle>
                        <CardDescription v-if="selected">
                            {{ selected.patient.full_name }} · {{ selected.patient.age_label }} · token {{ selected.token }}. Leave a field blank if
                            it was not measured.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <VitalsEntryForm v-if="selected" :encounter-id="selected.encounter_id" :busy="busy" @submit="save" />
                        <p v-else class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">
                            Select a patient from the list to enter vitals.
                        </p>
                    </CardContent>
                </Card>
            </section>
        </div>
    </HmsPage>
</template>
