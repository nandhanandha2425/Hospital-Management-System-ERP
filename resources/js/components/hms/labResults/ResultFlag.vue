<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import { AlertOctagon, ArrowDown, ArrowUp, CheckCircle2, CircleAlert } from 'lucide-vue-next';
import { computed } from 'vue';
import type { LabFlag } from './types';

/** Result flag: colour AND icon AND text, never colour alone. */
const props = defineProps<{ flag: LabFlag; label: string }>();

const look = computed(() => {
    switch (props.flag) {
        case 'critical_low':
        case 'critical_high':
            return { tone: 'danger' as const, icon: AlertOctagon };
        case 'low':
            return { tone: 'warning' as const, icon: ArrowDown };
        case 'high':
            return { tone: 'warning' as const, icon: ArrowUp };
        case 'abnormal':
            return { tone: 'warning' as const, icon: CircleAlert };
        default:
            return { tone: 'success' as const, icon: CheckCircle2 };
    }
});
</script>

<template>
    <StatusPill :tone="look.tone" :icon="look.icon">{{ label }}</StatusPill>
</template>
