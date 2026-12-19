<script setup lang="ts">
import { formatDateLong, formatTime } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import { fillTemplate, getJson } from '@/components/hms/scheduling/api';
import PatientPicker from '@/components/hms/scheduling/PatientPicker.vue';
import SlotGrid from '@/components/hms/scheduling/SlotGrid.vue';
import SpecialtyFilter from '@/components/hms/scheduling/SpecialtyFilter.vue';
import type { AppointmentRow, BookAppointmentProps, PatientOption, SlotView, VisitType } from '@/components/hms/scheduling/types';
import StatusPill from '@/components/hms/StatusPill.vue';
import { selectClass, textareaClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useSpecialtyFilter } from '@/composables/useSpecialtyFilter';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router, usePage } from '@inertiajs/vue3';
import { CalendarClock, CalendarPlus, Globe, UserX, XCircle } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

/**
 * Book, cancel and reschedule OPD appointments, and see the day's list.
 * Page title is static; patient names appear only inside the page, never in titles or URLs.
 * The server enforces every rule (branch, schedule, double booking); the UI is a convenience.
 */
const props = defineProps<BookAppointmentProps>();

const page = usePage();
const permissions = computed(() => (page.props.auth as { permissions?: string[] }).permissions ?? []);
const can = (permission: string) => permissions.value.includes(permission);
const errors = computed(() => page.props.errors as Record<string, string | undefined>);

const crumbs = [{ title: 'Appointments', href: '/appointments' }];

/* ------------------------------ Form state ------------------------------ */

const patient = ref<PatientOption | null>(props.patient ?? null);
watch(
    () => props.patient,
    (selected) => {
        patient.value = selected ?? null;
    },
);
const doctorId = ref(props.doctor_id || (props.doctors.length === 1 ? props.doctors[0].id : ''));
const doctorList = computed(() => props.doctors);
const { specialty, specialties, hasUnassigned, available: filterAvailable, filtered: filteredDoctors } = useSpecialtyFilter(doctorList);
// Changing the specialty never keeps a doctor who is no longer listed selected.
watch(specialty, () => {
    if (doctorId.value && !filteredDoctors.value.some((d) => d.id === doctorId.value)) doctorId.value = '';
});
const date = ref(props.date || props.today);
const visitType = ref<VisitType>('new');
const notes = ref('');
const allowRepeat = ref(false);
const selectedSlot = ref<string | null>(null);
const slots = ref<SlotView[]>([]);
const loadingSlots = ref(false);
const slotsFailed = ref(false);
const submitting = ref(false);

/** The appointment being moved, when rescheduling. The patient stays the same. */
const rescheduling = ref<AppointmentRow | null>(null);
const cancelling = ref<AppointmentRow | null>(null);
const confirmReschedule = ref(false);

const isRescheduling = computed(() => rescheduling.value !== null);
const needsRepeatConfirmation = computed(() => Boolean(errors.value.patient_id) && /already has an appointment/i.test(errors.value.patient_id ?? ''));
const canSubmit = computed(
    () => !submitting.value && selectedSlot.value !== null && doctorId.value !== '' && (isRescheduling.value || patient.value !== null),
);

const selectedDoctor = computed(() => props.doctors.find((d) => d.id === doctorId.value));
const slotPatientId = computed(() => rescheduling.value?.patient.id ?? patient.value?.id);

/* -------------------------------- Slots --------------------------------- */

let slotRequest = 0;

async function loadSlots() {
    const request = ++slotRequest;
    selectedSlot.value = null;
    slotsFailed.value = false;

    if (!doctorId.value || !date.value) {
        slots.value = [];
        loadingSlots.value = false;
        return;
    }

    loadingSlots.value = true;
    try {
        const params = { doctor_id: doctorId.value, date: date.value };
        const body = await getJson<{ slots: SlotView[] }>(
            props.endpoints.slots,
            slotPatientId.value ? { ...params, patient_id: String(slotPatientId.value) } : params,
        );
        if (request === slotRequest) slots.value = body.slots;
    } catch {
        if (request === slotRequest) {
            slots.value = [];
            slotsFailed.value = true;
        }
    } finally {
        if (request === slotRequest) loadingSlots.value = false;
    }
}

/** Reload the day list (partial reload) and the slot grid for the chosen doctor and date. */
function refreshAll() {
    router.get(
        props.endpoints.list,
        { date: date.value, doctor_id: doctorId.value || undefined },
        { only: ['appointments', 'date', 'doctor_id'], preserveState: true, preserveScroll: true, replace: true },
    );
}

watch([doctorId, date], refreshAll);
watch([doctorId, date, slotPatientId], loadSlots);
onMounted(loadSlots);
onBeforeUnmount(() => slotRequest++);

/* ------------------------------- Booking -------------------------------- */

function onSuccess() {
    patient.value = null;
    notes.value = '';
    allowRepeat.value = false;
    visitType.value = 'new';
    rescheduling.value = null;
    loadSlots();
}

function book() {
    if (!canSubmit.value || !patient.value) return;
    router.post(
        props.endpoints.book,
        {
            patient_id: patient.value.id,
            doctor_id: doctorId.value,
            slot_start: selectedSlot.value,
            visit_type: visitType.value,
            allow_same_day_repeat: allowRepeat.value,
            notes: notes.value.trim() || undefined,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (submitting.value = true),
            onFinish: () => (submitting.value = false),
            onSuccess,
            // A conflict means somebody else took the slot: show what is free now.
            onError: () => loadSlots(),
        },
    );
}

function startReschedule(row: AppointmentRow) {
    rescheduling.value = row;
    patient.value = null;
    doctorId.value = row.doctor.id;
    date.value = row.slot_start.slice(0, 10);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function stopReschedule() {
    rescheduling.value = null;
}

function reschedule(reason: string) {
    const row = rescheduling.value;
    if (!row || !selectedSlot.value) return;
    router.post(
        fillTemplate(props.endpoints.reschedule, 'appointment', row.id),
        { slot_start: selectedSlot.value, doctor_id: doctorId.value, reason, allow_same_day_repeat: allowRepeat.value },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (submitting.value = true),
            onFinish: () => (submitting.value = false),
            onSuccess,
            onError: () => loadSlots(),
        },
    );
}

function cancelAppointment(reason: string) {
    const row = cancelling.value;
    if (!row) return;
    router.post(
        fillTemplate(props.endpoints.cancel, 'appointment', row.id),
        { reason },
        { preserveScroll: true, preserveState: true, onSuccess: () => loadSlots(), onError: () => loadSlots() },
    );
    cancelling.value = null;
}

function markNoShow(row: AppointmentRow) {
    router.post(
        fillTemplate(props.endpoints.no_show, 'appointment', row.id),
        {},
        { preserveScroll: true, preserveState: true, onSuccess: () => loadSlots() },
    );
}

const cancelOpen = computed({
    get: () => cancelling.value !== null,
    set: (v: boolean) => {
        if (!v) cancelling.value = null;
    },
});

/* ------------------------------- List view ------------------------------ */

const statusView: Record<string, { tone: 'info' | 'success' | 'warning' | 'neutral' | 'danger'; label: string }> = {
    booked: { tone: 'info', label: 'Booked' },
    checked_in: { tone: 'success', label: 'Checked in' },
    completed: { tone: 'success', label: 'Completed' },
    cancelled: { tone: 'neutral', label: 'Cancelled' },
    no_show: { tone: 'neutral', label: 'No-show' },
};

function pill(a: AppointmentRow) {
    return a.status === 'booked' && a.is_overdue ? { tone: 'warning' as const, label: 'No-show?' } : statusView[a.status];
}

const visitLabel = (v: VisitType) => (v === 'new' ? 'New visit' : 'Follow-up');
const dayHeading = computed(() => (props.date ? formatDateLong(props.date) : ''));
</script>

<template>
    <HmsPage title="Appointments" :description="`Times are in ${timezone}.`" :breadcrumbs="crumbs" :notice="status">
        <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
            <!-- Booking / rescheduling -->
            <section v-if="can('appointments.create') || isRescheduling" aria-labelledby="book-heading">
                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle id="book-heading" class="flex items-center gap-2 text-lg">
                            <component :is="isRescheduling ? CalendarClock : CalendarPlus" class="size-5" aria-hidden="true" />
                            {{ isRescheduling ? 'Reschedule appointment' : 'Book an appointment' }}
                        </CardTitle>
                        <CardDescription v-if="isRescheduling">
                            Moving the appointment of {{ rescheduling?.patient.full_name }} ({{ rescheduling?.patient.uhid }}) from
                            {{ formatTime(rescheduling?.slot_start) }}. The old appointment stays in the history as cancelled.
                        </CardDescription>
                        <CardDescription v-else>Search the patient, pick a doctor, a day and a free slot.</CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-5">
                        <PatientPicker
                            v-if="!isRescheduling"
                            v-model="patient"
                            :endpoint="endpoints.patient_search"
                            :error="errors.patient_id && !needsRepeatConfirmation ? errors.patient_id : null"
                        />

                        <div class="grid gap-4 sm:grid-cols-2">
                            <SpecialtyFilter
                                v-if="filterAvailable"
                                id="specialty"
                                v-model="specialty"
                                :specialties="specialties"
                                :has-unassigned="hasUnassigned"
                            />
                            <FormField id="doctor" label="Doctor" required :error="errors.doctor_id">
                                <template #default="{ id, aria }">
                                    <select :id="id" v-model="doctorId" v-bind="aria" :class="[selectClass, 'h-11 text-base']">
                                        <option value="" disabled>
                                            {{ filteredDoctors.length ? 'Choose a doctor' : 'No doctors in this specialty' }}
                                        </option>
                                        <option v-for="d in filteredDoctors" :key="d.id" :value="d.id">
                                            {{ d.name }}{{ d.department ? ` (${d.department})` : '' }}
                                        </option>
                                    </select>
                                </template>
                            </FormField>
                            <FormField id="date" label="Date" required>
                                <template #default="{ id, aria }">
                                    <Input :id="id" v-model="date" v-bind="aria" type="date" :max="max_date" class="h-11 text-base" />
                                </template>
                            </FormField>
                        </div>

                        <div>
                            <h3 id="slots-heading" class="mb-2 text-sm font-medium">
                                Slots<span v-if="selectedDoctor"> for {{ selectedDoctor.name }}</span>
                                <span class="text-destructive" aria-hidden="true"> *</span>
                            </h3>
                            <p v-if="slotsFailed" class="mb-2 text-sm font-medium text-destructive" role="alert">
                                The slots could not be loaded. Choose the date again to retry.
                            </p>
                            <SlotGrid
                                v-model="selectedSlot"
                                :slots="slots"
                                :loading="loadingSlots"
                                :empty-text="doctorId ? 'This doctor has no schedule on this day.' : 'Choose a doctor and a date.'"
                                labelledby="slots-heading"
                            />
                            <p v-if="errors.slot_start" class="mt-2 text-sm font-medium text-destructive" role="alert">{{ errors.slot_start }}</p>
                        </div>

                        <template v-if="!isRescheduling">
                            <fieldset class="grid gap-2">
                                <legend class="mb-1 text-sm font-medium">
                                    Visit type <span class="text-destructive" aria-hidden="true">*</span>
                                </legend>
                                <div class="flex flex-wrap gap-2">
                                    <label
                                        v-for="option in [
                                            { value: 'new', label: 'New visit' },
                                            { value: 'follow_up', label: 'Follow-up' },
                                        ]"
                                        :key="option.value"
                                        class="flex min-h-11 cursor-pointer items-center gap-2 rounded-md border px-4 text-base has-[:checked]:border-primary has-[:checked]:bg-primary/10 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring"
                                    >
                                        <input v-model="visitType" type="radio" name="visit-type" :value="option.value" class="size-4" />
                                        {{ option.label }}
                                    </label>
                                </div>
                                <p v-if="errors.visit_type" class="text-sm font-medium text-destructive">{{ errors.visit_type }}</p>
                            </fieldset>

                            <FormField
                                id="notes"
                                label="Note for reception (optional)"
                                hint="Short and non-clinical, for example 'Bring old reports'."
                                :error="errors.notes"
                            >
                                <template #default="{ id, aria }">
                                    <textarea :id="id" v-model="notes" v-bind="aria" rows="2" maxlength="255" :class="textareaClass" />
                                </template>
                            </FormField>
                        </template>

                        <div
                            v-if="needsRepeatConfirmation"
                            class="rounded-md border border-amber-300 bg-amber-50 p-3 text-amber-950 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
                            role="alert"
                        >
                            <p class="text-sm font-medium">{{ errors.patient_id }}</p>
                            <label class="mt-2 flex min-h-11 items-center gap-2 text-sm">
                                <input v-model="allowRepeat" type="checkbox" class="size-4" />
                                Book another appointment with this doctor on the same day anyway
                            </label>
                        </div>
                        <p v-if="errors.appointment" class="text-sm font-medium text-destructive" role="alert">{{ errors.appointment }}</p>

                        <div class="flex flex-wrap gap-2">
                            <Button v-if="!isRescheduling" type="button" class="h-11 px-6 text-base" :disabled="!canSubmit" @click="book">
                                <CalendarPlus aria-hidden="true" />
                                Confirm booking
                            </Button>
                            <template v-else>
                                <Button type="button" class="h-11 px-6 text-base" :disabled="!canSubmit" @click="confirmReschedule = true">
                                    <CalendarClock aria-hidden="true" />
                                    Move appointment
                                </Button>
                                <Button type="button" variant="outline" class="h-11 px-6 text-base" @click="stopReschedule">Keep current time</Button>
                            </template>
                        </div>
                    </CardContent>
                </Card>
            </section>

            <!-- Day list -->
            <section :class="can('appointments.create') || isRescheduling ? '' : 'xl:col-span-2'" aria-labelledby="day-heading">
                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle id="day-heading" class="text-lg">Appointments on {{ dayHeading }}</CardTitle>
                        <CardDescription>{{ appointments.length }} on the list{{ doctor_id ? '' : ' for all doctors' }}.</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <p v-if="!appointments.length" class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">
                            No appointments for this day.
                        </p>
                        <ul v-else class="grid gap-2" aria-label="Appointments">
                            <li
                                v-for="a in appointments"
                                :key="a.id"
                                class="grid gap-2 rounded-lg border bg-card p-3 sm:grid-cols-[4.5rem_minmax(0,1fr)_auto] sm:items-center"
                                :class="a.status === 'cancelled' || a.status === 'no_show' ? 'opacity-75' : ''"
                            >
                                <p class="text-sm font-semibold tabular-nums">{{ formatTime(a.slot_start) }}</p>
                                <div class="min-w-0">
                                    <p class="truncate font-medium">{{ a.patient.full_name }}</p>
                                    <p class="text-xs text-muted-foreground">
                                        <span class="font-mono">{{ a.patient.uhid }}</span> · {{ visitLabel(a.visit_type) }} · {{ a.doctor.name }}
                                    </p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                                    <StatusPill v-if="a.booked_online" tone="info" :icon="Globe">Online</StatusPill>
                                    <StatusPill :tone="pill(a).tone">{{ pill(a).label }}</StatusPill>
                                    <template v-if="a.status === 'booked'">
                                        <Button
                                            v-if="can('appointments.edit')"
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            class="h-9"
                                            :aria-label="`Reschedule the ${formatTime(a.slot_start)} appointment of ${a.patient.full_name}`"
                                            @click="startReschedule(a)"
                                        >
                                            <CalendarClock aria-hidden="true" />
                                            Reschedule
                                        </Button>
                                        <Button
                                            v-if="can('appointments.cancel')"
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            class="h-9"
                                            :aria-label="`Cancel the ${formatTime(a.slot_start)} appointment of ${a.patient.full_name}`"
                                            @click="cancelling = a"
                                        >
                                            <XCircle aria-hidden="true" />
                                            Cancel
                                        </Button>
                                        <Button
                                            v-if="a.is_overdue && can('appointments.edit')"
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            class="h-9"
                                            :aria-label="`Mark the ${formatTime(a.slot_start)} appointment of ${a.patient.full_name} as no-show`"
                                            @click="markNoShow(a)"
                                        >
                                            <UserX aria-hidden="true" />
                                            No-show
                                        </Button>
                                    </template>
                                </div>
                            </li>
                        </ul>
                        <p class="mt-3 text-xs text-muted-foreground">
                            Booked appointments become no-show {{ no_show_grace_minutes }} minutes after the slot ends if the patient has not checked
                            in.
                        </p>
                    </CardContent>
                </Card>
            </section>
        </div>

        <ReasonDialog
            v-model:open="cancelOpen"
            title="Cancel appointment"
            description="The slot becomes free again. The reason is saved in the audit log."
            confirm-label="Cancel appointment"
            reason-label="Reason for cancelling"
            :min-length="3"
            :suggestions="['Patient asked to cancel', 'Doctor unavailable', 'Booked by mistake']"
            destructive
            @confirm="cancelAppointment"
        />
        <ReasonDialog
            v-model:open="confirmReschedule"
            title="Move appointment"
            description="The old appointment is kept as cancelled and a new one is booked. The reason is saved in the audit log."
            confirm-label="Move appointment"
            reason-label="Reason for moving"
            :min-length="3"
            :suggestions="['Patient asked for another time', 'Doctor unavailable']"
            @confirm="reschedule"
        />
    </HmsPage>
</template>
