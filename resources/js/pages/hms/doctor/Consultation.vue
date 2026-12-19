<script setup lang="ts">
import AllergyNote from '@/components/hms/consultation/AllergyNote.vue';
import type { ConsultationPageProps } from '@/components/hms/consultation/types';
import { useDraftAutosave } from '@/components/hms/consultation/useDraftAutosave';
import { formatDate, formatTime, sexLabel } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import LabOrderPanel from '@/components/hms/LabOrderPanel.vue';
import LabResultsPanel from '@/components/hms/LabResultsPanel.vue';
import PrescriptionPanel from '@/components/hms/PrescriptionPanel.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { textareaClass, touchButton, touchInput } from '@/components/hms/styles';
import { useAction } from '@/components/hms/useAction';
import { bmi, flagFor, VITAL_RANGES, type VitalFlag } from '@/components/hms/vitals';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import type { NoteAddendum, VitalsRecord } from '@/types/hms';
import { AlertTriangle, ArrowLeft, CheckCircle2, CircleDashed, Lock, PenLine } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps<ConsultationPageProps>();

const { notice, post, visit } = useAction();

/* ----------------------------- Note state ---------------------------- */

const fields = reactive({
    chief_complaint: props.note.chief_complaint,
    clinical_notes: props.note.clinical_notes,
    diagnosis: props.note.diagnosis,
});
const signed = ref(props.note.status === 'signed');
const signedAt = ref<string | null>(props.note.signed_at);
const signedBy = ref<string | null>(props.note.signed_by);
const addenda = ref<NoteAddendum[]>([...props.note.addenda]);

watch(
    () => props.note,
    (n) => {
        signed.value = n.status === 'signed';
        signedAt.value = n.signed_at;
        signedBy.value = n.signed_by;
        addenda.value = [...n.addenda];
        if (n.status === 'signed')
            Object.assign(fields, { chief_complaint: n.chief_complaint, clinical_notes: n.clinical_notes, diagnosis: n.diagnosis });
    },
);

/** Read-only for viewers who may not edit (nurses) and once signed. Preview mode (no `abilities`) allows everything. */
const readOnly = computed(() => signed.value || props.abilities?.edit === false);
const canSign = computed(() => !signed.value && (props.abilities?.sign ?? true));
/** Orders, prescriptions and results load from their own endpoints, so they need the real page (not preview mode) and a clinician viewer. */
const showOrders = computed(
    () => !!props.endpoints && !!props.abilities && (props.abilities.edit || props.abilities.sign || props.abilities.add_addendum),
);
const canAddendum = computed(() => signed.value && (props.abilities?.add_addendum ?? true));

/* ----------------------------- Autosave ------------------------------ */

const autosave = useDraftAutosave({
    url: () => props.endpoints?.save_draft,
    fields,
    initialVersion: props.note.version ?? null,
    initialSavedAt: props.note.draft_saved_at,
    locked: () => readOnly.value,
});
const saveState = autosave.state;
const saveText = autosave.statusText;
const saveDraft = () => autosave.save();

/* ------------------------------- Signing ----------------------------- */

const attempted = ref(false);
const confirmOpen = ref(false);
const errors = computed(() => ({
    chief_complaint: fields.chief_complaint.trim() ? null : 'Enter the chief complaint before signing.',
    diagnosis: fields.diagnosis.trim() ? null : 'Enter a diagnosis before signing.',
}));
const err = (k: 'chief_complaint' | 'diagnosis') => (attempted.value ? errors.value[k] : null);

function askSign() {
    attempted.value = true;
    if (errors.value.chief_complaint) return document.getElementById('chief_complaint')?.focus();
    if (errors.value.diagnosis) return document.getElementById('diagnosis')?.focus();
    confirmOpen.value = true;
}

const serverErrors = ref<Record<string, string>>({});
const serverError = (k: string) => serverErrors.value[k] ?? null;

async function sign() {
    confirmOpen.value = false;
    serverErrors.value = {};
    autosave.cancelPending();
    await autosave.settle();
    if (autosave.state.value === 'conflict') return;
    post(
        props.endpoints?.sign,
        { version: autosave.version.value, ...fields },
        'Sign & complete',
        () => {
            signed.value = true;
            signedAt.value = new Date().toISOString();
            signedBy.value = props.doctor.name;
        },
        { onError: (errors: Record<string, string>) => (serverErrors.value = errors) },
    );
}

const addendumText = ref('');
const addendumTouched = ref(false);
const addendumError = computed(() => (addendumTouched.value && addendumText.value.trim().length < 5 ? 'Enter at least 5 characters.' : null));
function addAddendum() {
    addendumTouched.value = true;
    if (addendumText.value.trim().length < 5) return;
    const text = addendumText.value.trim();
    serverErrors.value = {};
    post(
        props.endpoints?.add_addendum,
        { text },
        'Add addendum',
        () => {
            addenda.value.push({ id: `local-${addenda.value.length + 1}`, added_at: new Date().toISOString(), added_by: props.doctor.name, text });
            addendumText.value = '';
            addendumTouched.value = false;
        },
        {
            onSuccess: () => {
                addendumText.value = '';
                addendumTouched.value = false;
            },
            onError: (errors: Record<string, string>) => (serverErrors.value = errors),
        },
    );
}

/* ------------------------------- Vitals ------------------------------ */

const roleLabel = { nurse: 'Nurse', receptionist: 'Reception', doctor: 'Doctor' } as const;
const latest = computed<VitalsRecord | null>(() => props.vitals[0] ?? null);
const earlier = computed(() => props.vitals.slice(1));

const flagText: Record<Exclude<VitalFlag, null>, string> = { low: 'Low', high: 'High' };
const worst = (...f: VitalFlag[]) => f.find((x) => x !== null) ?? null;

const vitalRows = computed(() => {
    const v = latest.value;
    if (!v) return [];
    const rows: { label: string; value: string; unit: string; flag: VitalFlag }[] = [];
    if (v.systolic !== null && v.diastolic !== null)
        rows.push({
            label: 'Blood pressure',
            value: `${v.systolic}/${v.diastolic}`,
            unit: 'mmHg',
            flag: worst(flagFor('systolic', v.systolic), flagFor('diastolic', v.diastolic)),
        });
    if (v.pulse !== null) rows.push({ label: 'Pulse', value: String(v.pulse), unit: 'bpm', flag: flagFor('pulse', v.pulse) });
    if (v.temperature_c !== null)
        rows.push({ label: 'Temperature', value: String(v.temperature_c), unit: '°C', flag: flagFor('temperature_c', v.temperature_c) });
    if (v.spo2 !== null) rows.push({ label: 'SpO2', value: String(v.spo2), unit: '%', flag: flagFor('spo2', v.spo2) });
    if (v.weight_kg !== null) rows.push({ label: 'Weight', value: String(v.weight_kg), unit: VITAL_RANGES.weight_kg.unit, flag: null });
    if (v.height_cm !== null) rows.push({ label: 'Height', value: String(v.height_cm), unit: VITAL_RANGES.height_cm.unit, flag: null });
    const b = bmi(v.weight_kg, v.height_cm);
    if (b !== null) rows.push({ label: 'BMI (calculated)', value: String(b), unit: 'kg/m²', flag: null });
    return rows;
});

const earlierText = (v: VitalsRecord) =>
    [
        v.systolic !== null && v.diastolic !== null ? `BP ${v.systolic}/${v.diastolic}` : null,
        v.pulse !== null ? `Pulse ${v.pulse}` : null,
        v.temperature_c !== null ? `Temp ${v.temperature_c} °C` : null,
        v.spo2 !== null ? `SpO2 ${v.spo2}%` : null,
    ]
        .filter(Boolean)
        .join(' · ') || 'No readings';
</script>

<template>
    <HmsPage title="Consultation" :breadcrumbs="breadcrumbs" :notice="notice" custom-header>
        <template #header>
            <header class="grid gap-3 rounded-xl border bg-card p-4 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="grid gap-1">
                        <h1 class="text-2xl font-semibold leading-tight tracking-tight">{{ patient.full_name }}</h1>
                        <p class="text-base text-muted-foreground">
                            {{ patient.age_label }} · {{ sexLabel[patient.sex] }} · UHID
                            <span class="font-mono text-foreground">{{ patient.uhid }}</span> · Token
                            <span class="font-mono text-foreground">{{ encounter.token }}</span>
                        </p>
                    </div>
                    <Button type="button" variant="outline" :class="touchButton" @click="visit(endpoints?.queue, 'Back to queue')">
                        <ArrowLeft aria-hidden="true" />
                        Back to queue
                    </Button>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <AllergyNote :allergies="patient.allergies" />
                    <StatusPill v-if="signed" tone="success">Signed</StatusPill>
                    <StatusPill v-else-if="readOnly" tone="neutral">View only</StatusPill>
                    <StatusPill v-else tone="info" :icon="CircleDashed">Draft in progress</StatusPill>
                </div>
            </header>
        </template>

        <div class="grid items-start gap-4 md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
            <!-- Left: vitals and history -->
            <div class="grid gap-4">
                <Card role="region" aria-labelledby="vitals-heading">
                    <CardHeader class="pb-3">
                        <CardTitle id="vitals-heading" class="text-lg">Vitals</CardTitle>
                        <CardDescription v-if="latest">
                            Entered by {{ latest.entered_by.name }} ({{ roleLabel[latest.entered_by.role] }}) at {{ formatTime(latest.recorded_at) }}
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-3">
                        <p v-if="!latest" class="rounded-md border border-dashed p-3 text-sm text-muted-foreground">
                            No vitals recorded for this visit yet.
                        </p>
                        <dl v-else class="grid grid-cols-2 gap-2">
                            <div v-for="r in vitalRows" :key="r.label" class="rounded-lg border bg-background p-3">
                                <dt class="text-xs text-muted-foreground">{{ r.label }}</dt>
                                <dd class="flex flex-wrap items-baseline gap-x-1.5 gap-y-1">
                                    <span class="text-xl font-semibold tabular-nums">{{ r.value }}</span>
                                    <span class="text-xs text-muted-foreground">{{ r.unit }}</span>
                                    <StatusPill v-if="r.flag" tone="warning" :icon="AlertTriangle" class="py-0">{{ flagText[r.flag] }}</StatusPill>
                                </dd>
                            </div>
                        </dl>
                        <div v-if="earlier.length">
                            <h3 class="mb-1 text-sm font-medium">Earlier readings this visit</h3>
                            <ul class="grid gap-1 text-sm">
                                <li v-for="v in earlier" :key="v.id" class="rounded-md bg-muted/60 px-3 py-2">
                                    {{ earlierText(v) }}
                                    <span class="block text-xs text-muted-foreground"
                                        >by {{ v.entered_by.name }} at {{ formatTime(v.recorded_at) }}</span
                                    >
                                </li>
                            </ul>
                        </div>
                    </CardContent>
                </Card>

                <Card role="region" aria-labelledby="history-heading">
                    <CardHeader class="pb-3">
                        <CardTitle id="history-heading" class="text-lg">Past visits</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <p v-if="!past_visits.length" class="text-sm text-muted-foreground">No earlier visits.</p>
                        <ul v-else class="grid gap-2">
                            <li v-for="p in past_visits" :key="p.encounter_id" class="rounded-lg border bg-background p-3 text-sm">
                                <p class="font-semibold">{{ formatDate(p.visited_on) }} · {{ p.doctor_name }}</p>
                                <p v-if="p.chief_complaint" class="text-muted-foreground">Complaint: {{ p.chief_complaint }}</p>
                                <p>Diagnosis: {{ p.diagnosis }}</p>
                            </li>
                        </ul>
                    </CardContent>
                </Card>
            </div>

            <!-- Right: note -->
            <Card role="region" aria-labelledby="note-heading">
                <CardHeader class="gap-2 pb-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <CardTitle id="note-heading" class="text-lg">Consultation note</CardTitle>
                        <p
                            v-if="!readOnly"
                            role="status"
                            aria-live="polite"
                            class="flex items-center gap-1.5 text-sm"
                            :class="saveState === 'error' || saveState === 'conflict' ? 'font-medium text-destructive' : 'text-muted-foreground'"
                        >
                            <AlertTriangle v-if="saveState === 'error' || saveState === 'conflict'" class="size-4" aria-hidden="true" />
                            <CheckCircle2 v-else-if="saveState === 'saved' || saveState === 'idle'" class="size-4" aria-hidden="true" />
                            <CircleDashed v-else class="size-4" aria-hidden="true" />
                            {{ saveText }}
                            <Button v-if="saveState === 'error'" type="button" variant="outline" size="sm" class="ml-1 h-9" @click="saveDraft"
                                >Retry</Button
                            >
                        </p>
                        <p v-else-if="!signed" class="flex items-center gap-1.5 text-sm text-muted-foreground">
                            <Lock class="size-4" aria-hidden="true" />
                            View only: only the treating doctor can edit this note.
                        </p>
                        <p v-else class="flex items-center gap-1.5 text-sm font-medium text-emerald-800 dark:text-emerald-300">
                            <Lock class="size-4" aria-hidden="true" />
                            Signed by {{ signedBy }} at {{ formatTime(signedAt) }}
                        </p>
                    </div>
                </CardHeader>
                <CardContent class="grid gap-4">
                    <div
                        v-if="autosave.conflict.value"
                        role="alert"
                        class="grid gap-2 rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-900"
                    >
                        <p class="font-medium">This note was saved from another window or device after you opened it.</p>
                        <div class="flex flex-wrap gap-2">
                            <Button type="button" variant="outline" :class="touchButton" @click="autosave.loadSaved()">Load the saved version</Button>
                            <Button type="button" :class="touchButton" @click="autosave.keepMine()">Keep what I typed</Button>
                        </div>
                    </div>
                    <p
                        v-if="serverError('conflict')"
                        role="alert"
                        class="rounded-md border border-red-300 bg-red-50 p-3 text-sm font-medium text-red-900"
                    >
                        {{ serverError('conflict') }}
                    </p>
                    <FormField id="chief_complaint" label="Chief complaint" required :error="err('chief_complaint')">
                        <template #default="{ id, aria }">
                            <textarea
                                :id="id"
                                v-model="fields.chief_complaint"
                                v-bind="aria"
                                rows="2"
                                :readonly="readOnly"
                                :class="textareaClass + ' text-base md:text-base'"
                            />
                        </template>
                    </FormField>

                    <FormField id="clinical_notes" label="Clinical notes" hint="Examination findings, assessment and advice.">
                        <template #default="{ id, aria }">
                            <textarea
                                :id="id"
                                v-model="fields.clinical_notes"
                                v-bind="aria"
                                rows="8"
                                :readonly="readOnly"
                                :class="textareaClass + ' text-base md:text-base'"
                            />
                        </template>
                    </FormField>

                    <FormField id="diagnosis" label="Diagnosis" required :error="err('diagnosis') ?? serverError('diagnosis')">
                        <template #default="{ id, aria }">
                            <Input :id="id" v-model="fields.diagnosis" v-bind="aria" autocomplete="off" :readonly="readOnly" :class="touchInput" />
                        </template>
                    </FormField>

                    <div class="flex items-start gap-2 rounded-md border bg-muted/50 p-3 text-sm" role="note">
                        <Lock class="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                        <p>
                            <strong>Signed notes are immutable.</strong> After signing, the note cannot be edited. Any change is recorded as a dated
                            addendum under your name.
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <Button v-if="canSign" type="button" :class="touchButton" @click="askSign">
                            <PenLine aria-hidden="true" />
                            Sign &amp; complete
                        </Button>
                    </div>

                    <div v-if="showOrders" class="grid gap-6 border-t pt-4">
                        <PrescriptionPanel :encounter-id="encounter.id" :editable="!signed && !!abilities?.edit" />
                        <LabOrderPanel :encounter-id="encounter.id" :editable="!signed && !!abilities?.edit" />
                        <LabResultsPanel :encounter-id="encounter.id" />
                    </div>

                    <section v-if="signed" aria-labelledby="addenda-heading" class="grid gap-3 border-t pt-4">
                        <h3 id="addenda-heading" class="text-base font-semibold">Addenda</h3>
                        <p v-if="!addenda.length" class="text-sm text-muted-foreground">No addenda yet.</p>
                        <ul v-else class="grid gap-2">
                            <li v-for="a in addenda" :key="a.id" class="rounded-lg border bg-background p-3 text-sm">
                                <p class="text-xs text-muted-foreground">
                                    {{ a.added_by }} · {{ formatDate(a.added_at) }} {{ formatTime(a.added_at) }}
                                </p>
                                <p>{{ a.text }}</p>
                            </li>
                        </ul>
                        <form v-if="canAddendum" class="grid gap-2" novalidate @submit.prevent="addAddendum">
                            <FormField id="addendum" label="New addendum" :error="addendumError ?? serverError('text')">
                                <template #default="{ id, aria }">
                                    <textarea
                                        :id="id"
                                        v-model="addendumText"
                                        v-bind="aria"
                                        rows="3"
                                        :class="textareaClass + ' text-base md:text-base'"
                                        @blur="addendumTouched = true"
                                    />
                                </template>
                            </FormField>
                            <div>
                                <Button type="submit" variant="outline" :class="touchButton">Add addendum</Button>
                            </div>
                        </form>
                    </section>
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="confirmOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Sign and complete this consultation?</DialogTitle>
                    <DialogDescription>
                        Once signed, the note cannot be edited. If something needs correcting later, you will add an addendum. The visit is then
                        marked complete.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2 sm:gap-0">
                    <Button type="button" variant="outline" :class="touchButton" @click="confirmOpen = false">Keep editing</Button>
                    <Button type="button" :class="touchButton" data-testid="confirm-sign" @click="sign">Yes, sign and complete</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </HmsPage>
</template>
