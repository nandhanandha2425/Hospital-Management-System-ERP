<script setup lang="ts">
import type { VitalsRecord } from '@/types/hms';
import { computed } from 'vue';
import { formatTime } from './format';
import StatusPill from './StatusPill.vue';
import { flagFor, hasAbnormal, summarizeVitals } from './vitals';

const props = defineProps<{ vitals: VitalsRecord | null; showMeta?: boolean }>();

const parts = computed(() => (props.vitals ? summarizeVitals(props.vitals) : []));
const abnormal = computed(() => (props.vitals ? hasAbnormal(props.vitals) : false));
const flagged = computed(() => {
    const v = props.vitals;
    if (!v) return [];
    return (['systolic', 'diastolic', 'pulse', 'temperature_c', 'spo2'] as const)
        .map((k) => ({ k, f: flagFor(k, v[k]) }))
        .filter((x) => x.f !== null)
        .map((x) => `${x.k === 'temperature_c' ? 'temp' : x.k === 'spo2' ? 'SpO2' : x.k} ${x.f}`);
});
</script>

<template>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
        <template v-if="vitals && parts.length">
            <span class="font-medium tabular-nums">{{ parts.join(' · ') }}</span>
            <StatusPill v-if="abnormal" tone="warning">Check: {{ flagged.join(', ') }}</StatusPill>
            <span v-if="showMeta" class="text-xs text-muted-foreground">by {{ vitals.entered_by.name }} at {{ formatTime(vitals.recorded_at) }}</span>
        </template>
        <StatusPill v-else tone="neutral" :icon="false">Vitals not taken yet</StatusPill>
    </div>
</template>
