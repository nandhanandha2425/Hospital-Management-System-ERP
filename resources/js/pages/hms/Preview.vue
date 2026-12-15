<script setup lang="ts">
import { computed } from 'vue';
import Consultation from './doctor/Consultation.vue';
import Queue from './doctor/Queue.vue';
import { consultationMock, consultationSignedMock, doctorQueueMock, opdDeskMock, patientSearchMock, vitalsQueueMock } from './mocks';
import VitalsQueue from './nurse/VitalsQueue.vue';
import OpdDesk from './reception/OpdDesk.vue';
import PatientSearch from './reception/PatientSearch.vue';

/**
 * Preview harness: renders one HMS screen with synthetic fixtures and no endpoints (local state only).
 * A backend teammate can expose it behind a local-only route:
 *   Inertia::render('hms/Preview', ['screen' => 'patient-search'])
 * Screens: patient-search | opd-desk | doctor-queue | consultation | consultation-signed | vitals-queue
 */
const props = defineProps<{ screen: string }>();

const screens = {
    'patient-search': [PatientSearch, patientSearchMock],
    'opd-desk': [OpdDesk, opdDeskMock],
    'doctor-queue': [Queue, doctorQueueMock],
    consultation: [Consultation, consultationMock],
    'consultation-signed': [Consultation, consultationSignedMock],
    'vitals-queue': [VitalsQueue, vitalsQueueMock],
} as const;

const current = computed(() => screens[props.screen as keyof typeof screens] ?? screens['patient-search']);
</script>

<template>
    <component :is="current[0]" v-bind="current[1]" />
</template>
