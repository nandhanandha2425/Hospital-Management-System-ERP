<script setup lang="ts">
import FormField from '@/components/hms/FormField.vue';
import PatientPicker from '@/components/hms/scheduling/PatientPicker.vue';
import SpecialtyFilter from '@/components/hms/scheduling/SpecialtyFilter.vue';
import type { DoctorOption, PatientOption } from '@/components/hms/scheduling/types';
import { selectClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { useSpecialtyFilter } from '@/composables/useSpecialtyFilter';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { CalendarCheck, LogIn } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface BookedAppointment {
    id: string;
    patient_id: string;
    doctor_id: string;
    doctor_name: string | null;
    slot_start: string;
    check_in_opens_at: string;
    check_in_url: string;
}

const props = defineProps<{
    patient: PatientOption | null;
    doctors: DoctorOption[];
    booked_appointments?: BookedAppointment[];
    endpoints: { desk: string; patient_search: string; store: string };
}>();

const patient = ref(props.patient);
const form = useForm({
    patient_id: props.patient?.id ?? '',
    doctor_id: props.doctors.length === 1 ? props.doctors[0].id : '',
});
const doctorList = computed(() => props.doctors);
const { specialty, specialties, hasUnassigned, available: filterAvailable, filtered: filteredDoctors } = useSpecialtyFilter(doctorList);
// Changing the specialty never keeps a doctor who is no longer listed selected.
watch(specialty, () => {
    if (form.doctor_id && !filteredDoctors.value.some((d) => String(d.id) === String(form.doctor_id))) form.doctor_id = '';
});

watch(
    () => props.patient,
    (selected) => {
        patient.value = selected;
    },
);
watch(patient, (selected) => {
    form.patient_id = selected?.id ?? '';
    form.clearErrors('patient_id');
    // A different patient may have a booked appointment today: fetch just that list.
    if (selected)
        router.get(
            '/opd/walk-in',
            { patient_id: selected.id },
            { only: ['booked_appointments'], preserveState: true, preserveScroll: true, replace: true },
        );
});

/** Today's booked appointments of the chosen patient with the chosen doctor. */
const bookedWithDoctor = computed(() =>
    (props.booked_appointments ?? []).filter(
        (a) => String(a.patient_id) === String(patient.value?.id) && String(a.doctor_id) === String(form.doctor_id),
    ),
);
const opensNow = (a: BookedAppointment) => new Date(a.check_in_opens_at).getTime() <= Date.now();
/** The appointment to check in: booked, today, with this doctor, and its check-in window is open. */
const eligible = computed(() => bookedWithDoctor.value.find(opensNow) ?? null);
const waiting = computed(() => (eligible.value ? null : (bookedWithDoctor.value[0] ?? null)));
const time = (iso: string) => new Date(iso).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Kolkata' });

const booking = useForm({ return: 'desk' });
function checkInBooked() {
    if (eligible.value && !booking.processing) booking.post(eligible.value.check_in_url);
}

function checkIn() {
    if (patient.value && form.doctor_id && !form.processing && !booking.processing) form.post(props.endpoints.store);
}
</script>

<template>
    <HmsPage
        title="Walk-in check-in"
        :breadcrumbs="[
            { title: 'OPD desk', href: endpoints.desk },
            { title: 'Walk-in check-in', href: '/opd/walk-in' },
        ]"
    >
        <Card>
            <CardHeader>
                <CardTitle class="text-lg">Add a patient to the queue</CardTitle>
                <CardDescription>Select a registered patient and the doctor they will see today.</CardDescription>
            </CardHeader>
            <CardContent>
                <form class="grid gap-5" @submit.prevent="checkIn">
                    <div class="grid items-start gap-5 md:grid-cols-2">
                        <PatientPicker v-model="patient" :endpoint="endpoints.patient_search" :error="form.errors.patient_id" />
                        <div class="grid gap-5">
                            <SpecialtyFilter
                                v-if="filterAvailable"
                                id="walk-in-specialty"
                                v-model="specialty"
                                :specialties="specialties"
                                :has-unassigned="hasUnassigned"
                            />
                            <FormField id="walk-in-doctor" label="Doctor" required :error="form.errors.doctor_id">
                                <template #default="{ id, aria }">
                                    <select :id="id" v-model="form.doctor_id" v-bind="aria" :class="[selectClass, 'h-11']" required>
                                        <option value="" disabled>
                                            {{ filteredDoctors.length ? 'Choose a doctor' : 'No doctors in this specialty' }}
                                        </option>
                                        <option v-for="doctor in filteredDoctors" :key="doctor.id" :value="doctor.id">
                                            {{ doctor.name }}{{ doctor.department ? ` (${doctor.department})` : '' }}
                                        </option>
                                    </select>
                                </template>
                            </FormField>
                        </div>
                    </div>

                    <p
                        v-if="eligible"
                        class="rounded-md border border-primary/40 bg-accent px-4 py-3 text-sm"
                        role="status"
                        data-testid="booked-appointment-notice"
                    >
                        <strong>{{ patient?.name }}</strong> has a booked appointment with {{ eligible.doctor_name }} at
                        {{ time(eligible.slot_start) }} today. Check that in, so no second token is issued.
                    </p>
                    <p v-else-if="waiting" class="rounded-md border px-4 py-3 text-sm text-muted-foreground" role="status">
                        {{ patient?.name }} has a booked appointment with {{ waiting.doctor_name }} at {{ time(waiting.slot_start) }}. Check-in for it
                        opens at {{ time(waiting.check_in_opens_at) }}. You can still add a walk-in now.
                    </p>

                    <div class="flex flex-wrap gap-2 border-t pt-4">
                        <Button v-if="eligible" type="button" class="h-11" :disabled="booking.processing" @click="checkInBooked">
                            <CalendarCheck aria-hidden="true" />
                            {{ booking.processing ? 'Checking in…' : 'Check in booked appointment' }}
                        </Button>
                        <Button
                            type="submit"
                            class="h-11"
                            :variant="eligible ? 'outline' : 'default'"
                            :disabled="!patient || !form.doctor_id || form.processing || booking.processing"
                        >
                            <LogIn aria-hidden="true" />
                            {{ form.processing ? 'Checking in…' : eligible ? 'Continue as walk-in' : 'Check in and issue token' }}
                        </Button>
                        <Button as-child variant="outline" class="h-11"><Link :href="endpoints.desk">Back to OPD desk</Link></Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    </HmsPage>
</template>
