<script setup lang="ts">
import { formatDate } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import { fillTemplate } from '@/components/hms/scheduling/api';
import type { DoctorSchedulesProps, ScheduleWindow } from '@/components/hms/scheduling/types';
import StatusPill from '@/components/hms/StatusPill.vue';
import { selectClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router, useForm } from '@inertiajs/vue3';
import { CalendarOff, Pencil, Plus, RotateCcw, Save } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

/**
 * Weekly template editor for doctors (admin only). Times are hospital wall-clock times.
 * Changing a schedule never changes existing appointments; the server rejects overlapping windows.
 */
const props = defineProps<DoctorSchedulesProps>();

const crumbs = [{ title: 'Doctor schedules', href: '/admin/doctor-schedules' }];

// Monday first, as staff read a week. Server weekday numbers: 0 = Sunday.
const days = [
    { weekday: 1, label: 'Monday' },
    { weekday: 2, label: 'Tuesday' },
    { weekday: 3, label: 'Wednesday' },
    { weekday: 4, label: 'Thursday' },
    { weekday: 5, label: 'Friday' },
    { weekday: 6, label: 'Saturday' },
    { weekday: 0, label: 'Sunday' },
];
const slotLengths = [5, 10, 15, 20, 30, 45, 60];

const doctorId = ref(props.doctors[0]?.id ?? '');
const editing = ref<ScheduleWindow | null>(null);
const deactivating = ref<ScheduleWindow | null>(null);

const form = useForm({
    doctor_id: doctorId.value,
    weekday: 1,
    start_time: '09:00',
    end_time: '13:00',
    slot_minutes: 15,
    valid_from: '',
    valid_to: '',
});

const doctor = computed(() => props.doctors.find((d) => d.id === doctorId.value));
const windows = computed(() => props.schedules.filter((s) => s.doctor_id === doctorId.value));
const byDay = (weekday: number) => windows.value.filter((s) => s.weekday === weekday).sort((a, b) => a.start_time.localeCompare(b.start_time));
const activeWeeklyDays = computed(() => days.filter((d) => byDay(d.weekday).some((s) => s.is_active)).length);

watch(doctorId, (id) => {
    form.doctor_id = id;
    cancelEdit();
});

function slotCount(s: ScheduleWindow): number {
    const minutes = (t: string) => Number(t.slice(0, 2)) * 60 + Number(t.slice(3, 5));
    return Math.floor((minutes(s.end_time) - minutes(s.start_time)) / s.slot_minutes);
}

function validity(s: ScheduleWindow): string {
    if (!s.valid_from && !s.valid_to) return 'No end date';
    return `${s.valid_from ? `From ${formatDate(s.valid_from)}` : 'Until'}${s.valid_to ? `${s.valid_from ? ' to' : ''} ${formatDate(s.valid_to)}` : ' onwards'}`;
}

function startEdit(s: ScheduleWindow) {
    editing.value = s;
    form.clearErrors();
    form.weekday = s.weekday;
    form.start_time = s.start_time;
    form.end_time = s.end_time;
    form.slot_minutes = s.slot_minutes;
    form.valid_from = s.valid_from ?? '';
    form.valid_to = s.valid_to ?? '';
}

function startAdd(weekday: number) {
    cancelEdit();
    form.weekday = weekday;
    document.getElementById('schedule-start')?.focus();
}

function cancelEdit() {
    editing.value = null;
    form.clearErrors();
    form.weekday = 1;
    form.start_time = '09:00';
    form.end_time = '13:00';
    form.slot_minutes = 15;
    form.valid_from = '';
    form.valid_to = '';
}

function save() {
    form.doctor_id = doctorId.value;
    const options = { preserveScroll: true, onSuccess: () => cancelEdit() };
    const payload = form.transform((data) => ({ ...data, valid_from: data.valid_from || null, valid_to: data.valid_to || null }));

    if (editing.value) {
        payload.put(fillTemplate(props.endpoints.update, 'schedule', editing.value.id), options);
    } else {
        payload.post(props.endpoints.store, options);
    }
}

function reactivate(s: ScheduleWindow) {
    router.put(
        fillTemplate(props.endpoints.update, 'schedule', s.id),
        {
            weekday: s.weekday,
            start_time: s.start_time,
            end_time: s.end_time,
            slot_minutes: s.slot_minutes,
            valid_from: s.valid_from,
            valid_to: s.valid_to,
            is_active: true,
        },
        { preserveScroll: true },
    );
}

function confirmDeactivate() {
    const s = deactivating.value;
    if (!s) return;
    router.post(fillTemplate(props.endpoints.deactivate, 'schedule', s.id), {}, { preserveScroll: true });
    deactivating.value = null;
}

const dialogOpen = computed({
    get: () => deactivating.value !== null,
    set: (v: boolean) => {
        if (!v) deactivating.value = null;
    },
});
</script>

<template>
    <HmsPage
        title="Doctor schedules"
        description="Weekly working windows. Patients can be booked only inside an active window."
        :breadcrumbs="crumbs"
        :notice="status"
    >
        <p v-if="!doctors.length" class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">
            No doctors in this branch yet. Add a staff account with the doctor role first.
        </p>

        <div v-else class="grid items-start gap-6 xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
            <section aria-labelledby="week-heading" class="grid gap-4">
                <div class="max-w-sm">
                    <FormField id="schedule-doctor" label="Doctor">
                        <template #default="{ id }">
                            <select :id="id" v-model="doctorId" :class="[selectClass, 'h-11 text-base']">
                                <option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </template>
                    </FormField>
                </div>

                <h2 id="week-heading" class="text-lg font-semibold leading-none tracking-tight">
                    Week of {{ doctor?.name }}
                    <span class="text-sm font-normal text-muted-foreground"
                        >· working on {{ activeWeeklyDays }} {{ activeWeeklyDays === 1 ? 'day' : 'days' }}</span
                    >
                </h2>

                <ol class="grid gap-3 md:grid-cols-2" aria-labelledby="week-heading">
                    <li v-for="day in days" :key="day.weekday">
                        <Card class="h-full">
                            <CardHeader class="flex-row items-center justify-between gap-2 space-y-0 pb-2">
                                <CardTitle class="text-base">{{ day.label }}</CardTitle>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class="h-9"
                                    :aria-label="`Add a window on ${day.label}`"
                                    @click="startAdd(day.weekday)"
                                >
                                    <Plus aria-hidden="true" />
                                    Add
                                </Button>
                            </CardHeader>
                            <CardContent class="grid gap-2">
                                <p v-if="!byDay(day.weekday).length" class="text-sm text-muted-foreground">Not working.</p>
                                <div
                                    v-for="s in byDay(day.weekday)"
                                    :key="s.id"
                                    class="grid gap-2 rounded-md border p-3"
                                    :class="[
                                        !s.is_active ? 'bg-muted/60 text-muted-foreground' : '',
                                        editing?.id === s.id ? 'border-primary ring-1 ring-primary' : '',
                                    ]"
                                >
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <p class="font-semibold tabular-nums">{{ s.start_time }} to {{ s.end_time }}</p>
                                        <StatusPill :tone="s.is_active ? 'success' : 'neutral'">{{ s.is_active ? 'Active' : 'Inactive' }}</StatusPill>
                                    </div>
                                    <p class="text-xs">{{ s.slot_minutes }}-minute slots ({{ slotCount(s) }} per session) · {{ validity(s) }}</p>
                                    <div class="flex flex-wrap gap-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            class="h-9"
                                            :aria-label="`Edit the ${s.start_time} window on ${day.label}`"
                                            @click="startEdit(s)"
                                        >
                                            <Pencil aria-hidden="true" />
                                            Edit
                                        </Button>
                                        <Button
                                            v-if="s.is_active"
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            class="h-9"
                                            :aria-label="`Deactivate the ${s.start_time} window on ${day.label}`"
                                            @click="deactivating = s"
                                        >
                                            <CalendarOff aria-hidden="true" />
                                            Deactivate
                                        </Button>
                                        <Button
                                            v-else
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            class="h-9"
                                            :aria-label="`Reactivate the ${s.start_time} window on ${day.label}`"
                                            @click="reactivate(s)"
                                        >
                                            <RotateCcw aria-hidden="true" />
                                            Reactivate
                                        </Button>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    </li>
                </ol>
            </section>

            <section aria-labelledby="form-heading">
                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle id="form-heading" class="text-lg">{{ editing ? 'Edit window' : 'Add a window' }}</CardTitle>
                        <CardDescription>
                            For {{ doctor?.name }}. Times are hospital time; the window must divide evenly into slots. Split sessions (morning and
                            evening) are separate windows.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form class="grid gap-4" novalidate @submit.prevent="save">
                            <FormField id="schedule-weekday" label="Day" required :error="form.errors.weekday">
                                <template #default="{ id, aria }">
                                    <select :id="id" v-model.number="form.weekday" v-bind="aria" :class="[selectClass, 'h-11 text-base']">
                                        <option v-for="d in days" :key="d.weekday" :value="d.weekday">{{ d.label }}</option>
                                    </select>
                                </template>
                            </FormField>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <FormField id="schedule-start" label="Start" required :error="form.errors.start_time">
                                    <template #default="{ id, aria }">
                                        <Input :id="id" v-model="form.start_time" v-bind="aria" type="time" class="h-11 text-base" />
                                    </template>
                                </FormField>
                                <FormField id="schedule-end" label="End" required :error="form.errors.end_time">
                                    <template #default="{ id, aria }">
                                        <Input :id="id" v-model="form.end_time" v-bind="aria" type="time" class="h-11 text-base" />
                                    </template>
                                </FormField>
                            </div>
                            <FormField id="schedule-slot" label="Slot length" required :error="form.errors.slot_minutes">
                                <template #default="{ id, aria }">
                                    <select :id="id" v-model.number="form.slot_minutes" v-bind="aria" :class="[selectClass, 'h-11 text-base']">
                                        <option v-for="m in slotLengths" :key="m" :value="m">{{ m }} minutes</option>
                                    </select>
                                </template>
                            </FormField>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <FormField id="schedule-from" label="Valid from (optional)" :error="form.errors.valid_from">
                                    <template #default="{ id, aria }">
                                        <Input :id="id" v-model="form.valid_from" v-bind="aria" type="date" class="h-11 text-base" />
                                    </template>
                                </FormField>
                                <FormField id="schedule-to" label="Valid until (optional)" :error="form.errors.valid_to">
                                    <template #default="{ id, aria }">
                                        <Input :id="id" v-model="form.valid_to" v-bind="aria" type="date" class="h-11 text-base" />
                                    </template>
                                </FormField>
                            </div>
                            <p v-if="form.errors.doctor_id" class="text-sm font-medium text-destructive" role="alert">{{ form.errors.doctor_id }}</p>

                            <div class="flex flex-wrap gap-2">
                                <Button type="submit" class="h-11 px-6 text-base" :disabled="form.processing">
                                    <Save aria-hidden="true" />
                                    {{ editing ? 'Save changes' : 'Add window' }}
                                </Button>
                                <Button v-if="editing" type="button" variant="outline" class="h-11 px-6 text-base" @click="cancelEdit">Cancel</Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </section>
        </div>

        <Dialog v-model:open="dialogOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Deactivate this window?</DialogTitle>
                    <DialogDescription>
                        No new appointments can be booked in it. Appointments that are already booked stay as they are, so review them separately.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2 sm:gap-0">
                    <Button type="button" variant="outline" @click="dialogOpen = false">Keep window</Button>
                    <Button type="button" variant="destructive" @click="confirmDeactivate">Deactivate</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </HmsPage>
</template>
