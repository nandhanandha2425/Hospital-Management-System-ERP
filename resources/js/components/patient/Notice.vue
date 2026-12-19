<script setup lang="ts">
import { cn } from '@/lib/utils';
import { AlertTriangle, CheckCircle2, Info } from 'lucide-vue-next';
import { computed } from 'vue';

/** A plain-language message box. The icon and words carry the meaning, not the colour alone. */
const props = withDefaults(defineProps<{ tone?: 'info' | 'success' | 'warning' | 'danger'; role?: 'status' | 'alert' }>(), {
    tone: 'info',
    role: 'status',
});

const styles = {
    info: 'border-sky-300 bg-sky-50 text-sky-950',
    success: 'border-emerald-300 bg-emerald-50 text-emerald-950',
    warning: 'border-amber-300 bg-amber-50 text-amber-950',
    danger: 'border-red-300 bg-red-50 text-red-950',
} as const;

const icon = computed(() => (props.tone === 'success' ? CheckCircle2 : props.tone === 'info' ? Info : AlertTriangle));
</script>

<template>
    <div :role="role" :class="cn('flex gap-3 rounded-xl border px-4 py-3 text-base', styles[tone])">
        <component :is="icon" class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
        <div class="min-w-0 flex-1"><slot /></div>
    </div>
</template>
