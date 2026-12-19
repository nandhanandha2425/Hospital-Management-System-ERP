<script setup lang="ts">
import { ageFromDob, formatDate, normalizeName, sexLabel } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { selectClass } from '@/components/hms/styles';
import { useAction } from '@/components/hms/useAction';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import type { SharedData } from '@/types';
import type { DuplicateMatch, PatientSearchProps, PatientSummary, RegistrationPayload } from '@/types/hms';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, Search, UserPlus, Users } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps<PatientSearchProps>();

const { notice, busy, post } = useAction();
const page = usePage<SharedData>();
const can = (permission: string) => page.props.auth.permissions?.includes(permission);
const visitData = computed(() => ({ patient_id: props.patient?.id }));

/* ------------------------------ Search ------------------------------ */

const q = ref(props.query);
const localSearched = ref(props.searched);
const localQuery = ref(props.query);

const results = computed<PatientSummary[]>(() => {
    if (props.endpoints) return props.results;
    const needle = localQuery.value.trim().toLowerCase();
    if (!needle) return props.results;
    return props.results.filter((p) => `${p.full_name} ${p.uhid} ${p.mobile_masked}`.toLowerCase().includes(needle));
});
const searched = computed(() => (props.endpoints ? props.searched : localSearched.value));

const sharedMobileCount = (p: PatientSummary) => results.value.filter((r) => r.id !== p.id && r.mobile_masked === p.mobile_masked).length;

function runSearch() {
    if (q.value.trim().length < 3) return;
    if (!props.endpoints) {
        localQuery.value = q.value;
        localSearched.value = true;
        return;
    }
    // POST so the query (name, mobile or UHID) never appears in the URL.
    router.post(
        props.endpoints.search,
        { query: q.value.trim() },
        { preserveState: true, preserveScroll: true, preserveUrl: true, only: ['results', 'query', 'searched'] },
    );
}

function selectPatient(p: PatientSummary) {
    post(props.endpoints?.select_patient, { patient_id: p.id }, 'Select patient', undefined, { preserveState: 'errors' });
}

/* --------------------------- Registration --------------------------- */

const form = useForm({
    full_name: '',
    sex: '' as '' | 'female' | 'male' | 'other',
    dob: '',
    approx_age_years: '',
    mobile: '',
    guardian_name: '',
    guardian_relation: '',
    id_type: '',
    id_number: '',
    ...(props.prefill ?? {}),
});

const ageMode = ref<'dob' | 'approx'>(form.dob === '' && form.approx_age_years !== '' ? 'approx' : 'dob');
watch(ageMode, (mode) => {
    if (mode === 'dob') form.approx_age_years = '';
    else form.dob = '';
});

const today = new Date().toISOString().slice(0, 10);
const attempted = ref(false);
const touched = ref<Record<string, boolean>>({});
const touch = (k: string) => (touched.value[k] = true);

const ageYears = computed<number | null>(() => {
    if (ageMode.value === 'dob') return form.dob ? ageFromDob(form.dob) : null;
    return form.approx_age_years !== '' ? Number(form.approx_age_years) : null;
});
const isMinor = computed(() => ageYears.value !== null && !Number.isNaN(ageYears.value) && ageYears.value < 18);

const clientErrors = computed(() => {
    const e: Record<string, string> = {};
    if (form.full_name.trim().length < 2) e.full_name = 'Enter the patient’s full name.';
    if (!form.sex) e.sex = 'Select a gender.';
    if (ageMode.value === 'dob') {
        if (!form.dob) e.dob = 'Enter the date of birth, or switch to approximate age.';
        else if (form.dob > today) e.dob = 'Date of birth cannot be in the future.';
    } else {
        const n = Number(form.approx_age_years);
        if (form.approx_age_years === '' || !Number.isInteger(n) || n < 0 || n > 120) e.approx_age_years = 'Enter an age between 0 and 120 years.';
    }
    if (!/^[6-9]\d{9}$/.test(form.mobile.trim())) e.mobile = 'Enter a 10 digit Indian mobile number starting with 6 to 9.';
    if (isMinor.value) {
        if (form.guardian_name.trim().length < 2) e.guardian_name = 'Guardian name is required for a minor.';
        if (!form.guardian_relation) e.guardian_relation = 'Select the guardian’s relation.';
    }
    if (form.id_type && form.id_number.trim() === '') e.id_number = 'Enter the ID number or clear the ID type.';
    return e;
});
const err = (k: string) =>
    attempted.value || touched.value[k]
        ? (clientErrors.value[k] ?? (form.errors as Record<string, string>)[k] ?? null)
        : ((form.errors as Record<string, string>)[k] ?? null);

/* ------------------------- Duplicate handling ------------------------ */

type Resolution = { kind: 'override'; reason: string; patientId: string } | { kind: 'existing' } | null;
const resolution = ref<Resolution>(null);
const overrideOpen = ref(false);

const identityKey = computed(() => `${normalizeName(form.full_name)}|${form.sex}|${form.dob}`);
const registrationKey = computed(() => `${identityKey.value}|${form.approx_age_years}|${form.mobile.trim()}`);
const identityComplete = computed(() => normalizeName(form.full_name).length >= 3 && form.sex !== '' && form.dob !== '' && form.dob <= today);

const submittedKey = ref(registrationKey.value);
const registrationMatch = ref<DuplicateMatch | null>(props.duplicate_match?.source === 'registration' ? props.duplicate_match : null);
const liveMatch = ref<{ key: string; match: DuplicateMatch } | null>(null);
let debounce: ReturnType<typeof setTimeout> | undefined;
const checking = ref(false);

watch(registrationKey, () => {
    resolution.value = null;
    registrationMatch.value = null;
});
watch(identityKey, (key) => {
    clearTimeout(debounce);
    liveMatch.value = null;
    if (!props.endpoints || !identityComplete.value) {
        checking.value = false;
        return;
    }
    checking.value = true;
    debounce = setTimeout(() => {
        router.post(
            props.endpoints!.check_duplicate,
            { full_name: form.full_name.trim(), sex: form.sex, dob: form.dob },
            {
                only: ['duplicate_match'],
                preserveState: true,
                preserveScroll: true,
                preserveUrl: true,
                onSuccess: (response) => {
                    const duplicate = response.props.duplicate_match as DuplicateMatch | null;
                    if (identityKey.value === key && duplicate && duplicate.source !== 'registration') {
                        liveMatch.value = { key, match: duplicate };
                    }
                },
                onFinish: () => {
                    if (identityKey.value === key) checking.value = false;
                },
            },
        );
    }, 500);
});
watch(
    () => props.duplicate_match,
    (duplicate) => {
        if (duplicate?.source === 'registration' && submittedKey.value === registrationKey.value) {
            registrationMatch.value = duplicate;
            if (resolution.value?.kind === 'override') resolution.value = null;
        }
    },
);
onBeforeUnmount(() => clearTimeout(debounce));

const match = computed<DuplicateMatch | null>(() => {
    if (props.endpoints) {
        return registrationMatch.value ?? (liveMatch.value?.key === identityKey.value ? liveMatch.value.match : null);
    }
    const m = props.duplicate_match;
    if (!m || !identityComplete.value) return null;
    // Preview mode: local comparison against the fixture.
    const p = m.patient;
    return normalizeName(p.full_name) === normalizeName(form.full_name) && p.sex === form.sex && p.dob === form.dob ? m : null;
});

const duplicateBlocking = computed(() => match.value !== null && resolution.value?.kind !== 'override');
const canSave = computed(() => !form.processing && !checking.value && !duplicateBlocking.value);
const saveHelp = computed(() => {
    if (checking.value) return 'Checking for an existing patient with the same name, date of birth and gender…';
    if (resolution.value?.kind === 'existing')
        return 'You chose the existing record, so no new registration is needed. Choose “Undo” to register a new patient instead.';
    if (duplicateBlocking.value) return 'Resolve the duplicate warning above to enable saving.';
    return '';
});

function useExisting() {
    if (!match.value) return;
    resolution.value = { kind: 'existing' };
    selectPatient(match.value.patient);
}

function confirmOverride(reason: string) {
    if (!match.value) return;
    resolution.value = { kind: 'override', reason, patientId: match.value.patient.id };
    form.clearErrors('full_name');
}

function save() {
    attempted.value = true;
    if (Object.keys(clientErrors.value).length) {
        const first = ['full_name', 'sex', 'dob', 'approx_age_years', 'mobile', 'guardian_name', 'guardian_relation', 'id_number'].find(
            (k) => clientErrors.value[k],
        );
        if (first) document.getElementById(`reg-${first}`)?.focus();
        return;
    }
    if (!canSave.value) return;
    const r = resolution.value;
    if (!props.endpoints) {
        notice.value = 'Preview only: "Save registration" has no backend endpoint yet, so nothing was saved.';
        return;
    }
    submittedKey.value = registrationKey.value;
    form.transform((data): RegistrationPayload => {
        const base = { ...data, full_name: data.full_name.trim(), sex: data.sex };
        return r?.kind === 'override' ? { ...base, duplicate_override_reason: r.reason, duplicate_of_patient_id: r.patientId } : base;
    }).post(props.endpoints.register, { preserveScroll: true, preserveState: 'errors' });
}

const matchLabels: Record<DuplicateMatch['matched_on'][number], string> = {
    name: 'name',
    dob: 'date of birth',
    sex: 'gender',
    mobile: 'mobile',
    similar_name: 'similar name',
    similar_age: 'similar age',
};
const fieldClass = 'h-10';
</script>

<template>
    <HmsPage
        title="Patient search and registration"
        description="Search before registering. Shared mobile numbers are normal, so check name and date of birth."
        :breadcrumbs="breadcrumbs"
        :notice="notice ?? status"
    >
        <Card v-if="patient" aria-labelledby="selected-patient-heading">
            <CardContent class="flex flex-wrap items-center justify-between gap-4 p-4">
                <div class="grid gap-1">
                    <h2 id="selected-patient-heading" class="text-sm font-medium text-muted-foreground">Selected patient</h2>
                    <p class="text-lg font-semibold">
                        {{ patient.full_name }} <span class="font-mono text-sm">{{ patient.uhid }}</span>
                    </p>
                    <p class="text-sm text-muted-foreground">{{ sexLabel[patient.sex] }} · {{ patient.age_label }} · {{ patient.mobile_masked }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="can('appointments.create')" as-child>
                        <Link href="/appointments/create" :data="visitData">Book appointment</Link>
                    </Button>
                    <Button v-if="can('appointments.checkin')" as-child variant="outline">
                        <Link href="/opd/walk-in" :data="visitData">Walk-in check-in</Link>
                    </Button>
                    <Button v-if="can('ipd.admit')" as-child variant="outline">
                        <Link href="/admissions/create" :data="visitData">Admit to ward</Link>
                    </Button>
                </div>
            </CardContent>
        </Card>
        <div class="grid items-start gap-6" :class="can_register !== false ? 'lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]' : ''">
            <!-- Search column -->
            <section aria-labelledby="search-heading" class="grid gap-4">
                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle id="search-heading" class="text-lg">Find an existing patient</CardTitle>
                        <CardDescription>Name, mobile number or UHID (for example BR1-000231).</CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-4">
                        <form role="search" class="flex gap-2" @submit.prevent="runSearch">
                            <div class="grid flex-1 gap-1.5">
                                <label for="patient-search" class="sr-only">Search by name, mobile or UHID</label>
                                <Input
                                    id="patient-search"
                                    v-model="q"
                                    type="search"
                                    autocomplete="off"
                                    placeholder="Name, mobile or UHID"
                                    :class="fieldClass"
                                />
                            </div>
                            <Button type="submit" class="h-10 px-4" :disabled="q.trim().length < 3">
                                <Search aria-hidden="true" />
                                Search
                            </Button>
                        </form>
                        <p v-if="q.trim().length > 0 && q.trim().length < 3" class="text-xs text-muted-foreground">Type at least 3 characters.</p>

                        <div class="flex items-start gap-2 rounded-md border bg-muted/50 p-3 text-sm" role="note">
                            <Users class="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                            <p>
                                <strong>Shared mobile numbers are normal.</strong> Family members often use one phone. A matching mobile never means
                                the same person: confirm name, date of birth and gender.
                            </p>
                        </div>

                        <div role="status" aria-live="polite" class="text-sm text-muted-foreground">
                            <template v-if="searched">{{ results.length }} {{ results.length === 1 ? 'patient' : 'patients' }} found.</template>
                        </div>

                        <ul v-if="results.length" class="grid gap-3" aria-label="Search results">
                            <li v-for="p in results" :key="p.id" class="rounded-lg border bg-card p-3 shadow-sm">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="font-semibold">{{ p.full_name }}</p>
                                        <p class="text-sm text-muted-foreground">
                                            {{ sexLabel[p.sex] }} · {{ p.age_label }} · UHID
                                            <span class="font-mono text-foreground">{{ p.uhid }}</span>
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        class="h-9"
                                        :aria-label="`Select ${p.full_name}, UHID ${p.uhid}`"
                                        @click="selectPatient(p)"
                                    >
                                        Select
                                    </Button>
                                </div>
                                <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-sm sm:grid-cols-3">
                                    <div>
                                        <dt class="text-xs text-muted-foreground">Mobile</dt>
                                        <dd class="font-mono">{{ p.mobile_masked }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs text-muted-foreground">Date of birth</dt>
                                        <dd>
                                            {{ p.dob ? formatDate(p.dob) : 'Not known' }}<span v-if="p.dob_is_approximate"> (approximate age)</span>
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs text-muted-foreground">Last visit</dt>
                                        <dd>{{ p.last_visit_on ? formatDate(p.last_visit_on) : 'No visits yet' }}</dd>
                                    </div>
                                </dl>
                                <p v-if="sharedMobileCount(p)" class="mt-2 text-xs text-muted-foreground">
                                    Shares this mobile number with {{ sharedMobileCount(p) }} other
                                    {{ sharedMobileCount(p) === 1 ? 'result' : 'results' }}.
                                </p>
                            </li>
                        </ul>
                        <p v-else-if="searched" class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">
                            No patient matches. Check the spelling or register a new patient on the right.
                        </p>
                    </CardContent>
                </Card>
            </section>

            <!-- Registration column -->
            <section v-if="can_register !== false" aria-labelledby="register-heading">
                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle id="register-heading" class="flex items-center gap-2 text-lg">
                            <UserPlus class="size-5" aria-hidden="true" />
                            New registration
                        </CardTitle>
                        <CardDescription>Fields marked * are required.</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form class="grid gap-4" novalidate @submit.prevent="save">
                            <FormField id="reg-full_name" label="Full name" required :error="err('full_name')">
                                <template #default="{ id, aria }">
                                    <Input
                                        :id="id"
                                        v-model="form.full_name"
                                        v-bind="aria"
                                        autocomplete="off"
                                        :class="fieldClass"
                                        @blur="touch('full_name')"
                                    />
                                </template>
                            </FormField>

                            <fieldset class="grid gap-1.5" :aria-describedby="err('sex') ? 'reg-sex-error' : undefined">
                                <legend class="mb-1.5 text-sm font-medium leading-none">
                                    Gender <span class="text-destructive" aria-hidden="true">*</span><span class="sr-only">(required)</span>
                                </legend>
                                <div class="flex flex-wrap gap-2">
                                    <label
                                        v-for="opt in ['female', 'male', 'other'] as const"
                                        :key="opt"
                                        class="flex min-h-10 cursor-pointer items-center gap-2 rounded-md border bg-background px-3 text-sm has-[:checked]:border-primary has-[:checked]:bg-accent has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring"
                                    >
                                        <input
                                            :id="opt === 'female' ? 'reg-sex' : undefined"
                                            v-model="form.sex"
                                            type="radio"
                                            name="sex"
                                            :value="opt"
                                            class="size-4 accent-primary"
                                            @change="touch('sex')"
                                        />
                                        {{ sexLabel[opt] }}
                                    </label>
                                </div>
                                <p v-if="err('sex')" id="reg-sex-error" class="text-sm font-medium text-destructive">{{ err('sex') }}</p>
                            </fieldset>

                            <fieldset class="grid gap-3">
                                <legend class="mb-1.5 text-sm font-medium leading-none">
                                    Age <span class="text-destructive" aria-hidden="true">*</span><span class="sr-only">(required)</span>
                                </legend>
                                <div class="flex flex-wrap gap-2">
                                    <label
                                        class="flex min-h-10 cursor-pointer items-center gap-2 rounded-md border bg-background px-3 text-sm has-[:checked]:border-primary has-[:checked]:bg-accent has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring"
                                    >
                                        <input v-model="ageMode" type="radio" name="age-mode" value="dob" class="size-4 accent-primary" />
                                        I know the date of birth
                                    </label>
                                    <label
                                        class="flex min-h-10 cursor-pointer items-center gap-2 rounded-md border bg-background px-3 text-sm has-[:checked]:border-primary has-[:checked]:bg-accent has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring"
                                    >
                                        <input v-model="ageMode" type="radio" name="age-mode" value="approx" class="size-4 accent-primary" />
                                        Approximate age only
                                    </label>
                                </div>
                                <FormField
                                    v-if="ageMode === 'dob'"
                                    id="reg-dob"
                                    label="Date of birth"
                                    required
                                    :error="err('dob')"
                                    hint="Duplicate checking uses name, date of birth and gender."
                                >
                                    <template #default="{ id, aria }">
                                        <Input
                                            :id="id"
                                            v-model="form.dob"
                                            v-bind="aria"
                                            type="date"
                                            :max="today"
                                            :class="fieldClass"
                                            @blur="touch('dob')"
                                        />
                                    </template>
                                </FormField>
                                <FormField
                                    v-else
                                    id="reg-approx_age_years"
                                    label="Approximate age (years)"
                                    required
                                    :error="err('approx_age_years')"
                                    hint="Duplicate checking cannot run without a date of birth. Record the exact date when it becomes known."
                                >
                                    <template #default="{ id, aria }">
                                        <Input
                                            :id="id"
                                            v-model="form.approx_age_years"
                                            v-bind="aria"
                                            type="number"
                                            min="0"
                                            max="120"
                                            inputmode="numeric"
                                            :class="fieldClass"
                                            @blur="touch('approx_age_years')"
                                        />
                                    </template>
                                </FormField>
                            </fieldset>

                            <FormField
                                id="reg-mobile"
                                label="Mobile number"
                                required
                                :error="err('mobile')"
                                hint="10 digits. The number may be shared with family members."
                            >
                                <template #default="{ id, aria }">
                                    <Input
                                        :id="id"
                                        v-model="form.mobile"
                                        v-bind="aria"
                                        type="tel"
                                        inputmode="numeric"
                                        autocomplete="off"
                                        maxlength="10"
                                        :class="fieldClass"
                                        @blur="touch('mobile')"
                                    />
                                </template>
                            </FormField>

                            <div v-if="isMinor" class="grid gap-4 rounded-md border bg-muted/40 p-3 sm:grid-cols-2">
                                <p class="text-sm font-medium sm:col-span-2">This patient is a minor (under 18): guardian details are required.</p>
                                <FormField id="reg-guardian_name" label="Guardian name" required :error="err('guardian_name')">
                                    <template #default="{ id, aria }">
                                        <Input
                                            :id="id"
                                            v-model="form.guardian_name"
                                            v-bind="aria"
                                            autocomplete="off"
                                            :class="fieldClass"
                                            @blur="touch('guardian_name')"
                                        />
                                    </template>
                                </FormField>
                                <FormField id="reg-guardian_relation" label="Relation to patient" required :error="err('guardian_relation')">
                                    <template #default="{ id, aria }">
                                        <select
                                            :id="id"
                                            v-model="form.guardian_relation"
                                            v-bind="aria"
                                            :class="selectClass"
                                            @blur="touch('guardian_relation')"
                                        >
                                            <option value="">Select relation</option>
                                            <option v-for="r in guardian_relations" :key="r" :value="r">{{ r }}</option>
                                        </select>
                                    </template>
                                </FormField>
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <FormField
                                    id="reg-id_type"
                                    label="ID type (optional)"
                                    hint="ABHA is stored as a reference only. There is no ABDM verification yet."
                                >
                                    <template #default="{ id, aria }">
                                        <select :id="id" v-model="form.id_type" v-bind="aria" :class="selectClass">
                                            <option value="">None</option>
                                            <option v-for="t in id_types" :key="t.value" :value="t.value">{{ t.label }}</option>
                                        </select>
                                    </template>
                                </FormField>
                                <FormField id="reg-id_number" label="ID number (optional)" :error="err('id_number')">
                                    <template #default="{ id, aria }">
                                        <Input
                                            :id="id"
                                            v-model="form.id_number"
                                            v-bind="aria"
                                            autocomplete="off"
                                            :disabled="!form.id_type"
                                            :class="fieldClass"
                                            @blur="touch('id_number')"
                                        />
                                    </template>
                                </FormField>
                            </div>

                            <!-- Duplicate warning -->
                            <div
                                v-if="match && resolution?.kind !== 'override'"
                                role="alert"
                                class="rounded-lg border-2 border-red-500 bg-red-50 p-4 text-red-950 dark:border-red-600 dark:bg-red-950/60 dark:text-red-50"
                            >
                                <div class="flex items-start gap-3">
                                    <AlertTriangle class="mt-0.5 size-6 shrink-0" aria-hidden="true" />
                                    <div class="grid flex-1 gap-3">
                                        <div>
                                            <h2 class="text-base font-bold">DUPLICATE WARNING: this patient may already be registered</h2>
                                            <p v-if="match.tier !== 'possible'" class="text-sm">
                                                An existing record has the same name, date of birth and gender. Saving is blocked until you choose
                                                what to do.
                                            </p>
                                            <p v-else class="text-sm">Review the similar record before continuing with registration.</p>
                                        </div>
                                        <dl
                                            class="grid grid-cols-2 gap-x-4 gap-y-1 rounded-md border border-red-300 bg-white/70 p-3 text-sm dark:border-red-800 dark:bg-black/30 sm:grid-cols-3"
                                        >
                                            <div class="col-span-2 sm:col-span-3">
                                                <dt class="text-xs opacity-80">Existing record</dt>
                                                <dd class="font-semibold">
                                                    {{ match.patient.full_name }}
                                                    <span class="font-mono font-normal">({{ match.patient.uhid }})</span>
                                                </dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs opacity-80">Gender</dt>
                                                <dd>{{ sexLabel[match.patient.sex] }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs opacity-80">Date of birth</dt>
                                                <dd>{{ formatDate(match.patient.dob) }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs opacity-80">Mobile</dt>
                                                <dd class="font-mono">{{ match.patient.mobile_masked }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs opacity-80">Last visit</dt>
                                                <dd>{{ match.patient.last_visit_on ? formatDate(match.patient.last_visit_on) : 'No visits yet' }}</dd>
                                            </div>
                                            <div class="col-span-2">
                                                <dt class="text-xs opacity-80">Matched on</dt>
                                                <dd>
                                                    {{ match.matched_on.map((m) => matchLabels[m] ?? m).join(', ') }}
                                                </dd>
                                            </div>
                                        </dl>
                                        <div v-if="resolution?.kind !== 'existing'" class="flex flex-wrap gap-2">
                                            <Button type="button" class="h-10" @click="useExisting">Use existing record</Button>
                                            <Button type="button" variant="outline" class="h-10 bg-background" @click="overrideOpen = true"
                                                >Not the same person…</Button
                                            >
                                        </div>
                                        <div v-else class="flex flex-wrap items-center gap-3">
                                            <StatusPill tone="success">Existing record chosen</StatusPill>
                                            <Button type="button" variant="outline" size="sm" class="bg-background" @click="resolution = null"
                                                >Undo</Button
                                            >
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div
                                v-else-if="match && resolution?.kind === 'override'"
                                class="flex flex-wrap items-center gap-3 rounded-lg border border-amber-400 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-50"
                            >
                                <CheckCircle2 class="size-5 shrink-0" aria-hidden="true" />
                                <p class="flex-1">
                                    Duplicate warning overridden for existing record <span class="font-mono">{{ match.patient.uhid }}</span
                                    >. Your reason will be saved in the audit log.
                                </p>
                                <Button type="button" variant="outline" size="sm" class="bg-background" @click="resolution = null">Change</Button>
                            </div>

                            <div class="flex flex-wrap items-center gap-3 border-t pt-4">
                                <Button type="submit" class="h-10 px-6" :disabled="!canSave" :aria-describedby="saveHelp ? 'save-help' : undefined">
                                    {{ form.processing ? 'Saving…' : 'Save registration' }}
                                </Button>
                                <p v-if="saveHelp" id="save-help" class="flex-1 text-sm text-muted-foreground">{{ saveHelp }}</p>
                            </div>
                            <p v-if="busy" class="sr-only" role="status">Working…</p>
                        </form>
                    </CardContent>
                </Card>
            </section>
        </div>

        <ReasonDialog
            v-model:open="overrideOpen"
            title="Confirm this is a different person"
            description="Explain how you confirmed that the matching record belongs to a different patient."
            confirm-label="Confirm and continue"
            reason-label="Override reason"
            :min-length="10"
            :suggestions="['Twins with the same name', 'Different person: checked ID card', 'Parent and child with the same name']"
            @confirm="confirmOverride"
        />
    </HmsPage>
</template>
