<script setup lang="ts">
import Notice from '@/components/patient/Notice.vue';
import StepHeader from '@/components/patient/StepHeader.vue';
import { Button } from '@/components/ui/button';
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalDoctor } from '@/types/patient';
import { Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, CheckCircle2, LoaderCircle } from 'lucide-vue-next';

const props = defineProps<{
    doctor: PortalDoctor;
    slot: { start: string; date_label: string; time_label: string };
    patient: { name: string; uhid: string } | null;
    visit_type: string;
    notice: string | null;
    new_branch: boolean;
}>();

const form = useForm({ doctor_id: props.doctor.id, branch_id: props.doctor.branch_id, slot_start: props.slot.start });

function confirm() {
    form.post('/patient/book', { preserveScroll: true });
}
</script>

<template>
    <PatientLayout title="Review and confirm">
        <StepHeader :step="3" title="Review and confirm" />

        <div class="rounded-xl border-2 border-primary/40 bg-card p-4">
            <dl class="grid gap-3 text-base sm:grid-cols-[9rem_1fr]">
                <dt class="text-muted-foreground">Patient</dt>
                <dd v-if="patient" class="font-semibold">
                    {{ patient.name }} <span class="font-normal text-muted-foreground">· UHID {{ patient.uhid }}</span>
                </dd>
                <dd v-else-if="new_branch">Your record at this branch is created when you confirm.</dd>
                <dd v-else>Waiting for Reception to confirm your details</dd>
                <dt class="text-muted-foreground">Doctor</dt>
                <dd class="font-semibold">{{ doctor.name }}</dd>
                <dt class="text-muted-foreground">Specialty</dt>
                <dd>{{ doctor.specialty }}</dd>
                <dt class="text-muted-foreground">Branch</dt>
                <dd>{{ doctor.branch }}</dd>
                <dt class="text-muted-foreground">Date</dt>
                <dd class="font-semibold">{{ slot.date_label }}</dd>
                <dt class="text-muted-foreground">Time</dt>
                <dd class="text-xl font-bold text-primary">{{ slot.time_label }}</dd>
                <dt class="text-muted-foreground">Visit</dt>
                <dd>{{ visit_type }}</dd>
            </dl>
        </div>

        <Notice v-if="notice" tone="warning" class="mt-4">{{ notice }}</Notice>
        <Notice v-if="form.errors.slot_start" tone="danger" role="alert" class="mt-4">{{ form.errors.slot_start }}</Notice>

        <div class="mt-6 grid gap-3">
            <Button v-if="!notice" class="h-14 w-full text-lg" :disabled="form.processing" @click="confirm">
                <LoaderCircle v-if="form.processing" class="animate-spin" />
                <CheckCircle2 v-else class="!size-5" />
                Confirm booking
            </Button>
            <Link
                :href="`/patient/book/doctors/${doctor.id}?branch=${doctor.branch_id}`"
                class="inline-flex min-h-12 items-center justify-center gap-2 rounded-md border border-input px-4 text-base font-semibold hover:bg-accent"
            >
                <ArrowLeft class="size-5" aria-hidden="true" />
                Choose a different time
            </Link>
        </div>

        <p class="mt-6 text-base text-muted-foreground">You pay at the hospital. Reception gives you your queue token when you arrive.</p>
    </PatientLayout>
</template>
