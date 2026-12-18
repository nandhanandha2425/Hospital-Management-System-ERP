<script setup lang="ts">
import { refundStatusLabel } from '@/components/hms/refundMoney';
import StatusPill from '@/components/hms/StatusPill.vue';
import { CheckCircle2, Clock, XCircle } from 'lucide-vue-next';
import type { RefundStatus } from './types';

/** Refund status as TEXT plus an icon; colour is only a secondary cue. */
defineProps<{ status: RefundStatus }>();

const tone = { requested: 'warning', approved: 'success', rejected: 'neutral' } as const;
const icon = { requested: Clock, approved: CheckCircle2, rejected: XCircle } as const;
</script>

<template>
    <StatusPill :tone="tone[status]" :icon="icon[status]">{{ refundStatusLabel[status] ?? status }}</StatusPill>
</template>
