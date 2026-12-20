<script setup lang="ts">
import { formatDate, formatTime } from '@/components/hms/format';
import ReleaseToPatient from '@/components/hms/labResults/ReleaseToPatient.vue';
import ResultFlag from '@/components/hms/labResults/ResultFlag.vue';
import type { ClinicianLabItem, ForEncounterResponse, LaboratoryLabItem } from '@/components/hms/labResults/types';
import StatusPill from '@/components/hms/StatusPill.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Link } from '@inertiajs/vue3';
import { AlertOctagon, FlaskConical, History, PencilLine, RefreshCw } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';

/**
 * Lab results for one encounter, loaded from `lab.results.for-encounter`.
 * Doctors receive ONLY approved results (the server filters; this component never sees anything else).
 * Critical results are listed first in a highlighted block. Values are never logged.
 * Approved results reach the patient's online account only after the treating doctor releases them here.
 */
const props = defineProps<{ encounterId: string }>();

const state = ref<'loading' | 'ready' | 'error' | 'forbidden'>('loading');
const data = ref<ForEncounterResponse | null>(null);

const when = (iso: string | null) => (iso ? `${formatDate(iso)}, ${formatTime(iso)}` : '');

async function load(quiet = false) {
    if (!quiet) state.value = 'loading';
    try {
        const response = await fetch(route('lab.results.for-encounter', { encounter: props.encounterId }), {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        if (response.status === 403 || response.status === 404) {
            state.value = 'forbidden';
            return;
        }
        if (!response.ok) throw new Error(`Request failed (${response.status})`);
        data.value = (await response.json()) as ForEncounterResponse;
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}

onMounted(() => load());
watch(
    () => props.encounterId,
    () => load(),
);

const clinicianItems = computed<ClinicianLabItem[]>(() => (data.value?.view === 'clinician' ? data.value.results : []));
const laboratoryItems = computed<LaboratoryLabItem[]>(() => (data.value?.view === 'laboratory' ? data.value.results : []));
const critical = computed(() => clinicianItems.value.filter((i) => i.result.critical));
const others = computed(() => clinicianItems.value.filter((i) => !i.result.critical));
const statusLabel: Record<string, string> = { entered: 'Awaiting approval', approved: 'Approved', returned: 'Returned', superseded: 'Superseded' };
</script>

<template>
    <Card aria-labelledby="lab-results-heading">
        <CardHeader class="flex flex-row items-start justify-between gap-3 space-y-0">
            <div>
                <CardTitle id="lab-results-heading" class="flex items-center gap-2 text-base">
                    <FlaskConical class="size-4" aria-hidden="true" /> Lab results
                </CardTitle>
                <CardDescription>
                    Only results approved by a second lab technician are shown. The patient sees a result online only after you release it.
                </CardDescription>
            </div>
            <Button type="button" variant="outline" size="sm" :disabled="state === 'loading'" @click="load()">
                <RefreshCw class="size-4" aria-hidden="true" /> Refresh
            </Button>
        </CardHeader>

        <CardContent class="grid gap-3" aria-live="polite">
            <p v-if="state === 'loading'" class="text-sm text-muted-foreground">Loading lab results…</p>
            <p v-else-if="state === 'forbidden'" class="text-sm text-muted-foreground">You do not have access to lab results for this visit.</p>
            <p v-else-if="state === 'error'" class="text-sm text-destructive">Lab results could not be loaded. Try Refresh.</p>

            <template v-else-if="data">
                <!-- Clinician view -->
                <template v-if="data.view === 'clinician'">
                    <section
                        v-if="critical.length"
                        class="rounded-md border-2 border-red-500 bg-red-50 p-3 dark:bg-red-950"
                        role="alert"
                        aria-labelledby="critical-heading"
                    >
                        <h3 id="critical-heading" class="flex items-center gap-2 text-sm font-bold text-red-900 dark:text-red-100">
                            <AlertOctagon class="size-4" aria-hidden="true" /> Critical result{{ critical.length > 1 ? 's' : '' }}
                        </h3>
                        <ul class="mt-2 grid gap-2">
                            <li v-for="item in critical" :key="item.item_id" class="text-sm">
                                <span class="font-semibold">{{ item.test_name }}:</span>
                                <span class="font-mono text-base font-bold"> {{ item.result.value }}</span>
                                <span v-if="item.result.unit"> {{ item.result.unit }}</span>
                                <span class="ml-2"><ResultFlag :flag="item.result.flag" :label="item.result.flag_label" /></span>
                            </li>
                        </ul>
                    </section>

                    <p v-if="!clinicianItems.length" class="text-sm text-muted-foreground">No approved results yet.</p>

                    <ul class="divide-y rounded-md border">
                        <li
                            v-for="item in [...critical, ...others]"
                            :key="item.item_id"
                            class="grid gap-1 p-3"
                            :class="item.result.critical ? 'bg-red-50/60 dark:bg-red-950/40' : ''"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <Link :href="item.show_url" class="font-medium underline-offset-4 hover:underline">{{ item.test_name }}</Link>
                                <div class="flex flex-wrap items-center gap-1">
                                    <StatusPill v-if="item.result.amended" tone="info" :icon="PencilLine">Amended</StatusPill>
                                    <StatusPill v-if="item.correction_pending" tone="warning" :icon="History">Correction pending</StatusPill>
                                    <StatusPill v-if="!item.viewed" tone="info">New</StatusPill>
                                    <ResultFlag :flag="item.result.flag" :label="item.result.flag_label" />
                                </div>
                            </div>
                            <p class="text-sm">
                                <span class="font-mono text-base font-semibold">{{ item.result.value }}</span>
                                <span v-if="item.result.unit"> {{ item.result.unit }}</span>
                                <span v-if="item.result.ref_range" class="text-muted-foreground"> (reference {{ item.result.ref_range }})</span>
                            </p>
                            <p v-if="item.result.comment" class="text-sm text-muted-foreground">Comment: {{ item.result.comment }}</p>
                            <p class="text-xs text-muted-foreground">
                                Approved by {{ item.result.approved_by }} on {{ when(item.result.approved_at) }} · entered by
                                {{ item.result.entered_by }}
                            </p>
                            <ReleaseToPatient :item="item" class="mt-1" @released="load(true)" />
                        </li>
                    </ul>
                </template>

                <!-- Lab staff view: every version, clearly labelled -->
                <template v-else>
                    <p v-if="!laboratoryItems.length" class="text-sm text-muted-foreground">No results entered yet.</p>
                    <ul class="divide-y rounded-md border">
                        <li v-for="item in laboratoryItems" :key="item.item_id" class="grid gap-1 p-3">
                            <Link :href="item.show_url" class="font-medium underline-offset-4 hover:underline">{{ item.test_name }}</Link>
                            <ul class="grid gap-1">
                                <li v-for="v in item.versions" :key="v.id" class="flex flex-wrap items-center gap-2 text-sm">
                                    <span class="text-muted-foreground">v{{ v.version }}</span>
                                    <span class="font-mono">{{ v.value }} {{ v.unit }}</span>
                                    <ResultFlag :flag="v.flag" :label="v.flag_label" />
                                    <StatusPill :tone="v.status === 'approved' ? 'success' : 'neutral'">{{ statusLabel[v.status] }}</StatusPill>
                                    <span class="text-xs text-muted-foreground">
                                        entered by {{ v.entered_by }}<template v-if="v.approved_by"> · approved by {{ v.approved_by }}</template>
                                    </span>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </template>

                <p v-if="data.pending_count" class="text-sm text-muted-foreground">
                    {{ data.pending_count }} test{{ data.pending_count > 1 ? 's' : '' }} still awaiting an approved result.
                </p>
            </template>
        </CardContent>
    </Card>
</template>
