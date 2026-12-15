<script setup lang="ts">
import FormField from '@/components/hms/FormField.vue';
import PatientPicker from '@/components/hms/scheduling/PatientPicker.vue';
import type { DoctorOption, PatientOption } from '@/components/hms/scheduling/types';
import { selectClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { LogIn } from 'lucide-vue-next';
import { ref, watch } from 'vue';

const props = defineProps<{
    patient: PatientOption | null;
    doctors: DoctorOption[];
    endpoints: { desk: string; patient_search: string; store: string };
}>();

const patient = ref(props.patient);
const form = useForm({
    patient_id: props.patient?.id ?? '',
    doctor_id: props.doctors.length === 1 ? props.doctors[0].id : '',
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
});

function checkIn() {
    if (patient.value && form.doctor_id && !form.processing) form.post(props.endpoints.store);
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
                        <FormField id="walk-in-doctor" label="Doctor" required :error="form.errors.doctor_id">
                            <template #default="{ id, aria }">
                                <select :id="id" v-model="form.doctor_id" v-bind="aria" :class="[selectClass, 'h-11']" required>
                                    <option value="" disabled>{{ doctors.length ? 'Choose a doctor' : 'No doctors available' }}</option>
                                    <option v-for="doctor in doctors" :key="doctor.id" :value="doctor.id">
                                        {{ doctor.name }}{{ doctor.department ? ` (${doctor.department})` : '' }}
                                    </option>
                                </select>
                            </template>
                        </FormField>
                    </div>

                    <div class="flex flex-wrap gap-2 border-t pt-4">
                        <Button type="submit" class="h-11" :disabled="!patient || !form.doctor_id || form.processing">
                            <LogIn aria-hidden="true" />
                            {{ form.processing ? 'Checking in…' : 'Check in and issue token' }}
                        </Button>
                        <Button as-child variant="outline" class="h-11"><Link :href="endpoints.desk">Back to OPD desk</Link></Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    </HmsPage>
</template>
