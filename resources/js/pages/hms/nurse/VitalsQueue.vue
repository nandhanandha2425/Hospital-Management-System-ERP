<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import VitalsSummary from '@/components/hms/VitalsSummary.vue';
import VitalsForm from '@/components/hms/consultation/VitalsForm.vue';
import type { VitalsQueueEntryEx, VitalsQueuePageProps, VitalsRecordEx } from '@/components/hms/consultation/types';
import { formatTime, formatWait, sexLabel } from '@/components/hms/format';
import { touchButton } from '@/components/hms/styles';
import type { VitalKey } from '@/components/hms/vitals';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router } from '@inertiajs/vue3';
import { CheckCircle2, PencilLine } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

const props = defineProps<VitalsQueuePageProps>();

const clone = (v: VitalsQueueEntryEx[]) => JSON.parse(JSON.stringify(v)) as VitalsQueueEntryEx[];
const entries = ref<VitalsQueueEntryEx[]>(clone(props.queue));
const selectedId = ref<string | null>(entries.value.find((e) => !e.vitals)?.encounter_id ?? entries.value[0]?.encounter_id ?? null);
const correcting = ref(false);
const busy = ref(false);
const lastSaved = ref<string | null>(null);
const notice = ref<string | null>(null);
const serverErrors = ref<Partial<Record<VitalKey | 'vitals', string>>>({});
const conflictMessage = ref<string | null>(null);

watch(
    () => props.queue,
    (v) => {
        entries.value = clone(v);
        if (!entries.value.some((e) => e.encounter_id === selectedId.value)) selectedId.value = entries.value[0]?.encounter_id ?? null;
    },
);

const needsVitals = computed(() => entries.value.filter((e) => !e.vitals));
const recorded = computed(() => entries.value.filter((e) => e.vitals));
const selected = computed(() => entries.value.find((e) => e.encounter_id === selectedId.value) ?? null);
const selectedVitals = computed<VitalsRecordEx | null>(() => selected.value?.vitals ?? null);

function select(id: string) {
    selectedId.value = id;
    correcting.value = false;
    serverErrors.value = {};
    conflictMessage.value = null;
}

const fill = (template: string, key: string, value: string) => template.replace(key, encodeURIComponent(value));

function nextToEnter(currentId: string): string {
    const others = needsVitals.value.filter((e) => e.encounter_id !== currentId);
    return others[0]?.encounter_id ?? currentId;
}

function save(values: Record<VitalKey, number | null>) {
    const entry = selected.value;
    if (!entry) return;
    const existing = entry.vitals ?? null;
    const label = `token ${entry.token}`;
    const nextId = existing ? entry.encounter_id : nextToEnter(entry.encounter_id);
    serverErrors.value = {};
    conflictMessage.value = null;

    const done = () => {
        correcting.value = false;
        selectedId.value = nextId;
        lastSaved.value = existing ? `Vitals corrected for ${label}.` : `Vitals saved for ${label}.`;
    };

    if (!props.endpoints) {
        // Preview mode: keep everything local.
        entry.vitals = {
            id: `local-${entry.encounter_id}`,
            recorded_at: new Date().toISOString(),
            entered_by: { name: 'You', role: 'nurse' },
            ...values,
            editable_in_place: true,
            edit_until: null,
        };
        done();
        notice.value = 'Preview only: nothing was saved.';
        return;
    }

    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
        onSuccess: done,
        onError: (errors: Record<string, string>) => {
            serverErrors.value = errors;
            conflictMessage.value = errors.conflict ?? null;
        },
    };

    if (existing && props.endpoints.update_vitals) {
        router.put(fill(props.endpoints.update_vitals, '{vital}', existing.id), values as any, options);
    } else {
        router.post(fill(props.endpoints.save_vitals, '{encounter}', entry.encounter_id), values as any, options);
    }
}
</script>

<template>
    <HmsPage
        title="Vitals queue"
        description="Today's waiting patients. Patients without vitals are listed first."
        :breadcrumbs="breadcrumbs"
        :notice="notice"
    >
        <p
            v-if="lastSaved"
            role="status"
            class="flex items-center gap-2 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100"
        >
            <CheckCircle2 class="size-4" aria-hidden="true" />
            {{ lastSaved }}
        </p>
        <p v-if="conflictMessage" role="alert" class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm font-medium text-red-900">
            {{ conflictMessage }}
        </p>

        <div class="grid items-start gap-4 md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
            <div class="grid gap-4">
                <Card role="region" aria-labelledby="waiting-heading">
                    <CardHeader class="pb-3">
                        <CardTitle id="waiting-heading" class="text-lg">Waiting for vitals</CardTitle>
                        <CardDescription
                            >{{ needsVitals.length }} {{ needsVitals.length === 1 ? 'patient' : 'patients' }}, longest wait first.</CardDescription
                        >
                    </CardHeader>
                    <CardContent>
                        <p v-if="!needsVitals.length" class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">
                            Nobody is waiting for vitals.
                        </p>
                        <ul v-else class="grid gap-2">
                            <li v-for="e in needsVitals" :key="e.encounter_id">
                                <button
                                    type="button"
                                    :aria-current="e.encounter_id === selectedId ? 'true' : undefined"
                                    class="grid min-h-11 w-full gap-1 rounded-lg border bg-background p-3 text-left transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                    :class="e.encounter_id === selectedId ? 'border-primary bg-accent ring-1 ring-primary' : ''"
                                    @click="select(e.encounter_id)"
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

                <Card v-if="recorded.length" role="region" aria-labelledby="recorded-heading">
                    <CardHeader class="pb-3">
                        <CardTitle id="recorded-heading" class="text-lg">Vitals recorded</CardTitle>
                        <CardDescription>Still waiting for the doctor. Select one to check or correct the readings.</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <ul class="grid gap-2">
                            <li v-for="e in recorded" :key="e.encounter_id">
                                <button
                                    type="button"
                                    :aria-current="e.encounter_id === selectedId ? 'true' : undefined"
                                    class="grid min-h-11 w-full gap-1 rounded-lg border bg-background p-3 text-left transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                    :class="e.encounter_id === selectedId ? 'border-primary bg-accent ring-1 ring-primary' : ''"
                                    @click="select(e.encounter_id)"
                                >
                                    <span class="flex items-center justify-between gap-2">
                                        <span class="font-semibold">{{ e.patient.full_name }}</span>
                                        <span class="rounded-md border bg-muted px-2 py-0.5 font-mono text-sm font-bold">{{ e.token }}</span>
                                    </span>
                                    <VitalsSummary :vitals="e.vitals ?? null" show-meta />
                                </button>
                            </li>
                        </ul>
                    </CardContent>
                </Card>
            </div>

            <section aria-labelledby="entry-heading">
                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle id="entry-heading" class="text-lg">{{ selectedVitals ? 'Recorded vitals' : 'Quick vitals entry' }}</CardTitle>
                        <CardDescription v-if="selected">
                            {{ selected.patient.full_name }} · {{ selected.patient.age_label }} · token {{ selected.token }}.
                            <template v-if="!selectedVitals">Leave a field blank if it was not measured.</template>
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-4">
                        <template v-if="selected && selectedVitals && !correcting">
                            <VitalsSummary :vitals="selectedVitals" show-meta />
                            <StatusPill v-if="selectedVitals.editable_in_place" tone="info">
                                You entered these: you can edit them{{
                                    selectedVitals.edit_until ? ` until ${formatTime(selectedVitals.edit_until)}` : ' for a few minutes'
                                }}.
                            </StatusPill>
                            <p v-else class="text-sm text-muted-foreground">
                                A correction is saved as a new entry under your name. The original reading stays in the record.
                            </p>
                            <div>
                                <Button type="button" variant="outline" :class="touchButton" @click="correcting = true">
                                    <PencilLine aria-hidden="true" />
                                    Correct vitals
                                </Button>
                            </div>
                        </template>
                        <VitalsForm
                            v-else-if="selected"
                            :form-id="`vitals-${selected.encounter_id}`"
                            :initial="selectedVitals"
                            :busy="busy"
                            :server-errors="serverErrors"
                            :submit-label="selectedVitals ? 'Save correction' : 'Save vitals'"
                            @submit="save"
                            @cancel="correcting = false"
                        />
                        <p v-else class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">
                            Select a patient from the list to enter vitals.
                        </p>
                    </CardContent>
                </Card>
            </section>
        </div>
    </HmsPage>
</template>
