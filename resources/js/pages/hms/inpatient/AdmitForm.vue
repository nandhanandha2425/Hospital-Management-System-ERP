<script setup lang="ts">
import FormField from '@/components/hms/FormField.vue';
import PatientPicker from '@/components/hms/scheduling/PatientPicker.vue';
import type { PatientOption } from '@/components/hms/scheduling/types';
import { selectClass, textareaClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { BedDouble } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { groupBeds, type FreeBed } from './types';

const props = defineProps<{
    patient: PatientOption | null;
    available_beds: FreeBed[];
    selected_bed_id: number | null;
    doctors: Array<{ id: number; name: string }>;
    endpoints: { patient_search: string; store: string; ward: string };
}>();

const patient = ref(props.patient);
const form = useForm({
    patient_id: props.patient?.id ?? '',
    bed_id: props.selected_bed_id ?? '',
    attending_doctor_id: '',
    reason: '',
});
watch(patient, (selected) => {
    form.patient_id = selected?.id ?? '';
    form.clearErrors('patient_id');
});

const groups = computed(() => groupBeds(props.available_beds));
const ready = computed(() => Boolean(patient.value && form.bed_id && form.reason.trim().length >= 5));

function admit() {
    // One click, one admission: ignore clicks while the request is in flight.
    if (ready.value && !form.processing) form.post(props.endpoints.store);
}
</script>

<template>
    <HmsPage
        title="Admit a patient"
        :breadcrumbs="[
            { title: 'Ward and beds', href: endpoints.ward },
            { title: 'Admit a patient', href: '/admissions/create' },
        ]"
    >
        <Card>
            <CardHeader>
                <CardTitle class="text-lg">Admit to a bed</CardTitle>
                <CardDescription>Choose a registered patient and a free bed. A patient can be in only one bed at a time.</CardDescription>
            </CardHeader>
            <CardContent>
                <form class="grid gap-5" @submit.prevent="admit">
                    <div class="grid items-start gap-5 md:grid-cols-2">
                        <PatientPicker v-model="patient" :endpoint="endpoints.patient_search" :error="form.errors.patient_id" />
                        <FormField id="admit-bed" label="Bed" required :error="form.errors.bed_id">
                            <template #default="{ id, aria }">
                                <select :id="id" v-model="form.bed_id" v-bind="aria" :class="[selectClass, 'h-11']" required>
                                    <option value="" disabled>{{ available_beds.length ? 'Choose a free bed' : 'No free beds' }}</option>
                                    <optgroup v-for="group in groups" :key="group.ward" :label="group.ward">
                                        <option v-for="bed in group.beds" :key="bed.id" :value="bed.id">{{ group.ward }} / {{ bed.code }}</option>
                                    </optgroup>
                                </select>
                            </template>
                        </FormField>
                        <FormField
                            id="admit-doctor"
                            label="Attending doctor"
                            hint="Optional. Can be left empty if not decided yet."
                            :error="form.errors.attending_doctor_id"
                        >
                            <template #default="{ id, aria }">
                                <select :id="id" v-model="form.attending_doctor_id" v-bind="aria" :class="[selectClass, 'h-11']">
                                    <option value="">Not assigned</option>
                                    <option v-for="doctor in doctors" :key="doctor.id" :value="doctor.id">{{ doctor.name }}</option>
                                </select>
                            </template>
                        </FormField>
                    </div>
                    <FormField
                        id="admit-reason"
                        label="Reason for admission"
                        required
                        hint="Short and plain, for example: fever and breathlessness. At least 5 characters."
                        :error="form.errors.reason"
                    >
                        <template #default="{ id, aria }">
                            <textarea :id="id" v-model="form.reason" v-bind="aria" rows="3" maxlength="500" :class="textareaClass" required />
                        </template>
                    </FormField>

                    <div class="flex flex-wrap gap-2 border-t pt-4">
                        <Button type="submit" class="h-11" :disabled="!ready || form.processing">
                            <BedDouble aria-hidden="true" />
                            {{ form.processing ? 'Admitting…' : 'Admit patient' }}
                        </Button>
                        <Button as-child variant="outline" class="h-11"><Link :href="endpoints.ward">Back to ward</Link></Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    </HmsPage>
</template>
