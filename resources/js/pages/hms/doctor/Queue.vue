<script setup lang="ts">
import { formatTime, formatTimeSeconds, formatWait, sexLabel } from '@/components/hms/format';
import { fillTemplate } from '@/components/hms/scheduling/api';
import StatusPill from '@/components/hms/StatusPill.vue';
import { touchButton } from '@/components/hms/styles';
import { useAction } from '@/components/hms/useAction';
import { usePolling } from '@/components/hms/usePolling';
import VitalsSummary from '@/components/hms/VitalsSummary.vue';
import { Button } from '@/components/ui/button';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import type { DoctorQueueProps, QueueEntry, QueueStatus } from '@/types/hms';
import { BellRing, FolderOpen, RefreshCw } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

const props = withDefaults(defineProps<DoctorQueueProps>(), { polling_interval_seconds: 15 });

const { notice, busy, errors, post, visit } = useAction();
const errorMessages = computed(() => Object.values(errors.value));
const { refreshing, lastRefreshedAt, enabled, refresh } = usePolling({
    intervalSeconds: () => (props.endpoints ? props.polling_interval_seconds : 0),
    only: ['queue', 'generated_at'],
});

// Local copy so "Call in" shows its effect in preview mode. A reload from the server replaces it.
const entries = ref<QueueEntry[]>(JSON.parse(JSON.stringify(props.queue)));
watch(
    () => props.queue,
    (v) => (entries.value = JSON.parse(JSON.stringify(v))),
);

const waitingCount = computed(() => entries.value.filter((e) => e.status === 'waiting').length);

const statusLabel: Record<QueueStatus, string> = { waiting: 'Waiting', called: 'Called', in_consult: 'In consult' };
const statusTone: Record<QueueStatus, 'info' | 'warning' | 'success'> = { waiting: 'info', called: 'warning', in_consult: 'success' };

function callIn(e: QueueEntry) {
    const url = props.endpoints?.call_in;
    post(url ? fillTemplate(url, 'encounter', e.encounter_id) : undefined, {}, 'Call in', () => {
        e.status = 'in_consult';
    });
}

function open(e: QueueEntry) {
    if (!props.endpoints) {
        visit(undefined, 'Open consultation');
        return;
    }
    post(fillTemplate(props.endpoints.open, 'encounter', e.encounter_id), {}, 'Open consultation');
}
</script>

<template>
    <HmsPage title="My queue" :description="doctor.name + ' · ' + doctor.department" :breadcrumbs="breadcrumbs" :notice="notice ?? props.notice">
        <template #actions>
            <StatusPill tone="info" :icon="false" class="px-3 py-1 text-sm">
                <span role="status" aria-live="polite">{{ waitingCount }} waiting</span>
            </StatusPill>
            <div class="flex items-center gap-2 text-sm text-muted-foreground">
                <RefreshCw class="size-4" :class="refreshing ? 'animate-spin' : ''" aria-hidden="true" />
                <span>
                    <template v-if="enabled">Auto-refresh every {{ polling_interval_seconds }} s</template>
                    <template v-else>Auto-refresh off</template>
                    · updated {{ formatTimeSeconds(lastRefreshedAt) }}
                </span>
            </div>
            <Button type="button" variant="outline" :class="touchButton" :disabled="refreshing" @click="refresh">
                <RefreshCw :class="refreshing ? 'animate-spin' : ''" aria-hidden="true" />
                {{ refreshing ? 'Refreshing…' : 'Refresh now' }}
            </Button>
        </template>

        <ul v-if="errorMessages.length" class="rounded-md border border-destructive/50 p-3 text-sm text-destructive" role="alert">
            <li v-for="error in errorMessages" :key="error">{{ error }}</li>
        </ul>
        <p v-if="!entries.length" class="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
            No patients are checked in for you right now.
        </p>

        <ol v-else class="grid gap-3" aria-label="Checked-in patients in token order">
            <li
                v-for="e in entries"
                :key="e.encounter_id"
                class="grid gap-3 rounded-xl border bg-card p-4 shadow-sm md:grid-cols-[5rem_minmax(0,1fr)_auto] md:items-center"
                :class="e.status === 'in_consult' ? 'border-emerald-500/70' : ''"
            >
                <div class="flex flex-row items-center gap-3 md:flex-col md:items-start md:gap-1">
                    <span class="inline-flex h-12 min-w-16 items-center justify-center rounded-lg border bg-muted px-3 font-mono text-lg font-bold">{{
                        e.token
                    }}</span>
                    <StatusPill :tone="statusTone[e.status]">{{ statusLabel[e.status] }}</StatusPill>
                </div>

                <div class="grid min-w-0 gap-1">
                    <p class="text-lg font-semibold leading-tight">{{ e.patient.full_name }}</p>
                    <p class="text-sm text-muted-foreground">
                        {{ sexLabel[e.patient.sex] }} · {{ e.patient.age_label }} · <span class="font-mono">{{ e.patient.uhid }}</span> ·
                        {{ e.visit_type === 'new' ? 'New visit' : 'Follow-up' }}
                    </p>
                    <p v-if="e.chief_complaint" class="text-sm">Reason: {{ e.chief_complaint }}</p>
                    <VitalsSummary :vitals="e.vitals" show-meta />
                    <p class="text-xs text-muted-foreground">
                        Checked in {{ formatTime(e.arrived_at)
                        }}<template v-if="e.status !== 'in_consult'"> · waiting {{ formatWait(e.waiting_minutes) }}</template>
                    </p>
                </div>

                <div class="flex flex-wrap gap-2 md:justify-end">
                    <Button
                        v-if="e.status !== 'in_consult'"
                        type="button"
                        variant="outline"
                        :class="touchButton"
                        :disabled="busy || e.status === 'called'"
                        :aria-label="`Call in ${e.patient.full_name}, token ${e.token}`"
                        @click="callIn(e)"
                    >
                        <BellRing aria-hidden="true" />
                        {{ e.status === 'called' ? 'Called' : 'Call in' }}
                    </Button>
                    <Button
                        type="button"
                        :class="touchButton"
                        :disabled="busy"
                        :aria-label="`Open consultation for ${e.patient.full_name}, token ${e.token}`"
                        @click="open(e)"
                    >
                        <FolderOpen aria-hidden="true" />
                        Open
                    </Button>
                </div>
            </li>
        </ol>
    </HmsPage>
</template>
