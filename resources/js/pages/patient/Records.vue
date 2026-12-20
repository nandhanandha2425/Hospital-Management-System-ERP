<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import EmptyState from '@/components/patient/EmptyState.vue';
import LinkNotices from '@/components/patient/LinkNotices.vue';
import Notice from '@/components/patient/Notice.vue';
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalLink } from '@/types/patient';
import { ExternalLink, FileText, FlaskConical, PencilLine, Pill } from 'lucide-vue-next';

/**
 * One lab order. `tests` are released results (`corrected`: those replacing a result shown before);
 * `updating`: released results the lab is correcting, shown without values; printing is off until
 * the doctor releases the correction.
 */
type LabReportRow = {
    id: string;
    date: string | null;
    ready_at: string | null;
    tests: string[];
    corrected: string[];
    updating: string[];
    printable: boolean;
    pending: number;
};

defineProps<{
    prescriptions: Array<{ id: string; date: string | null; doctor: string; medicines: number }>;
    lab_reports: LabReportRow[];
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
                <li
                    v-for="r in lab_reports"
                    :key="r.id"
                    class="flex flex-col gap-3 rounded-xl border border-border bg-card p-4 sm:flex-row sm:items-center"
                >
                    <div class="min-w-0 sm:flex-1">
                        <p class="text-base font-semibold">Tests from {{ r.date }}</p>
                        <ul v-if="r.tests.length" class="mt-1 grid gap-1">
                            <li v-for="(t, i) in r.tests" :key="`ready-${i}`" class="flex flex-wrap items-center gap-2 text-base">
                                {{ t }}
                                <StatusPill v-if="r.corrected.includes(t)" tone="info" :icon="PencilLine">Corrected result</StatusPill>
                            </li>
                        </ul>
                        <Notice v-for="(t, i) in r.updating" :key="`updating-${i}`" class="mt-2">
                            <p class="font-semibold">{{ t }}</p>
                            <p>Being updated. Your doctor will share the new result.</p>
                        </Notice>
                        <p v-if="r.pending > 0" class="mt-1 text-sm text-muted-foreground">
                            {{ r.pending }} more {{ r.pending === 1 ? 'test is' : 'tests are' }} not ready yet
                        </p>
                    </div>
                    <div class="grid gap-1 sm:max-w-60">
                        <a
                            :href="`/patient/records/lab-reports/${r.id}`"
                            target="_blank"
                            rel="noopener"
                            :aria-describedby="r.printable ? undefined : `print-off-${r.id}`"
                            class="inline-flex min-h-12 items-center gap-2 justify-self-start rounded-md border border-input px-4 text-base font-semibold text-primary hover:bg-accent"
                        >
                            <ExternalLink class="size-4" aria-hidden="true" />
                            {{ r.printable ? 'View or print' : 'View report' }}
                        </a>
                        <p v-if="!r.printable" :id="`print-off-${r.id}`" class="text-sm text-muted-foreground">
                            Printing is turned off until your doctor shares the new result.
                        </p>
                    </div>
                </li>
            </ul>
            <EmptyState v-else :icon="FlaskConical" title="No lab reports yet" class="mt-3">
                Your lab results show here after your doctor has reviewed them.
            </EmptyState>
        </section>
    </PatientLayout>
</template>
