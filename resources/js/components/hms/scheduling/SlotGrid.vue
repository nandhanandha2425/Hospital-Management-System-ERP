<script setup lang="ts">
import { formatTime } from '@/components/hms/format';
import { cn } from '@/lib/utils';
import { computed } from 'vue';
import type { SlotView } from './types';

/**
 * Grid of slot buttons (one per slot, 44px touch targets). Booked and past slots are disabled and say so in text,
 * so status never relies on colour alone.
 */
const props = defineProps<{
    slots: SlotView[];
    modelValue: string | null;
    loading?: boolean;
    /** Why there is nothing to show, e.g. "Choose a doctor and a date." */
    emptyText: string;
    labelledby: string;
}>();

const emit = defineEmits<{ (e: 'update:modelValue', value: string | null): void }>();

const freeCount = computed(() => props.slots.filter((s) => s.status === 'free').length);

function stateLabel(slot: SlotView): string {
    return slot.status === 'taken' ? 'Booked' : slot.status === 'past' ? 'Past' : '';
}

function toggle(slot: SlotView) {
    if (slot.status !== 'free') return;
    emit('update:modelValue', props.modelValue === slot.start ? null : slot.start);
}
</script>

<template>
    <div>
        <p v-if="loading" class="rounded-md border border-dashed p-4 text-sm text-muted-foreground" role="status">Loading slots...</p>
        <p v-else-if="!slots.length" class="rounded-md border border-dashed p-4 text-sm text-muted-foreground">{{ emptyText }}</p>
        <template v-else>
            <p class="mb-2 text-sm text-muted-foreground" role="status" aria-live="polite">
                {{ freeCount }} of {{ slots.length }} slots free.
                <span v-if="modelValue">Selected: {{ formatTime(modelValue) }}.</span>
            </p>
            <ul class="grid grid-cols-3 gap-2 sm:grid-cols-4 lg:grid-cols-5" role="group" :aria-labelledby="labelledby">
                <li v-for="slot in slots" :key="slot.start">
                    <button
                        type="button"
                        :disabled="slot.status !== 'free'"
                        :aria-pressed="slot.status === 'free' ? modelValue === slot.start : undefined"
                        :class="
                            cn(
                                'flex min-h-11 w-full flex-col items-center justify-center rounded-md border px-2 py-1 text-base font-semibold tabular-nums transition-colors',
                                'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                                slot.status === 'free' && modelValue !== slot.start && 'border-input bg-background hover:bg-accent',
                                slot.status === 'free' && modelValue === slot.start && 'border-primary bg-primary text-primary-foreground',
                                slot.status !== 'free' && 'cursor-not-allowed border-dashed bg-muted text-muted-foreground line-through',
                            )
                        "
                        @click="toggle(slot)"
                    >
                        {{ formatTime(slot.start) }}
                        <span v-if="stateLabel(slot)" class="text-[0.7rem] font-medium no-underline">{{ stateLabel(slot) }}</span>
                    </button>
                </li>
            </ul>
        </template>
    </div>
</template>
