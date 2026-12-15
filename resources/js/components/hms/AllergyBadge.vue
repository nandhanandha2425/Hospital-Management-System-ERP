<script setup lang="ts">
import type { AllergyStatus } from '@/types/hms';
import { computed } from 'vue';
import StatusPill from './StatusPill.vue';

const props = defineProps<{ allergies: AllergyStatus }>();

const view = computed(() => {
    const a = props.allergies;
    if (a.state === 'recorded') {
        const text = a.items.map((i) => `${i.substance} (${i.severity})`).join(', ');
        return { tone: 'danger' as const, label: `Allergy: ${text}` };
    }
    if (a.state === 'none_known') return { tone: 'success' as const, label: 'No known allergies' };
    return { tone: 'warning' as const, label: 'Allergies not yet recorded' };
});
</script>

<template>
    <StatusPill :tone="view.tone" class="text-sm">{{ view.label }}</StatusPill>
</template>
