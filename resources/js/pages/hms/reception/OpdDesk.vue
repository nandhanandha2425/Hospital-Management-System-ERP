<script setup lang="ts">
import { formatDateLong, formatTime, formatWait } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import { fillTemplate } from '@/components/hms/scheduling/api';
import StatusPill from '@/components/hms/StatusPill.vue';
import { selectClass } from '@/components/hms/styles';
import { useAction } from '@/components/hms/useAction';
import { usePolling } from '@/components/hms/usePolling';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import type { AppointmentRow, DoctorQueue, OpdDeskProps, QueueEntry, QueueStatus } from '@/types/hms';
import { ArrowDown, ArrowUp, CalendarPlus, Footprints, Globe, LogIn, UserX, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

const props = defineProps<OpdDeskProps>();

const { notice, busy, errors, post, visit } = useAction();
const errorMessages = computed(() => Object.values(errors.value));
const permissions = computed(
    () =>
        props.can ?? {
            check_in: !props.endpoints,
            manage_queue: !props.endpoints,
            mark_no_show: !props.endpoints,
            book_appointment: !props.endpoints,
        },
);
usePolling({
    intervalSeconds: () => (props.endpoints ? (props.polling_interval_seconds ?? 0) : 0),
    only: ['date', 'appointments', 'queues', 'generated_at', 'selected_doctor_id'],
});

// Local copies so the preview can show check-in and reorder without a backend. With a backend, props replace them on every reload.
const clone = <T,>(v: T): T => JSON.parse(JSON.stringify(v));
const rows = ref<AppointmentRow[]>(clone(props.appointments));
const queues = ref<DoctorQueue[]>(clone(props.queues));
const doctorId = ref(props.selected_doctor_id);
watch(
    () => props.appointments,
    (v) => (rows.value = clone(v)),
);
watch(
    () => props.queues,
    (v) => (queues.value = clone(v)),
);
watch(
    () => props.selected_doctor_id,
    (id) => {
        doctorId.value = id;
    },
);

const inPreview = computed(() => !props.endpoints);
const visibleRows = computed(() =>
    inPreview.value && doctorId.value !== props.selected_doctor_id ? [] : [...rows.value].sort((a, b) => a.slot_start.localeCompare(b.slot_start)),
);
const selectedDoctor = computed(() => props.doctors.find((d) => d.id === doctorId.value));

function changeDoctor() {
    post(props.endpoints?.select_doctor, { doctor_id: doctorId.value }, 'Change doctor', undefined, {
        only: ['appointments', 'selected_doctor_id', 'queues', 'errors', 'notice'],
    });
}

/* ------------------------ Appointment status ------------------------- */

function statusView(a: AppointmentRow) {
    if (a.status === 'checked_in') return { tone: 'success' as const, label: `Checked in${a.token ? ` · ${a.token}` : ''}` };
    if (a.status === 'no_show') return { tone: 'neutral' as const, label: 'No-show' };
    if (a.is_overdue) return { tone: 'warning' as const, label: 'No-show?' };
    return { tone: 'info' as const, label: 'Booked' };
}

function canCheckIn(a: AppointmentRow): boolean {
    return !a.check_in_opens_at || new Date(a.check_in_opens_at).getTime() <= Date.now();
}

function checkIn(a: AppointmentRow) {
    const url = props.endpoints?.check_in;
    post(url ? fillTemplate(url, 'appointment', a.id) : undefined, {}, 'Check in', () => {
        const q = queues.value.find((x) => x.doctor.id === doctorId.value);
        if (!q) return;
        const token = `T-${String(q.entries.length + 1).padStart(2, '0')}`;
        a.status = 'checked_in';
        a.is_overdue = false;
        a.token = token;
        a.encounter_id = `enc-local-${a.id}`;
        q.entries.push({
            encounter_id: a.encounter_id,
            token,
            patient: a.patient,
            visit_type: a.visit_type,
            arrival_source: 'appointment',
            appointment_time: a.slot_start,
            arrived_at: props.generated_at,
            waiting_minutes: 0,
            status: 'waiting',
            chief_complaint: null,
            vitals: null,
        });
        q.summary.waiting += 1;
    });
}

function markNoShow(a: AppointmentRow) {
    const url = props.endpoints?.mark_no_show;
    post(url ? fillTemplate(url, 'appointment', a.id) : undefined, { return_to_desk: true }, 'Mark no-show', () => {
        a.status = 'no_show';
        a.is_overdue = false;
    });
}

/* ------------------------------ Queues ------------------------------- */

const statusLabel: Record<QueueStatus, string> = { waiting: 'Waiting', called: 'Called', in_consult: 'In consult' };
const statusTone: Record<QueueStatus, 'info' | 'warning' | 'success'> = { waiting: 'info', called: 'warning', in_consult: 'success' };

function arrivalText(e: QueueEntry) {
    return e.arrival_source === 'walk_in'
        ? `Walk-in, arrived ${formatTime(e.arrived_at)}`
        : `Arrived ${formatTime(e.arrived_at)} (appointment ${formatTime(e.appointment_time)})`;
}

function waitingEntries(q: DoctorQueue) {
    return q.entries.filter((e) => e.status === 'waiting');
}
function canMove(q: DoctorQueue, e: QueueEntry, dir: 'up' | 'down') {
    const w = waitingEntries(q);
    const i = w.findIndex((x) => x.encounter_id === e.encounter_id);
    return dir === 'up' ? i > 0 : i >= 0 && i < w.length - 1;
}

const pending = ref<{ doctorId: string; entry: QueueEntry; direction: 'up' | 'down' } | null>(null);
const reasonOpen = computed({
    get: () => pending.value !== null,
    set: (v: boolean) => {
        if (!v) pending.value = null;
    },
});

function askReorder(q: DoctorQueue, e: QueueEntry, direction: 'up' | 'down') {
    pending.value = { doctorId: q.doctor.id, entry: e, direction };
}

function confirmReorder(reason: string) {
    const p = pending.value;
    if (!p) return;
    const url = props.endpoints?.reorder;
    post(url ? fillTemplate(url, 'encounter', p.entry.encounter_id) : undefined, { direction: p.direction, reason }, 'Reorder queue', () => {
        const q = queues.value.find((x) => x.doctor.id === p.doctorId);
        if (!q) return;
        const idx = q.entries.findIndex((x) => x.encounter_id === p.entry.encounter_id);
        const step = p.direction === 'up' ? -1 : 1;
        let j = idx + step;
        while (j >= 0 && j < q.entries.length && q.entries[j].status !== 'waiting') j += step;
        if (idx < 0 || j < 0 || j >= q.entries.length) return;
        [q.entries[idx], q.entries[j]] = [q.entries[j], q.entries[idx]];
    });
    pending.value = null;
}

const cancelling = ref<QueueEntry | null>(null);
const cancelOpen = computed({
    get: () => cancelling.value !== null,
    set: (open: boolean) => {
        if (!open) cancelling.value = null;
    },
});

function confirmCancel(reason: string) {
    if (!cancelling.value || !props.endpoints?.cancel) return;
    post(fillTemplate(props.endpoints.cancel, 'encounter', cancelling.value.encounter_id), { reason }, 'Cancel check-in');
    cancelling.value = null;
}

const summaryLine = (q: DoctorQueue) =>
    `${q.summary.in_consult} in consult · ${q.summary.waiting} waiting · average wait ${q.summary.avg_wait_minutes === null ? 'n/a' : formatWait(q.summary.avg_wait_minutes)}`;
</script>

<template>
    <HmsPage title="OPD desk" :description="formatDateLong(date)" :breadcrumbs="breadcrumbs" :notice="notice ?? props.notice">
        <template #actions>
            <Button v-if="permissions.check_in" type="button" class="h-10" @click="visit(endpoints?.walk_in, 'Walk-in')">
                <Footprints aria-hidden="true" />
                + Walk-in
            </Button>
            <Button
                v-if="permissions.book_appointment"
                type="button"
                variant="outline"
                class="h-10"
                @click="visit(endpoints?.book_appointment, 'Book appointment')"
            >
                <CalendarPlus aria-hidden="true" />
                + Book appointment
            </Button>
        </template>

        <ul v-if="errorMessages.length" class="rounded-md border border-destructive/50 p-3 text-sm text-destructive" role="alert">
            <li v-for="error in errorMessages" :key="error">{{ error }}</li>
        </ul>
        <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
            <!-- Appointments -->
            <section aria-labelledby="appts-heading">
                <Card>
                    <CardHeader class="gap-3 pb-3">
                        <div>
                            <CardTitle id="appts-heading" class="text-lg">Today's appointments</CardTitle>
                            <CardDescription>{{ visibleRows.length }} on the list for {{ selectedDoctor?.name }}.</CardDescription>
                        </div>
                        <div class="max-w-xs">
                            <FormField id="doctor-select" label="Doctor">
                                <template #default="{ id }">
                                    <select
                                        :id="id"
                                        v-model="doctorId"
                                        :class="selectClass"
                                        :disabled="busy || !doctors.length"
                                        @change="changeDoctor"
                                    >
                                        <option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }} ({{ d.department }})</option>
                                    </select>
                                </template>
                            </FormField>
                        </div>
                    </CardHeader>
                    <CardContent>
                        <p v-if="!visibleRows.length" class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">
                            No appointments for this doctor today.
                        </p>
                        <ul v-else class="grid gap-2" aria-label="Appointments">
                            <li
                                v-for="a in visibleRows"
                                :key="a.id"
                                class="grid gap-2 rounded-lg border bg-card p-3 sm:grid-cols-[4.5rem_minmax(0,1fr)_auto] sm:items-center"
                            >
                                <p class="text-sm font-semibold tabular-nums">{{ formatTime(a.slot_start) }}</p>
                                <div class="min-w-0">
                                    <p class="truncate font-medium">{{ a.patient.full_name }}</p>
                                    <p class="text-xs text-muted-foreground">
                                        <span class="font-mono">{{ a.patient.uhid }}</span> · {{ a.visit_type === 'new' ? 'New visit' : 'Follow-up' }}
                                    </p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                                    <StatusPill v-if="a.booked_online" tone="info" :icon="Globe">Online</StatusPill>
                                    <StatusPill :tone="statusView(a).tone">{{ statusView(a).label }}</StatusPill>
                                    <template v-if="a.status === 'booked'">
                                        <Button
                                            v-if="permissions.check_in"
                                            type="button"
                                            size="sm"
                                            class="h-9"
                                            :disabled="busy || !canCheckIn(a)"
                                            :title="canCheckIn(a) ? undefined : `Check-in opens at ${formatTime(a.check_in_opens_at)}`"
                                            :aria-label="`Check in ${a.patient.full_name}`"
                                            @click="checkIn(a)"
                                        >
                                            <LogIn aria-hidden="true" />
                                            Check in
                                        </Button>
                                        <span v-if="permissions.check_in && !canCheckIn(a)" class="text-xs text-muted-foreground">
                                            Check-in opens {{ formatTime(a.check_in_opens_at) }}
                                        </span>
                                        <Button
                                            v-if="a.is_overdue && permissions.mark_no_show"
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            class="h-9"
                                            :disabled="busy"
                                            :aria-label="`Mark ${a.patient.full_name} as no-show`"
                                            @click="markNoShow(a)"
                                        >
                                            <UserX aria-hidden="true" />
                                            Mark no-show
                                        </Button>
                                    </template>
                                </div>
                            </li>
                        </ul>
                    </CardContent>
                </Card>
            </section>

            <!-- Doctor queues -->
            <section aria-labelledby="queues-heading" class="grid gap-4">
                <h2 id="queues-heading" class="text-lg font-semibold leading-none tracking-tight">Doctor queues</h2>
                <Card v-for="q in queues" :key="q.doctor.id" :class="q.doctor.id === doctorId ? 'border-primary/60' : ''">
                    <CardHeader class="pb-2">
                        <CardTitle class="text-base"
                            >{{ q.doctor.name }} <span class="text-sm font-normal text-muted-foreground">· {{ q.doctor.department }}</span></CardTitle
                        >
                        <CardDescription class="font-medium text-foreground">{{ summaryLine(q) }}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <p v-if="!q.entries.length" class="text-sm text-muted-foreground">No patients checked in yet.</p>
                        <ol v-else class="grid gap-2" :aria-label="`Queue for ${q.doctor.name}`">
                            <li
                                v-for="e in q.entries"
                                :key="e.encounter_id"
                                class="grid gap-2 rounded-lg border bg-card p-3 sm:grid-cols-[3.5rem_minmax(0,1fr)_auto] sm:items-center"
                            >
                                <span
                                    class="inline-flex h-9 w-14 items-center justify-center rounded-md border bg-muted font-mono text-sm font-bold"
                                    >{{ e.token }}</span
                                >
                                <div class="min-w-0">
                                    <p class="truncate font-medium">{{ e.patient.full_name }}</p>
                                    <p class="text-xs text-muted-foreground">{{ arrivalText(e) }}</p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ e.status === 'in_consult' ? 'In consultation' : `Waiting ${formatWait(e.waiting_minutes)}` }}
                                    </p>
                                </div>
                                <div class="flex items-center gap-2 sm:justify-end">
                                    <StatusPill :tone="statusTone[e.status]">{{ statusLabel[e.status] }}</StatusPill>
                                    <div
                                        v-if="e.status === 'waiting' && permissions.manage_queue"
                                        class="flex gap-1"
                                        role="group"
                                        :aria-label="`Queue actions for ${e.patient.full_name}`"
                                    >
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            class="size-9"
                                            :disabled="busy || !canMove(q, e, 'up')"
                                            :aria-label="`Move ${e.patient.full_name} (${e.token}) earlier in the queue`"
                                            @click="askReorder(q, e, 'up')"
                                        >
                                            <ArrowUp aria-hidden="true" />
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            class="size-9"
                                            :disabled="busy || !canMove(q, e, 'down')"
                                            :aria-label="`Move ${e.patient.full_name} (${e.token}) later in the queue`"
                                            @click="askReorder(q, e, 'down')"
                                        >
                                            <ArrowDown aria-hidden="true" />
                                        </Button>
                                        <Button
                                            v-if="endpoints?.cancel"
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            class="size-9"
                                            :disabled="busy"
                                            :aria-label="`Cancel check-in for ${e.patient.full_name} (${e.token})`"
                                            @click="cancelling = e"
                                        >
                                            <X aria-hidden="true" />
                                        </Button>
                                    </div>
                                </div>
                            </li>
                        </ol>
                        <p
                            v-if="permissions.manage_queue && q.entries.some((e) => e.status === 'waiting')"
                            class="mt-3 text-xs text-muted-foreground"
                        >
                            Moving a patient earlier or later needs a reason. It is saved in the audit log.
                        </p>
                    </CardContent>
                </Card>
            </section>
        </div>

        <ReasonDialog
            v-model:open="reasonOpen"
            :title="pending?.direction === 'up' ? 'Move patient earlier in the queue' : 'Move patient later in the queue'"
            description="Queue order normally follows token numbers. State why this patient is being moved."
            confirm-label="Confirm move"
            reason-label="Reason for changing the order"
            :min-length="5"
            :suggestions="reorder_reasons"
            @confirm="confirmReorder"
        />
        <ReasonDialog
            v-model:open="cancelOpen"
            title="Cancel check-in"
            description="This removes the patient from the queue. Enter a reason for the audit log."
            confirm-label="Cancel check-in"
            reason-label="Reason for cancelling"
            :min-length="5"
            destructive
            @confirm="confirmCancel"
        />
    </HmsPage>
</template>
