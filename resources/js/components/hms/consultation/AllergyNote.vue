<script setup lang="ts">
import type { AllergyStatus } from '@/types/hms';
import { Info } from 'lucide-vue-next';
import AllergyBadge from '../AllergyBadge.vue';
import StatusPill from '../StatusPill.vue';

/**
 * Allergy status in the consultation header. Allergies are not modelled yet, so the server sends `not_assessed`
 * and this shows a plain, non-blocking "Allergies: not recorded" note. Recorded data uses the normal badge.
 */
defineProps<{ allergies: AllergyStatus }>();
</script>

<template>
    <StatusPill
        v-if="allergies.state === 'not_assessed'"
        tone="neutral"
        :icon="Info"
        class="text-sm"
        title="Allergy information is not captured in the system yet"
    >
        Allergies: not recorded
    </StatusPill>
    <AllergyBadge v-else :allergies="allergies" />
</template>
