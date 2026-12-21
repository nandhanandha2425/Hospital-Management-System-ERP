<script setup lang="ts">
import { cn } from '@/lib/utils';
import { AlertTriangle, CheckCircle2, Clock, Info, MinusCircle, type LucideIcon } from 'lucide-vue-next';
import { computed, type HTMLAttributes } from 'vue';

/**
 * Status pill. Colour is never the only signal: every pill carries an icon and its text label.
 */
const props = withDefaults(
    defineProps<{
        tone?: 'neutral' | 'info' | 'success' | 'warning' | 'danger';
        icon?: LucideIcon | false;
        class?: HTMLAttributes['class'];
    }>(),
    { tone: 'neutral' },
);

const tones = {
    neutral: 'border-border bg-muted text-foreground',
    info: 'border-[#B8CBDB] bg-[#E4ECF3] text-[#264F73] dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100',
    success: 'border-[#B5CFBF] bg-[#E6EFE9] text-[#1F5A3B] dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100',
    warning: 'border-[#E2CC96] bg-[#F6EBD0] text-[#6E4A0B] dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100',
    danger: 'border-[#E0B6B0] bg-[#F7E4E1] text-[#8A2424] dark:border-red-800 dark:bg-red-950 dark:text-red-100',
} as const;

const defaultIcons: Record<string, LucideIcon> = {
    neutral: MinusCircle,
    info: Clock,
    success: CheckCircle2,
    warning: AlertTriangle,
    danger: AlertTriangle,
};

const iconComponent = computed(() => (props.icon === false ? null : (props.icon ?? defaultIcons[props.tone] ?? Info)));
</script>

<template>
    <span
        :class="
            cn(
                'inline-flex items-center gap-1 whitespace-nowrap rounded-sm border px-2.5 py-0.5 text-[0.6875rem] font-medium uppercase tracking-[0.08em]',
                tones[tone],
                props.class,
            )
        "
    >
        <component :is="iconComponent" v-if="iconComponent" class="size-3.5 shrink-0" aria-hidden="true" />
        <slot />
    </span>
</template>
