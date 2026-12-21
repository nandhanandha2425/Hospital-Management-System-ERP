<script setup lang="ts">
import { formatDate, formatTime } from '@/components/hms/format';
import ReleaseToPatient from '@/components/hms/labResults/ReleaseToPatient.vue';
import ResultFlag from '@/components/hms/labResults/ResultFlag.vue';
import type { InboxRow } from '@/components/hms/labResults/types';
import StatusPill from '@/components/hms/StatusPill.vue';
import { touchButton } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, router } from '@inertiajs/vue3';
import { AlertOctagon, History, PencilLine, RefreshCw, UserCheck } from 'lucide-vue-next';
import { ref } from 'vue';

/**
 * Approved results for the treating doctor and assigned covering doctor. A result reaches the
 * patient's online account only after the doctor releases it here (or on the result page).
 */
const props = defineProps<{
    to_release: InboxRow[];
    released: InboxRow[];
    generated_at: string;
    breadcrumbs?: Array<{ title: string; href: string }>;
}>();

const notice = ref<string | null>(null);
const refreshing = ref(false);
const when = (iso: string | null) => (iso ? `${formatDate(iso)}, ${formatTime(iso)}` : '');

function refresh() {
    router.reload({ onStart: () => (refreshing.value = true), onFinish: () => (refreshing.value = false) });
}

function onReleased(row: InboxRow) {
    notice.value = `${row.test_name} for ${row.patient.full_name} is now visible to the patient.`;
}
</script>

<template>
    <HmsPage
        title="Lab results"
        description="Approved results for your patients and orders you are covering. Release a result to share it with the patient."
        :breadcrumbs="props.breadcrumbs"
        :notice="notice"
    >
        <template #actions>
            <Button type="button" variant="outline" :class="touchButton" :disabled="refreshing" @click="refresh">
                <RefreshCw :class="refreshing ? 'animate-spin' : ''" aria-hidden="true" />
                {{ refreshing ? 'Refreshing…' : 'Refresh' }}
            </Button>
        </template>

        <section aria-labelledby="to-release-heading" class="grid gap-3">
            <h2 id="to-release-heading" class="text-lg font-semibold">Waiting for you to release ({{ props.to_release.length }})</h2>
            <p v-if="!props.to_release.length" class="rounded-lg border border-dashed p-6 text-center text-muted-foreground">
                Nothing to release. Results appear here after the lab approves them.
            </p>

            <ul v-else class="grid gap-3">
                <li
                    v-for="row in props.to_release"
                    :key="row.result.id"
                    class="grid gap-2 rounded-xl border bg-card p-4 shadow-sm"
                    :class="row.result.critical ? 'border-2 border-red-500 bg-red-50/60 dark:bg-red-950/40' : ''"
                >
                    <p
                        v-if="row.result.critical"
                        class="flex items-center gap-2 text-sm font-bold text-red-900 dark:text-red-100"
                        :aria-label="`Critical result for ${row.patient.full_name}`"
                    >
                        <AlertOctagon class="size-4" aria-hidden="true" /> Critical result
                    </p>
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-base font-semibold leading-tight">{{ row.patient.full_name }}</p>
                            <p class="text-sm text-muted-foreground">
                                <span class="font-mono">{{ row.patient.uhid }}</span> · {{ row.patient.age_label }}
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-1">
                            <StatusPill v-if="!row.viewed" tone="info">New</StatusPill>
                            <StatusPill v-if="row.result.amended" tone="info" :icon="PencilLine">Amended</StatusPill>
                            <StatusPill v-if="row.correction_pending" tone="warning" :icon="History">Correction pending</StatusPill>
                        </div>
                    </div>
                    <p class="flex flex-wrap items-center gap-2">
                        <Link :href="row.show_url" class="font-medium underline underline-offset-4">{{ row.test_name }}</Link>
                        <span class="font-mono text-lg font-semibold">{{ row.result.value }}</span>
                        <span v-if="row.result.unit">{{ row.result.unit }}</span>
                        <ResultFlag :flag="row.result.flag" :label="row.result.flag_label" />
                    </p>
                    <p v-if="row.result.ref_range" class="text-sm text-muted-foreground">Reference range: {{ row.result.ref_range }}</p>
                    <p class="text-xs text-muted-foreground">Approved by {{ row.result.approved_by }} on {{ when(row.result.approved_at) }}</p>
                    <ReleaseToPatient :item="row" :patient-name="row.patient.full_name" @released="onReleased(row)" />
                </li>
            </ul>
        </section>

        <section aria-labelledby="released-heading" class="mt-4 grid gap-3">
            <h2 id="released-heading" class="text-lg font-semibold">Released in the last 30 days</h2>
            <p v-if="!props.released.length" class="rounded-lg border border-dashed p-6 text-center text-muted-foreground">
                No results released in the last 30 days.
            </p>
            <ul v-else class="divide-y rounded-xl border bg-card">
                <li v-for="row in props.released" :key="row.result.id" class="grid gap-1 p-4">
                    <p class="text-base font-semibold leading-tight">
                        {{ row.patient.full_name }} <span class="font-mono text-sm font-normal text-muted-foreground">{{ row.patient.uhid }}</span>
                    </p>
                    <p class="flex flex-wrap items-center gap-2">
                        <Link :href="row.show_url" class="font-medium underline underline-offset-4">{{ row.test_name }}</Link>
                        <span class="font-mono font-semibold">{{ row.result.value }}</span>
                        <span v-if="row.result.unit">{{ row.result.unit }}</span>
                        <ResultFlag :flag="row.result.flag" :label="row.result.flag_label" />
                    </p>
                    <p class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <StatusPill tone="success" :icon="UserCheck">Released to patient</StatusPill>
                        by {{ row.result.released_by }} on {{ when(row.result.released_at) }}
                    </p>
                </li>
            </ul>
        </section>
    </HmsPage>
</template>
