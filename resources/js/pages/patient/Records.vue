<script setup lang="ts">
import EmptyState from '@/components/patient/EmptyState.vue';
import LinkNotices from '@/components/patient/LinkNotices.vue';
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalLink } from '@/types/patient';
import { ExternalLink, FileText, FlaskConical, Pill } from 'lucide-vue-next';

defineProps<{
    prescriptions: Array<{ id: string; date: string | null; doctor: string; medicines: number }>;
    lab_reports: Array<{ id: string; date: string | null; ready_at: string | null; tests: string[]; pending: number }>;
    links: PortalLink[];
}>();
</script>

<template>
    <PatientLayout title="Reports and prescriptions">
        <h1 class="text-2xl font-semibold">Reports & prescriptions</h1>
        <p class="mt-2 text-base text-muted-foreground">
            Only prescriptions your doctor has signed and lab results your doctor has reviewed and released appear here. They open in a new tab, where
            you can print or save them.
        </p>

        <LinkNotices :links="links" class="mt-4" />

        <section class="mt-6" aria-labelledby="rx-heading">
            <h2 id="rx-heading" class="flex items-center gap-2 text-lg font-semibold">
                <Pill class="size-5 text-primary" aria-hidden="true" />
                Prescriptions
            </h2>
            <ul v-if="prescriptions.length" class="mt-3 grid gap-3">
                <li v-for="p in prescriptions" :key="p.id" class="flex flex-wrap items-center gap-3 rounded-xl border border-border bg-card p-4">
                    <div class="min-w-0 flex-1">
                        <p class="text-base font-semibold">{{ p.date }}</p>
                        <p class="text-base">{{ p.doctor }}</p>
                        <p class="text-sm text-muted-foreground">{{ p.medicines }} {{ p.medicines === 1 ? 'medicine' : 'medicines' }}</p>
                    </div>
                    <a
                        :href="`/patient/records/prescriptions/${p.id}`"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex min-h-12 items-center gap-2 rounded-md border border-input px-4 text-base font-semibold text-primary hover:bg-accent"
                    >
                        <ExternalLink class="size-4" aria-hidden="true" />
                        View or print
                    </a>
                </li>
            </ul>
            <EmptyState v-else :icon="FileText" title="No prescriptions yet" class="mt-3">
                After your doctor signs a prescription, it shows here.
            </EmptyState>
        </section>

        <section class="mt-8" aria-labelledby="lab-heading">
            <h2 id="lab-heading" class="flex items-center gap-2 text-lg font-semibold">
                <FlaskConical class="size-5 text-primary" aria-hidden="true" />
                Lab reports
            </h2>
            <ul v-if="lab_reports.length" class="mt-3 grid gap-3">
                <li v-for="r in lab_reports" :key="r.id" class="flex flex-wrap items-center gap-3 rounded-xl border border-border bg-card p-4">
                    <div class="min-w-0 flex-1">
                        <p class="text-base font-semibold">Tests from {{ r.date }}</p>
                        <p class="text-base">{{ r.tests.join(', ') }}</p>
                        <p v-if="r.pending > 0" class="text-sm text-muted-foreground">
                            {{ r.pending }} more {{ r.pending === 1 ? 'test is' : 'tests are' }} not ready yet
                        </p>
                    </div>
                    <a
                        :href="`/patient/records/lab-reports/${r.id}`"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex min-h-12 items-center gap-2 rounded-md border border-input px-4 text-base font-semibold text-primary hover:bg-accent"
                    >
                        <ExternalLink class="size-4" aria-hidden="true" />
                        View or print
                    </a>
                </li>
            </ul>
            <EmptyState v-else :icon="FlaskConical" title="No lab reports yet" class="mt-3">
                Your lab results show here after your doctor has reviewed them.
            </EmptyState>
        </section>
    </PatientLayout>
</template>
